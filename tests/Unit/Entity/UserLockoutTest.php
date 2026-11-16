<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

final class UserLockoutTest extends TestCase
{
    public function testNewUserIsActiveUnlockedAndHasNoFailures(): void
    {
        $user = new User();

        self::assertTrue($user->getIsActive());
        self::assertFalse($user->isLocked());
        self::assertSame(0, $user->getFailedLoginAttempts());
        self::assertNull($user->getLastFailedLoginAt());
        self::assertNull($user->getLockedUntil());
        self::assertSame(0, $user->getRemainingLockMinutes());
    }

    public function testIncrementCountsAndStampsTheAttempt(): void
    {
        $user = new User();
        $before = new \DateTime('-1 second');

        $user->incrementFailedLoginAttempts()->incrementFailedLoginAttempts();

        self::assertSame(2, $user->getFailedLoginAttempts());
        self::assertGreaterThanOrEqual($before, $user->getLastFailedLoginAt());
        self::assertFalse($user->isLocked(), 'counting alone does not lock');
    }

    public function testLockLastsForTheGivenMinutes(): void
    {
        $user = (new User())->lockAccount(30);

        self::assertTrue($user->isLocked());
        self::assertSame(30, $user->getRemainingLockMinutes());
        self::assertEqualsWithDelta(time() + 1800, $user->getLockedUntil()->getTimestamp(), 2);

        self::assertSame(5, (new User())->lockAccount(5)->getRemainingLockMinutes());
    }

    public function testRemainingMinutesRoundUp(): void
    {
        $user = (new User())->setLockedUntil(new \DateTime('+61 seconds'));
        self::assertSame(2, $user->getRemainingLockMinutes());

        $user->setLockedUntil(new \DateTime('+20 seconds'));
        self::assertSame(1, $user->getRemainingLockMinutes());
    }

    public function testLockInThePastIsNoLock(): void
    {
        $user = (new User())->setLockedUntil(new \DateTime('-1 second'));

        self::assertFalse($user->isLocked());
        self::assertSame(0, $user->getRemainingLockMinutes());
    }

    public function testResetClearsCounterStampAndLock(): void
    {
        $user = (new User())->incrementFailedLoginAttempts()->lockAccount();

        $user->resetFailedLoginAttempts();

        self::assertSame(0, $user->getFailedLoginAttempts());
        self::assertNull($user->getLastFailedLoginAt());
        self::assertNull($user->getLockedUntil());
        self::assertFalse($user->isLocked());
    }

    public function testRolesAlwaysContainRoleUserOnce(): void
    {
        $user = new User();
        self::assertSame(['ROLE_USER'], $user->getRoles());

        $user->setRoles(['ROLE_ADMIN', 'ROLE_USER', 'ROLE_ADMIN']);
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], array_values($user->getRoles()));
    }

    public function testIdentifierIsTheEmailWhateverTheUsername(): void
    {
        $user = (new User())->setEmail('jane@example.test')->setUsername('jane');

        self::assertSame('jane@example.test', $user->getUserIdentifier());
        self::assertSame('', (new User())->getUserIdentifier());
    }

    public function testEraseCredentialsDropsBothPlainPasswords(): void
    {
        $user = (new User())->setPlainPassword('New-Password-1')->setCurrentPassword('Old-Password-1');

        $user->eraseCredentials();

        self::assertNull($user->getPlainPassword());
        self::assertNull($user->getCurrentPassword());
    }

    public function testFullName(): void
    {
        self::assertSame('Jane Doe', (new User())->setFirstName('Jane')->setLastName('Doe')->getFullName());
    }
}
