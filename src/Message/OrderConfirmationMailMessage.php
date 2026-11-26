<?php

namespace App\Message;

/**
 * Email abas's order confirmation (a stored OrderDocument) to the customer,
 * for orders that were already past "new" when the confirmation arrived.
 */
final class OrderConfirmationMailMessage
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $documentId,
    ) {
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }

    public function getDocumentId(): int
    {
        return $this->documentId;
    }
}
