<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\PasswordResetToken;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordResetTokenTest extends TestCase
{
    public function testNewTokenIsPendingRandomAndExpiresInOneHour(): void
    {
        $token = new PasswordResetToken();

        self::assertSame(PasswordResetToken::STATUS_PENDING, $token->getStatus());
        self::assertTrue($token->isPending());
        self::assertTrue($token->canBeUsed());
        self::assertFalse($token->isExpired());
        self::assertMatchesRegularExpression('/^[0-9a-f]{128}$/', (string) $token->getPlainToken());
        self::assertSame(hash('sha256', (string) $token->getPlainToken()), $token->getToken(), 'only the SHA-256 is stored');
        self::assertNotSame($token->getPlainToken(), (new PasswordResetToken())->getPlainToken());
        self::assertSame(1, PasswordResetToken::DEFAULT_EXPIRATION_HOURS);
        self::assertEqualsWithDelta(time() + 3600, $token->getExpiresAt()->getTimestamp(), 2);
    }

    public function testExpiredTokenCannotBeUsed(): void
    {
        $token = (new PasswordResetToken())->setExpiresAt(new \DateTime('-1 second'));

        self::assertTrue($token->isExpired());
        self::assertTrue($token->isPending(), 'the stored status is unchanged until cleanup');
        self::assertFalse($token->canBeUsed());

        $this->expectException(\LogicException::class);
        $token->markAsUsed();
    }

    public function testUsingATokenStampsItAndMakesItSingleUse(): void
    {
        $token = new PasswordResetToken();

        $token->markAsUsed();

        self::assertTrue($token->isUsed());
        self::assertFalse($token->canBeUsed());
        self::assertEqualsWithDelta(time(), $token->getUsedAt()->getTimestamp(), 2);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Token cannot be used');
        $token->markAsUsed();
    }

    public function testRevokedTokenCannotBeUsed(): void
    {
        $token = new PasswordResetToken();
        $token->markAsRevoked();

        self::assertTrue($token->isRevoked());
        self::assertFalse($token->canBeUsed());

        $this->expectException(\LogicException::class);
        $token->markAsUsed();
    }

    public function testExpiredStatusCannotBeUsed(): void
    {
        $token = new PasswordResetToken();
        $token->markAsExpired();

        self::assertSame(PasswordResetToken::STATUS_EXPIRED, $token->getStatus());
        self::assertFalse($token->canBeUsed());
    }

    public function testUsedTokenCanNeitherBeRevokedNorExpired(): void
    {
        $token = new PasswordResetToken();
        $token->markAsUsed();

        try {
            $token->markAsRevoked();
            self::fail('a used token must not be revoked');
        } catch (\LogicException $e) {
            self::assertSame('Cannot revoke a used token', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot expire a used token');
        $token->markAsExpired();
    }

    public function testUnknownStatusIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new PasswordResetToken())->setStatus('archived');
    }

    /** @return iterable<string, array{string, string}> */
    public static function emails(): iterable
    {
        yield 'regular' => ['jane.doe@example.test', 'j***@example.test'];
        yield 'single character' => ['j@example.test', 'j***@example.test'];
        yield 'no at sign is returned as is' => ['jane', 'jane'];
    }

    #[DataProvider('emails')]
    public function testPartialEmailShowsOnlyTheFirstCharacter(string $email, string $expected): void
    {
        $token = (new PasswordResetToken())->setUser((new User())->setEmail($email));

        self::assertSame($expected, $token->getPartialEmail());
    }

    public function testPartialEmailWithoutUserIsNull(): void
    {
        self::assertNull((new PasswordResetToken())->getPartialEmail());
    }

    public function testCustomExpiration(): void
    {
        $token = (new PasswordResetToken())->setDefaultExpiration(24);

        self::assertEqualsWithDelta(time() + 86400, $token->getExpiresAt()->getTimestamp(), 2);
    }
}
