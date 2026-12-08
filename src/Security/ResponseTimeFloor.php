<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Makes an answer take at least AUTH_RESPONSE_FLOOR_MS. Used where the work behind
 * the same answer differs with whether an account exists (forgot-password): the
 * response time would otherwise tell existing addresses from missing ones.
 */
class ResponseTimeFloor
{
    public function __construct(
        #[Autowire('%env(int:AUTH_RESPONSE_FLOOR_MS)%')]
        private readonly int $floorMs,
    ) {
    }

    /** @param float $startedAt microtime(true) when the request's work began */
    public function waitSince(float $startedAt): void
    {
        $remaining = $this->floorMs / 1000 - (microtime(true) - $startedAt);
        if ($remaining > 0) {
            usleep((int) round($remaining * 1_000_000));
        }
    }
}
