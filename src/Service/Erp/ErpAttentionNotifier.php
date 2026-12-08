<?php

namespace App\Service\Erp;

use App\Entity\Order;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Tells Starlinger's order desk (ORDER_ADMIN_EMAIL) about an order that will not
 * reach abas without a person, and writes a warning to the log: the automatic
 * attempts are used up, the order cannot be turned into a valid message, or abas
 * rejected it. Only automatic events are reported; an admin who sends by hand sees
 * the result on the screen.
 */
class ErpAttentionNotifier
{
    public const REASON_ATTEMPTS_USED_UP = 'attempts_used_up';
    public const REASON_INVALID = 'invalid';
    public const REASON_REJECTED = 'rejected';

    private const REASON_TEXT = [
        self::REASON_ATTEMPTS_USED_UP => 'the automatic attempts to send it are used up',
        self::REASON_INVALID => 'it cannot be turned into a valid message for abas',
        self::REASON_REJECTED => 'abas rejected it',
    ];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(ORDER_ADMIN_EMAIL)%')]
        private readonly string $adminEmail,
        #[Autowire('%env(ORDER_SENDER_EMAIL)%')]
        private readonly string $senderEmail,
        #[Autowire('%env(ADMIN_APP_URL)%')]
        private readonly string $adminAppUrl,
    ) {
    }

    public function notify(Order $order, string $reason): void
    {
        $why = self::REASON_TEXT[$reason] ?? $reason;
        $this->logger->warning('Order needs attention before it reaches abas', [
            'order' => $order->getOrderNumber(),
            'reason' => $reason,
            'erpStatus' => $order->getErpStatus(),
            'attempts' => $order->getErpAttempts(),
            'error' => $order->getErpError(),
        ]);

        $link = rtrim($this->adminAppUrl, '/') . '/admin/shop-orders/' . $order->getId() . '/edit';
        $email = (new Email())
            ->from($this->senderEmail)
            ->to($this->adminEmail)
            ->subject(sprintf('Order %s has not reached abas', $order->getOrderNumber()))
            ->text(implode("\n", [
                sprintf('Order %s has not reached abas: %s.', $order->getOrderNumber(), $why),
                '',
                sprintf('abas status: %s, attempts: %d', (string) $order->getErpStatus(), $order->getErpAttempts()),
                sprintf('Last error: %s', $order->getErpError() ?? 'none'),
                '',
                'Open the order, remove the cause and use "Send to ERP":',
                $link,
            ]));

        try {
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            // The warning above is already in the log; a mail failure must not stop the handoff.
            $this->logger->error('The abas attention mail could not be sent', ['order' => $order->getOrderNumber(), 'error' => $e->getMessage()]);
        }
    }
}
