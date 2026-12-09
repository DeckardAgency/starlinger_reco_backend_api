<?php

namespace App\Service\Erp;

use App\Entity\ErpLog;
use App\Entity\Order;
use App\Service\DeliveryCostCalculator;
use App\Service\Vat;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Hands one order to the ERP middleware.
 *
 * ERP_SEND_MODE switches the whole integration:
 * - off: nothing happens (default).
 * - log: the message is built, checked and stored in erp_log, never sent.
 *        For test systems: there is no abas test system, so anything sent
 *        becomes a real order.
 * - on:  the message is sent.
 *
 * A database "claim" (pending/failed/logged to sending) makes sure two workers,
 * or a worker and an admin's "Send to ERP" click, never send the same order twice.
 */
class ErpOrderSender
{
    public const MODE_OFF = 'off';
    public const MODE_LOG = 'log';
    public const MODE_ON = 'on';

    public const RESULT_OFF = 'off';
    public const RESULT_SKIPPED = 'skipped';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_LOGGED = 'logged';
    public const RESULT_SENT = 'sent';
    public const RESULT_FAILED = 'failed';

    /** States the automatic send may pick up. */
    private const CLAIMABLE = [Order::ERP_PENDING, Order::ERP_FAILED, Order::ERP_LOGGED];
    /**
     * An admin may also resend a rejected order (after fixing it), and one stuck in
     * "sending" once its claim is older than STALE_CLAIM_MINUTES (see claim()).
     */
    private const CLAIMABLE_MANUALLY = [Order::ERP_PENDING, Order::ERP_FAILED, Order::ERP_LOGGED, Order::ERP_REJECTED];

    /**
     * A send takes seconds; a "sending" claim older than this ended without an answer
     * (worker stopped, database error). Whether abas got the order is then unknown.
     */
    public const STALE_CLAIM_MINUTES = 10;

    public function __construct(
        private readonly ErpClient $client,
        private readonly ErpOrderPayloadBuilder $payloadBuilder,
        private readonly DeliveryCostCalculator $deliveryCostCalculator,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly string $mode,
        private readonly Vat $vat,
    ) {
    }

    public function getMode(): string
    {
        return in_array($this->mode, [self::MODE_LOG, self::MODE_ON], true) ? $this->mode : self::MODE_OFF;
    }

    public function isEnabled(): bool
    {
        return $this->getMode() !== self::MODE_OFF;
    }

    /**
     * @return string one of the RESULT_* constants
     */
    public function send(Order $order, bool $manual = false): string
    {
        if (!$this->isEnabled()) {
            return self::RESULT_OFF;
        }
        if ($order->isDraft() || $order->getId() === null) {
            return self::RESULT_SKIPPED;
        }
        if (!$this->claim($order, $manual ? self::CLAIMABLE_MANUALLY : self::CLAIMABLE, $manual)) {
            return self::RESULT_SKIPPED;
        }

        // Fix the delivery charge the first time the order is handed over, and its VAT.
        if ($order->getDeliveryCost() === null) {
            $order->setDeliveryCost($this->deliveryCostCalculator->forOrder($order));
            $this->vat->updateTotalTax($order);
        }

        $payload = $this->payloadBuilder->build($order);
        $problems = $this->payloadBuilder->problems($order);
        if ($problems !== []) {
            $error = implode(' ', $problems);
            // A catch-up run (app:erp:send-pending from cron) meets the same unsendable
            // order every time: log the problem once, not on every run.
            $alreadyLogged = $order->getErpError() === $error;
            $order->setErpStatus(Order::ERP_FAILED)->setErpError($error);
            if (!$alreadyLogged) {
                $this->log($order, ErpLog::KIND_SEND_ORDER, $payload, null, null, $error);
            }
            $this->entityManager->flush();

            return self::RESULT_INVALID;
        }

        if ($this->getMode() === self::MODE_LOG) {
            $order->setErpStatus(Order::ERP_LOGGED)->setErpError(null);
            $this->log($order, ErpLog::KIND_LOG_ONLY, $payload);
            $this->entityManager->flush();

            return self::RESULT_LOGGED;
        }

        $order->setErpAttempts($order->getErpAttempts() + 1);

        try {
            $response = $this->client->submitOrder($payload);
        } catch (ErpException $e) {
            return $this->fail($order, $payload, $e->getMessage(), $e->getHttpStatus(), $e->getResponseBody());
        }

        $data = $response['data'];
        $reference = trim((string) ($data['portalRefID'] ?? ''));
        if ($response['status'] < 200 || $response['status'] >= 300 || ($data['error'] ?? true) !== false || $reference === '') {
            $reason = trim((string) ($data['errorMsg'] ?? $data['message'] ?? ''));

            return $this->fail(
                $order,
                $payload,
                sprintf('Middleware refused the order (HTTP %d)%s', $response['status'], $reason !== '' ? ': ' . $reason : '.'),
                $response['status'],
                $response['body'],
            );
        }

        $order->setErpStatus(Order::ERP_SENT)
            ->setErpReference($reference)
            ->setErpSentAt(new \DateTime())
            ->setErpError(null);
        $this->log($order, ErpLog::KIND_SEND_ORDER, $payload, $response['body'], $response['status']);
        $this->entityManager->flush();

        $this->logger->info('Order handed to the ERP middleware', [
            'order' => $order->getOrderNumber(),
            'portalRefID' => $reference,
        ]);

        return self::RESULT_SENT;
    }

