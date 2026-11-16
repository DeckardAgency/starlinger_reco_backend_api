<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\PasswordResetToken;
use App\Entity\RefreshToken;
use App\Entity\User;
use App\Entity\UserInvitation;
use App\Service\SecurityTokenCleaner;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * app:security:cleanup-tokens / SecurityTokenCleaner.
 *
 * The cleanup is global by nature (it purges every expired token), so the whole test
 * runs inside ONE database transaction that is rolled back in tearDown: neither the
 * fixtures nor the purge of unrelated rows in the shared database is ever committed.
 */
final class SecurityTokenCleanupTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        $this->conn->beginTransaction();
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->conn) && $this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testCleanupPurgesOnlyWhatIsNoLongerUsable(): void
    {
        $user = (new User())
            ->setEmail('cleanup-' . $this->suffix . '@example.test')
            ->setFirstName('Clean')
            ->setLastName('Up');
        $user->setPassword('not-used-in-tests');
        $user->setRoles(['ROLE_CLIENT']);
        $this->em->persist($user);

        $resetExpired = $this->resetToken($user);   // pending, past expiry  -> marked expired
        $resetOldUsed = $this->resetToken($user);   // used 40 days ago      -> deleted
        $resetValid = $this->resetToken($user);     // pending, still valid  -> untouched
        $invExpired = $this->invitation('expired', $user);   // pending, past expiry   -> marked expired
        $invOldDone = $this->invitation('done', $user);      // completed 40 days ago  -> deleted
        $invValid = $this->invitation('valid', $user);       // pending, still valid   -> untouched
        $refreshExpired = $this->refreshToken($user, '-1 day');
        $refreshValid = $this->refreshToken($user, '+1 day');
        $this->em->flush();

        $this->conn->executeStatement("UPDATE password_reset_token SET expires_at = NOW() - INTERVAL 2 HOUR WHERE id = ?", [$resetExpired->getId()]);
        $this->conn->executeStatement("UPDATE password_reset_token SET status = 'used', created_at = NOW() - INTERVAL 40 DAY, expires_at = NOW() - INTERVAL 40 DAY WHERE id = ?", [$resetOldUsed->getId()]);
        $this->conn->executeStatement("UPDATE user_invitation SET expires_at = NOW() - INTERVAL 1 DAY WHERE id = ?", [$invExpired->getId()]);
        $this->conn->executeStatement("UPDATE user_invitation SET status = 'completed', updated_at = NOW() - INTERVAL 40 DAY WHERE id = ?", [$invOldDone->getId()]);
        $this->em->clear();

        $result = self::getContainer()->get(SecurityTokenCleaner::class)->cleanup(30);

        self::assertGreaterThanOrEqual(1, $result['resetTokensExpired']);
        self::assertGreaterThanOrEqual(1, $result['resetTokensDeleted']);
        self::assertGreaterThanOrEqual(1, $result['invitationsExpired']);
        self::assertGreaterThanOrEqual(1, $result['invitationsDeleted']);
        self::assertGreaterThanOrEqual(1, $result['refreshTokensDeleted']);

        self::assertSame('expired', $this->conn->fetchOne('SELECT status FROM password_reset_token WHERE id = ?', [$resetExpired->getId()]));
        self::assertFalse($this->conn->fetchOne('SELECT status FROM password_reset_token WHERE id = ?', [$resetOldUsed->getId()]));
        self::assertSame('pending', $this->conn->fetchOne('SELECT status FROM password_reset_token WHERE id = ?', [$resetValid->getId()]));

        self::assertSame('expired', $this->conn->fetchOne('SELECT status FROM user_invitation WHERE id = ?', [$invExpired->getId()]));
        self::assertFalse($this->conn->fetchOne('SELECT status FROM user_invitation WHERE id = ?', [$invOldDone->getId()]));
        self::assertSame('pending', $this->conn->fetchOne('SELECT status FROM user_invitation WHERE id = ?', [$invValid->getId()]));

        self::assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM refresh_tokens WHERE refresh_token = ?', [$refreshExpired]));
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM refresh_tokens WHERE refresh_token = ?', [$refreshValid]));
    }

    public function testCommandIsRegistered(): void
    {
        $command = (new Application(self::$kernel))->find('app:security:cleanup-tokens');

        self::assertSame('30', $command->getDefinition()->getOption('retention-days')->getDefault());
    }

    private function resetToken(User $user): PasswordResetToken
    {
        $token = new PasswordResetToken();
        $token->setUser($user);
        $token->setCreatedBy($user);
        $this->em->persist($token);

        return $token;
    }

    private function invitation(string $tag, User $createdBy): UserInvitation
    {
        $invitation = (new UserInvitation())
            ->setEmail('cleanup-' . $tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Clean')
            ->setLastName('Up');
        $invitation->generateToken();
        $invitation->setDefaultExpiration(7);
        $invitation->setRoles(['ROLE_CLIENT']);
        $invitation->setCreatedBy($createdBy);
        $this->em->persist($invitation);

        return $invitation;
    }

    private function refreshToken(User $user, string $valid): string
    {
        $value = bin2hex(random_bytes(32));
        $token = new RefreshToken();
        $token->setRefreshToken($value);
        $token->setUsername($user->getEmail());
        $token->setValid(new \DateTime($valid));
        $this->em->persist($token);

        return $value;
    }
}
