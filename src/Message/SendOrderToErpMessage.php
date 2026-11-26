<?php

namespace App\Message;

/**
 * Hand one order to the ERP middleware (ErpOrderSender). Dispatched when an
 * order is placed and re-dispatched with a delay while the middleware is
 * unreachable.
 */
final class SendOrderToErpMessage
{
    public function __construct(
        private readonly int $orderId,
    ) {
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }
}
