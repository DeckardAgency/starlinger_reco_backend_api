<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\Client;
use App\Entity\User;
use App\Security\LoginUserChecker;
use App\Security\UserChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * UserChecker (JWT and refresh firewalls) refuses deactivated accounts and accounts
 * without a role that may log in; LoginUserChecker (login firewall) also refuses
 * locked ones.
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

    /** @return iterable<string, array{string[]}> */
    public static function rolesThatMayNotLogIn(): iterable
    {
        yield 'finance only' => [['ROLE_FINANCE']];
        yield 'no role' => [[]];
        yield 'only ROLE_USER' => [['ROLE_USER']];
    }

    /** @param string[] $roles */
    #[DataProvider('rolesThatMayNotLogIn')]
    public function testAccountWithoutALoginRoleIsRefusedByBothCheckersWithTheGenericMessage(array $roles): void
    {
        $user = $this->user()->setRoles($roles);

        foreach ([new UserChecker(), new LoginUserChecker()] as $checker) {
            try {
                $checker->checkPreAuth($user);
                self::fail($checker::class . ' must refuse an account that may not log in');
            } catch (CustomUserMessageAccountStatusException $e) {
                self::assertSame('Invalid credentials.', $e->getMessageKey(), $checker::class);
            }
        }
    }

    public function testFinanceTogetherWithAShopRoleLogsIn(): void
    {
        $user = $this->user()->setRoles(['ROLE_FINANCE', 'ROLE_CLIENT']);

        (new UserChecker())->checkPreAuth($user);
        (new LoginUserChecker())->checkPreAuth($user);

        $this->expectNotToPerformAssertions();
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

    /**
     * The import leaves Starlinger admins without a company or in a company it makes
     * inactive (no abas or VAT number): they still log in to the admin app. A customer
     * of an inactive company does not.
     */
    public function testAnAdminLogsInWhateverHappensToItsCompany(): void
    {
        $inactive = (new Client())->setName('Inactive')->setIsActive(false);
        $archived = (new Client())->setName('Archived')->setIsArchived(true);
        foreach ([null, $inactive, $archived] as $company) {
            $admin = $this->user()->setRoles(['ROLE_ADMIN', 'ROLE_CLIENT_ADMIN'])->setClient($company);
            (new UserChecker())->checkPreAuth($admin);
            (new LoginUserChecker())->checkPreAuth($admin);
        }

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new LoginUserChecker())->checkPreAuth($this->user()->setClient($inactive));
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
        return (new User())->setEmail('user@example.test')->setRoles(['ROLE_CLIENT']);
    }
}
