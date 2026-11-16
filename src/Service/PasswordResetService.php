<?php

namespace App\Service;

use App\Entity\PasswordResetToken;
use App\Entity\User;
use App\Repository\PasswordResetTokenRepository;
use App\Validator\PasswordPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[WithMonologChannel('audit')]
class PasswordResetService
{
    // Rate limiting: max requests per user per hour
    private const MAX_REQUESTS_PER_HOUR = 3;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PasswordResetTokenRepository $tokenRepository,
        private MailerInterface $mailer,
        private UserPasswordHasherInterface $passwordHasher,
        private LoggerInterface $logger,
        private ValidatorInterface $validator,
        private AuditLogger $audit,
        private string $clientAppUrl,
        private string $mailFromAddress,
        private string $mailFromName
    ) {
    }

    /**
     * Request a password reset for a user (triggered by admin)
     *
     * @throws \Exception if rate limit exceeded or other error
     */
    public function requestPasswordReset(User $user, User $admin, ?string $ipAddress = null): PasswordResetToken
    {
        // Check rate limiting
        $recentCount = $this->tokenRepository->countRecentByUser($user, 1);
        if ($recentCount >= self::MAX_REQUESTS_PER_HOUR) {
            throw new \Exception(sprintf(
                'Rate limit exceeded. Maximum %d password reset requests per hour.',
                self::MAX_REQUESTS_PER_HOUR
            ));
        }

        // Revoke any existing pending tokens for this user
        $this->tokenRepository->revokeAllForUser($user);

        // Create new token
        $token = new PasswordResetToken();
        $token->setUser($user);
        $token->setCreatedBy($admin);
        $token->setIpAddress($ipAddress);

        $this->entityManager->persist($token);
        $this->entityManager->flush();

        // Send email
        $this->sendPasswordResetEmail($token);

        $this->audit->log('password.reset.requested', [
            'target_email' => $user->getEmail(),
            'initiated_by' => 'admin',
            'token_id' => $token->getId(),
            'expires_at' => $token->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ], $user->getId(), $admin);

        return $token;
    }

    /**
     * Request a password reset for a user (self-service by the user entering
     * their e-mail address or username).
     *
     * @throws \Exception if rate limit exceeded
     */
    public function requestPasswordResetByEmail(string $identifier, ?string $ipAddress = null): ?PasswordResetToken
    {
        // Resolve like login does: e-mail first, then username (both unique).
        // We don't reveal whether the identifier exists - callers always report success.
        $repo = $this->entityManager->getRepository(User::class);
        $user = $repo->findOneBy(['email' => $identifier])
            ?? $repo->findOneBy(['username' => $identifier]);

        if (!$user) {
            // Log the attempt but don't reveal that the identifier doesn't exist
            $this->audit->log('password.reset.requested', [
                'identifier' => $identifier,
                'initiated_by' => 'self',
                'outcome' => 'unknown_account',
            ]);
            return null;
        }

        // Check if user is active
        if (!$user->getIsActive()) {
            $this->audit->log('password.reset.requested', [
                'identifier' => $identifier,
                'initiated_by' => 'self',
                'outcome' => 'account_inactive',
            ], $user->getId(), null, LogLevel::WARNING);
            return null;
        }

        // Check rate limiting
        $recentCount = $this->tokenRepository->countRecentByUser($user, 1);
        if ($recentCount >= self::MAX_REQUESTS_PER_HOUR) {
            throw new \Exception(sprintf(
                'Too many password reset requests. Please try again later.',
                self::MAX_REQUESTS_PER_HOUR
            ));
        }

        // If a pending, unexpired token already exists, RE-SEND the same link
        // instead of minting a new one. Requesting twice (impatience, e-mail
        // latency, Gmail threading) would otherwise revoke the earlier link,
        // so whichever e-mail the user opens might carry a dead token.
        $existing = $this->tokenRepository->findActiveByUser($user)[0] ?? null;
        if ($existing !== null) {
            $this->sendPasswordResetEmail($existing);
            $this->audit->log('password.reset.requested', [
                'identifier' => $identifier,
                'initiated_by' => 'self',
                'outcome' => 'existing_link_resent',
                'token_id' => $existing->getId(),
            ], $user->getId());
            return $existing;
        }

        // Revoke any expired/stale pending tokens for this user
        $this->tokenRepository->revokeAllForUser($user);

        // Create new token - user is their own "creator" for self-service resets
        $token = new PasswordResetToken();
        $token->setUser($user);
        $token->setCreatedBy($user); // Self-service: user is creator
        $token->setIpAddress($ipAddress);

        $this->entityManager->persist($token);
        $this->entityManager->flush();

        // Send email
        $this->sendPasswordResetEmail($token);

        $this->audit->log('password.reset.requested', [
            'identifier' => $identifier,
            'initiated_by' => 'self',
            'outcome' => 'link_sent',
            'token_id' => $token->getId(),
            'expires_at' => $token->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ], $user->getId());

        return $token;
    }

    /**
     * Validate a password reset token
     */
    public function validateToken(string $tokenString): ?PasswordResetToken
    {
        $token = $this->tokenRepository->findValidToken($tokenString);

        if (!$token) {
            // No part of the submitted token is logged.
            $this->logger->warning('Invalid or expired password reset token attempted');
            return null;
        }

        return $token;
    }

    /**
     * Validate password meets requirements
     *
     * @throws \InvalidArgumentException if password doesn't meet requirements
     *         (distinct type: callers must NOT report this as a token problem)
     */
    public function validatePassword(string $password): void
    {
        // The shared policy (App\Validator\PasswordPolicy) — same rules as the API
        // and invitation acceptance.
        $violations = $this->validator->validate($password, [new NotBlank(), new PasswordPolicy()]);

        if (count($violations) > 0) {
            $errors = [];
            foreach ($violations as $violation) {
                $errors[] = (string) $violation->getMessage();
            }

            throw new \InvalidArgumentException(implode(' ', $errors));
        }
    }

    /**
     * Reset the password using a valid token
     *
     * @throws \Exception if token is invalid or expired
     */
    public function resetPassword(string $tokenString, string $newPassword): User
    {
        $token = $this->tokenRepository->findValidToken($tokenString);

        if (!$token) {
            throw new \Exception('Invalid or expired password reset token.');
        }

        // Validate password requirements
        $this->validatePassword($newPassword);

        $user = $token->getUser();
        $admin = $token->getCreatedBy();

        // Hash and set the new password
        $hashedPassword = $this->passwordHasher->hashPassword($user, $newPassword);
        $user->setPassword($hashedPassword);

        // Mark token as used
        $token->markAsUsed();

        $this->entityManager->flush();

        // Revoke any outstanding refresh tokens so a previously-stolen token cannot
        // survive the reset (access tokens are stateless and expire on their own).
        $this->entityManager->createQuery(
            'DELETE FROM App\Entity\RefreshToken r WHERE r.username = :username'
        )->setParameter('username', $user->getUserIdentifier())->execute();

        $this->audit->log('password.reset.completed', [
            'target_email' => $user->getEmail(),
            'token_id' => $token->getId(),
        ], $user->getId());

        // Send notification to admin who initiated the reset
        if ($admin) {
            $this->sendAdminNotificationEmail($admin, $user);
        }

        return $user;
    }

    /**
     * Send password reset email
     */
    private function sendPasswordResetEmail(PasswordResetToken $token): void
    {
        $user = $token->getUser();
        $resetUrl = sprintf('%s/reset-password?token=%s', $this->clientAppUrl, $token->getToken());

        $email = (new TemplatedEmail())
            ->from(sprintf('%s <%s>', $this->mailFromName, $this->mailFromAddress))
            ->to($user->getEmail())
            ->subject('Password Reset Request - Starlinger RECO')
            ->htmlTemplate('emails/user/password_reset.html.twig')
            ->context([
                'user' => $user,
                'token' => $token,
                'resetUrl' => $resetUrl,
                'expirationHours' => PasswordResetToken::DEFAULT_EXPIRATION_HOURS,
            ]);

        $this->mailer->send($email);

        $this->logger->info('Password reset email sent', [
            'user_id' => $user->getId(),
            'user_email' => $user->getEmail(),
        ]);
    }

    /**
     * Send notification email to admin when user completes password reset
     */
    private function sendAdminNotificationEmail(User $admin, User $user): void
    {
        $email = (new TemplatedEmail())
            ->from(sprintf('%s <%s>', $this->mailFromName, $this->mailFromAddress))
            ->to($admin->getEmail())
            ->subject('Password Reset Completed - Starlinger RECO')
            ->htmlTemplate('emails/user/password_reset_completed.html.twig')
            ->context([
                'admin' => $admin,
                'user' => $user,
                'completedAt' => new \DateTime(),
            ]);

        $this->mailer->send($email);

        $this->logger->info('Admin notification email sent for password reset completion', [
            'admin_id' => $admin->getId(),
            'admin_email' => $admin->getEmail(),
            'user_id' => $user->getId(),
            'user_email' => $user->getEmail(),
        ]);
    }

    /**
     * Get token info for validation endpoint (without exposing sensitive data)
     */
    public function getTokenInfo(PasswordResetToken $token): array
    {
        return [
            'valid' => $token->canBeUsed(),
            'email' => $token->getPartialEmail(),
            'expiresAt' => $token->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Cleanup expired tokens
     */
    public function cleanupExpiredTokens(): int
    {
        return $this->tokenRepository->markExpiredTokens();
    }

    /**
     * Delete old tokens
     */
    public function deleteOldTokens(int $daysOld = 30): int
    {
        return $this->tokenRepository->deleteOldTokens($daysOld);
    }
}
