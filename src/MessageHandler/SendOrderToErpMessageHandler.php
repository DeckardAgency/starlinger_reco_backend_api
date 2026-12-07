<?php

namespace App\MessageHandler;

use App\Message\SendOrderToErpMessage;
use App\Repository\OrderRepository;
use App\Service\Erp\ErpOrderSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Sends the order; when the middleware is unreachable or refuses it, tries again
 * later with growing pauses. The old webshop retried every minute forever; after
 * the last automatic attempt an admin resends with "Send to ERP" or
 * `app:erp:send-pending` picks it up.
 */
#[AsMessageHandler]
final class SendOrderToErpMessageHandler
{
    /** Pause before attempt n+1, in minutes. */
    public const RETRY_DELAYS_MINUTES = [1, 2, 5, 10, 30, 60, 120, 240];

    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ErpOrderSender $sender,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(SendOrderToErpMessage $message): void
    {
        $order = $this->orderRepository->find($message->getOrderId());
        if (!$order) {
            return;
        }

        if ($this->sender->send($order) !== ErpOrderSender::RESULT_FAILED) {
            return;
        }

        // A failed send has always counted its attempt (1, 2, ...).
        $minutes = self::RETRY_DELAYS_MINUTES[$order->getErpAttempts() - 1] ?? null;
        if ($minutes !== null) {
            $this->bus->dispatch(new SendOrderToErpMessage($message->getOrderId()), [new DelayStamp($minutes * 60 * 1000)]);
        }
    }
}
