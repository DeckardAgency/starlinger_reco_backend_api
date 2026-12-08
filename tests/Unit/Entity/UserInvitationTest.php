<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\UserInvitation;
use PHPUnit\Framework\TestCase;

final class UserInvitationTest extends TestCase
{
    public function testNewInvitationIsPendingRandomAndExpiresInSevenDays(): void
    {
        $invitation = new UserInvitation();

        self::assertSame(UserInvitation::STATUS_PENDING, $invitation->getStatus());
        self::assertTrue($invitation->canBeCompleted());
        self::assertFalse($invitation->getIsExpired());
        self::assertMatchesRegularExpression('/^[0-9a-f]{128}$/', (string) $invitation->getPlainToken());
        self::assertSame(hash('sha256', (string) $invitation->getPlainToken()), $invitation->getToken(), 'only the SHA-256 is stored');
        self::assertNotSame($invitation->getPlainToken(), (new UserInvitation())->getPlainToken());
        self::assertEqualsWithDelta(time() + 7 * 86400, $invitation->getExpiresAt()->getTimestamp(), 2);
        self::assertSame(['ROLE_USER', 'ROLE_CLIENT'], $invitation->getRoles(), 'default is a plain customer');
    }

    public function testCompletionStampsTheInvitationAndIsSingleUse(): void
    {
        $invitation = new UserInvitation();

        $invitation->markAsCompleted();

        self::assertTrue($invitation->isCompleted());
        self::assertFalse($invitation->canBeCompleted());
        self::assertEqualsWithDelta(time(), $invitation->getCompletedAt()->getTimestamp(), 2);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Invitation cannot be completed');
        $invitation->markAsCompleted();
    }

    public function testExpiredInvitationCannotBeCompleted(): void
    {
        $invitation = (new UserInvitation())->setExpiresAt(new \DateTime('-1 second'));

        self::assertTrue($invitation->isExpired());
        self::assertTrue($invitation->getIsExpired());
        self::assertTrue($invitation->isPending());
        self::assertFalse($invitation->canBeCompleted());

        $this->expectException(\LogicException::class);
        $invitation->markAsCompleted();
    }

    public function testRevokedAndExpiredStatusesCannotBeCompleted(): void
    {
        $revoked = new UserInvitation();
        $revoked->markAsRevoked();
        self::assertTrue($revoked->isRevoked());
        self::assertFalse($revoked->canBeCompleted());

        $expired = new UserInvitation();
        $expired->markAsExpired();
        self::assertSame(UserInvitation::STATUS_EXPIRED, $expired->getStatus());
        self::assertFalse($expired->canBeCompleted());
    }

    public function testCompletedInvitationCanNeitherBeRevokedNorExpired(): void
    {
        $invitation = new UserInvitation();
        $invitation->markAsCompleted();

        try {
            $invitation->markAsRevoked();
            self::fail('a completed invitation must not be revoked');
        } catch (\LogicException $e) {
            self::assertSame('Cannot revoke a completed invitation', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot expire a completed invitation');
        $invitation->markAsExpired();
    }

    public function testUnknownStatusIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new UserInvitation())->setStatus('accepted');
    }

    public function testFullNameAndCustomExpiration(): void
    {
        $invitation = (new UserInvitation())->setFirstName('Jane')->setLastName('Doe')->setDefaultExpiration(1);

        self::assertSame('Jane Doe', $invitation->getFullName());
        self::assertEqualsWithDelta(time() + 86400, $invitation->getExpiresAt()->getTimestamp(), 2);
    }
}