    /**
     * Compare-and-set on the row. It also stamps erp_claimed_at, so a claim always
     * changes the row (MySQL reports 0 changed rows for an UPDATE that sets the same
     * values, which made a stuck "sending" unclaimable). A manual send may take over a
     * "sending" whose claim is older than STALE_CLAIM_MINUTES (or has no time at all,
     * from before the column existed).
     *
     * @param list<string> $from
     */
    private function claim(Order $order, array $from, bool $manual = false): bool
    {
        $now = new \DateTime();
        $staleSending = $manual
            ? ' OR (erp_status = :sending AND (erp_claimed_at IS NULL OR erp_claimed_at < :stale))'
            : '';
        $claimed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE `order` SET erp_status = :sending, erp_claimed_at = :now WHERE id = :id AND (erp_status IS NULL OR erp_status IN (:from)' . $staleSending . ')',
            [
                'sending' => Order::ERP_SENDING,
                'now' => $now->format('Y-m-d H:i:s'),
                'id' => $order->getId(),
                'from' => $from,
                'stale' => (new \DateTime(sprintf('-%d minutes', self::STALE_CLAIM_MINUTES)))->format('Y-m-d H:i:s'),
            ],
            ['from' => ArrayParameterType::STRING],
        );
        if ($claimed !== 1) {
            return false;
        }

        // Keep the managed entity in step with the row (no extra UPDATE on flush).
        $order->setErpStatus(Order::ERP_SENDING);
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->setOriginalEntityProperty(spl_object_id($order), 'erpStatus', Order::ERP_SENDING);
        $property = new \ReflectionProperty(Order::class, 'erpClaimedAt');
        $property->setValue($order, $now);
        $unitOfWork->setOriginalEntityProperty(spl_object_id($order), 'erpClaimedAt', $now);

        return true;
    }

    /** Whether the order hangs in "sending" longer than a send can take: its outcome is unknown. */
    public function isStuckSending(Order $order): bool
    {
        if ($order->getErpStatus() !== Order::ERP_SENDING) {
            return false;
        }
        $claimedAt = $order->getErpClaimedAt();

        return $claimedAt === null || $claimedAt < new \DateTime(sprintf('-%d minutes', self::STALE_CLAIM_MINUTES));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fail(Order $order, array $payload, string $error, ?int $httpStatus, ?string $body): string
    {
        $order->setErpStatus(Order::ERP_FAILED)->setErpError($error);
        $this->log($order, ErpLog::KIND_SEND_ORDER, $payload, $body, $httpStatus, $error);
        $this->entityManager->flush();

        $this->logger->warning('Sending the order to the ERP middleware failed', [
            'order' => $order->getOrderNumber(),
            'attempt' => $order->getErpAttempts(),
            'error' => $error,
        ]);

        return self::RESULT_FAILED;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function log(Order $order, string $kind, array $payload, ?string $response = null, ?int $httpStatus = null, ?string $error = null): void
    {
        $entry = (new ErpLog(ErpLog::DIRECTION_OUT, $kind, $order))
            ->setPayload(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))
            ->setResponse($response !== null ? mb_substr($response, 0, 10000) : null)
            ->setHttpStatus($httpStatus)
            ->setError($error);
        $this->entityManager->persist($entry);
    }
}
