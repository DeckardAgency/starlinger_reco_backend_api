<?php

namespace App\Service;

use App\Entity\UserInvitation;
use App\Repository\PasswordResetTokenRepository;
use App\Repository\UserInvitationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;

/**
 * Housekeeping for stored secrets that are no longer usable:
 *  - password-reset tokens: pending ones past their expiry are marked expired; used /
 *    expired / revoked ones older than the retention period are deleted;
 *  - invitations (they carry the invitation token): pending ones past their expiry
 *    are marked expired; completed / expired / revoked ones older than the retention
 *    period are deleted;
 *  - refresh tokens past their validity are deleted (same as `gesdinet:jwt:clear`).
 *
 * Run by `app:security:cleanup-tokens` and daily by the scheduler.
 */
class SecurityTokenCleaner
{
    public const DEFAULT_RETENTION_DAYS = 30;

    public function __construct(
        private readonly PasswordResetTokenRepository $passwordResetTokens,
        private readonly UserInvitationRepository $invitations,
        private readonly RefreshTokenManagerInterface $refreshTokens,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{resetTokensExpired: int, resetTokensDeleted: int, invitationsExpired: int, invitationsDeleted: int, refreshTokensDeleted: int}
     */
    public function cleanup(int $retentionDays = self::DEFAULT_RETENTION_DAYS): array
    {
        $resetTokensExpired = $this->passwordResetTokens->markExpiredTokens();
        $resetTokensDeleted = $this->passwordResetTokens->deleteOldTokens($retentionDays);

        $invitationsExpired = (int) $this->entityManager->createQuery(
            'UPDATE App\Entity\UserInvitation i SET i.status = :expired
             WHERE i.status = :pending AND i.expiresAt < :now'
        )
            ->setParameter('expired', UserInvitation::STATUS_EXPIRED)
            ->setParameter('pending', UserInvitation::STATUS_PENDING)
            ->setParameter('now', new \DateTime())
            ->execute();
        $invitationsDeleted = $this->invitations->deleteOldInvitations($retentionDays);

        $refreshTokensDeleted = count($this->refreshTokens->revokeAllInvalid(new \DateTime()));

        return [
            'resetTokensExpired' => $resetTokensExpired,
            'resetTokensDeleted' => $resetTokensDeleted,
            'invitationsExpired' => $invitationsExpired,
            'invitationsDeleted' => $invitationsDeleted,
            'refreshTokensDeleted' => $refreshTokensDeleted,
        ];
    }
}
