<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Security\LoginUserChecker;
use App\Security\UserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * UserChecker (JWT and refresh firewalls) refuses deactivated accounts only;
 * LoginUserChecker (login firewall) also refuses locked ones.
 */
final class UserCheckerTest extends TestCase
{
    public function testActiveUserPassesBothCheckers(): void
    {
        $user = $this->user();

        (new UserChecker())->checkPreAuth($user);
        (new UserChecker())->checkPostAuth($user);
        (new LoginUserChecker())->checkPreAuth($user);
        (new LoginUserChecker())->checkPostAuth($user);

        $this->expectNotToPerformAssertions();
    }

    public function testInactiveUserIsRefusedByBothCheckersWithTheGenericMessage(): void
    {
        $user = $this->user()->setIsActive(false);

        foreach ([new UserChecker(), new LoginUserChecker()] as $checker) {
            try {
                $checker->checkPreAuth($user);
                self::fail($checker::class . ' must refuse an inactive user');
            } catch (CustomUserMessageAccountStatusException $e) {
                self::assertSame('Invalid credentials.', $e->getMessageKey(), $checker::class);
            }
        }
    }

    public function testLockedUserIsRefusedOnLoginOnly(): void
    {
        $user = $this->user()->setLockedUntil(new \DateTime('+10 minutes'));

        // A lock must not end a live session.
        (new UserChecker())->checkPreAuth($user);

        try {
            (new LoginUserChecker())->checkPreAuth($user);
            self::fail('a locked user must not log in');
        } catch (CustomUserMessageAccountStatusException $e) {
            self::assertSame('Invalid credentials.', $e->getMessageKey(), 'the lock is not revealed');
        }
    }

    public function testExpiredLockNoLongerBlocksLogin(): void
    {
        $user = $this->user()->setLockedUntil(new \DateTime('-1 second'));

        (new LoginUserChecker())->checkPreAuth($user);

        $this->expectNotToPerformAssertions();
    }

    public function testOtherUserClassesAreIgnored(): void
    {
        $other = new InMemoryUser('someone', null);

        (new UserChecker())->checkPreAuth($other);
        (new LoginUserChecker())->checkPreAuth($other);

        $this->expectNotToPerformAssertions();
    }

    private function user(): User
    {
        return (new User())->setEmail('user@example.test');
    }
}
