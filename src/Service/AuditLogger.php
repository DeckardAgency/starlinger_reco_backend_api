<?php

namespace App\Service;

use App\Entity\User;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Writes security audit events to the dedicated `audit` Monolog channel
 * (var/log/audit-YYYY-MM-DD.log, JSON, kept 90 days — see monolog.yaml). That
 * channel's handler is not behind fingers_crossed, so info-level events are kept.
 *
 * Every record carries: event, actor (id + email, or "anonymous"), target_user_id
 * (when the event is about a user), ip and timestamp.
 *
 * NEVER pass passwords, tokens or hashes in the context.
 */
#[WithMonologChannel('audit')]
class AuditLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param string               $event        dotted event name, e.g. "login.failure"
     * @param array<string, mixed> $context      extra, non-secret details
     * @param int|null             $targetUserId the user the event is about, if any
     * @param User|null            $actor        overrides the authenticated user (e.g. at
     *                                           login, when no security token exists yet)
     */
    public function log(string $event, array $context = [], ?int $targetUserId = null, ?User $actor = null, string $level = LogLevel::INFO): void
    {
        $actor ??= $this->currentUser();

        $record = [
            'event' => $event,
            'actor' => $actor !== null ? ['id' => $actor->getId(), 'email' => $actor->getEmail()] : 'anonymous',
            'target_user_id' => $targetUserId,
            'ip' => $this->requestStack->getMainRequest()?->getClientIp(),
            'timestamp' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];

        $this->logger->log($level, $event, $record + $context);
    }

    private function currentUser(): ?User
    {
        try {
            $user = $this->security->getUser();
        } catch (\Throwable) {
            return null; // e.g. console context without a token storage request
        }

        return $user instanceof User ? $user : null;
    }
}
