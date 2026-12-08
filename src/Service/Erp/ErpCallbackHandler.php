<?php

namespace App\Service\Erp;

use App\Entity\ErpLog;
use App\Entity\Order;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the ERP middleware tells us about an order, called from ErpWebhookController.
 *
 * - Result (POST /webhook/cupo/shp0): abas created the order (ABASRefID) or
 *   rejected it (errorCode, errorMsg). Fields are top level, no headData.
 * - Order confirmation (POST /webhook/cupo/shp0/oc, old webshop contract): staff
 *   archived the confirmation in Habel; ErpConfirmationImporter downloads the
 *   PDF, stores it and tells the customer. If this callback fails or never
 *   comes, app:erp:fetch-confirmations finds the PDF on its next run.
 *
 * Every call is logged in erp_log and is safe to repeat: the same result or the
 * same PDF again changes nothing and sends no second email.
 */
class ErpCallbackHandler
{
    public const OUTCOME_RECEIVED = 'received';
    public const OUTCOME_UNKNOWN_ORDER = 'unknown_order';
    public const OUTCOME_INVALID = 'invalid';
    public const OUTCOME_DOCUMENT_UNAVAILABLE = 'document_unavailable';

    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ErpConfirmationImporter $confirmationImporter,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly ErpAttentionNotifier $attention,
    ) {
    }

    /**
     * @param array<string, mixed>|null $data
     * @return string one of the OUTCOME_* constants
     */
    public function handleResult(?array $data, string $rawBody): string
    {
        $order = is_array($data) ? $this->findOrder($data) : null;
        $this->logIncoming(ErpLog::KIND_RESULT, $order, $rawBody, is_array($data) ? null : 'Body is not JSON.');

        if (!is_array($data) || trim((string) ($data['portalRefID'] ?? '')) === '') {
            $this->entityManager->flush();

            return self::OUTCOME_INVALID;
        }
        if (!$order) {
            $this->entityManager->flush();
            $this->logger->warning('ERP result for an unknown order', ['portalRefID' => $data['portalRefID']]);

            return self::OUTCOME_UNKNOWN_ORDER;
        }

        $order->setErpResultAt(new \DateTime());
        $confirmed = $order->getErpStatus() === Order::ERP_CONFIRMED;

        $rejected = false;
        if (($data['error'] ?? false) === true || ($data['error'] ?? false) === 'true') {
            $error = trim(trim((string) ($data['errorCode'] ?? '')) . ' ' . trim((string) ($data['errorMsg'] ?? '')));
            $order->setErpError($error !== '' ? $error : 'Rejected by abas without a reason.');
            if (!$confirmed) {
                $order->setErpStatus(Order::ERP_REJECTED);
                $rejected = true;
            }
        } else {
            $abasReference = trim((string) ($data['ABASRefID'] ?? ''));
            if ($abasReference !== '') {
                $order->setAbasReference($abasReference);
            }
            $order->setErpError(null);
            if (!$confirmed) {
                $order->setErpStatus(Order::ERP_ACCEPTED);
            }
        }

        $this->entityManager->flush();

        if ($rejected) {
            $this->attention->notify($order, ErpAttentionNotifier::REASON_REJECTED);
        }

        return self::OUTCOME_RECEIVED;
    }

    /**
     * @param array<string, mixed>|null $data
     * @return string one of the OUTCOME_* constants
     */
    public function handleConfirmation(?array $data, string $rawBody): string
    {
        $order = is_array($data) ? $this->findOrder($data) : null;
        $log = $this->logIncoming(ErpLog::KIND_CONFIRMATION, $order, $rawBody, is_array($data) ? null : 'Body is not JSON.');

        if (!is_array($data) || trim((string) ($data['portalRefID'] ?? '')) === '') {
            $this->entityManager->flush();

            return self::OUTCOME_INVALID;
        }
        if (!$order) {
            $this->entityManager->flush();
            $this->logger->warning('ERP order confirmation for an unknown order', ['portalRefID' => $data['portalRefID']]);

            return self::OUTCOME_UNKNOWN_ORDER;
        }
        if (($data['error'] ?? false) === true || ($data['error'] ?? false) === 'true') {
            // The old webshop ignored these too; keep the message for troubleshooting.
            $log->setError('Confirmation callback reported an error; nothing stored.');
            $this->entityManager->flush();

            return self::OUTCOME_RECEIVED;
        }

        try {
            // The same confirmation again (middleware retry) is recognised and changes nothing.
            $this->confirmationImporter->import($order, (string) $data['portalRefID']);
        } catch (ErpException $e) {
            $log->setError($e->getMessage());
            $this->entityManager->flush();
            $this->logger->warning('Could not download the abas order confirmation', [
                'order' => $order->getOrderNumber(),
                'error' => $e->getMessage(),
            ]);

            return self::OUTCOME_DOCUMENT_UNAVAILABLE;
        }

        return self::OUTCOME_RECEIVED;
    }

    public function logPing(string $rawBody): void
    {
        $this->logIncoming(ErpLog::KIND_PING, null, $rawBody);
        $this->entityManager->flush();
    }

    /**
     * Matches on the reference the middleware returned when we sent the order
     * (erpReference), falling back to the webshop order number for messages
     * that carry our own number.
     *
     * @param array<string, mixed> $data
     */
    private function findOrder(array $data): ?Order
    {
        foreach (['portalRefID', 'shopOrderNbr'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            $order = $this->orderRepository->findOneBy(['erpReference' => $value])
                ?? $this->orderRepository->findOneBy(['orderNumber' => $value]);
            if ($order) {
                return $order;
            }
        }

        return null;
    }

    private function logIncoming(string $kind, ?Order $order, string $rawBody, ?string $error = null): ErpLog
    {
        $entry = (new ErpLog(ErpLog::DIRECTION_IN, $kind, $order))
            ->setPayload(mb_substr($rawBody, 0, 20000))
            ->setError($error);
        $this->entityManager->persist($entry);

        return $entry;
    }
}
