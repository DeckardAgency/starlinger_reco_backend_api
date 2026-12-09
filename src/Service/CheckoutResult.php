<?php

namespace App\Service;

/**
 * What OrderCheckoutService::checkout() answers: the response body, and whether the
 * orders were created by this call (201) or had already been placed from the same
 * cart by an earlier one (200, same body).
 */
final class CheckoutResult
{
    /**
     * @param array{checkoutReference: string, orders: list<array<string, mixed>>} $body
     */
    public function __construct(
        public readonly array $body,
        public readonly bool $created,
    ) {
    }
}
