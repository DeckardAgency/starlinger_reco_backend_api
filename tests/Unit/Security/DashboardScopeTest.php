<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\Client;
use App\Entity\User;
use App\Security\DashboardScope;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

final class DashboardScopeTest extends TestCase
{
    public function testAdminIsNotScoped(): void
    {
        self::assertNull($this->scope($this->user(['ROLE_ADMIN'], null))->clientIdForCurrentUser());
        // An admin that happens to belong to a client still sees everything.
        self::assertNull($this->scope($this->user(['ROLE_ADMIN'], 7))->clientIdForCurrentUser());
    }

    public function testEveryNonAdminRoleIsScopedToItsOwnClient(): void
    {
        foreach (['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE', 'ROLE_USER_CLIENT_AGENT'] as $role) {
            self::assertSame(7, $this->scope($this->user([$role], 7))->clientIdForCurrentUser(), $role);
        }
    }

    public function testNonAdminWithoutClientIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('not associated with a client');

        $this->scope($this->user(['ROLE_CLIENT_ADMIN'], null))->clientIdForCurrentUser();
    }

    public function testAnonymousIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Authentication required.');

        $this->scope(null)->clientIdForCurrentUser();
    }

    public function testForeignUserClassIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->scope(new InMemoryUser('someone', null, ['ROLE_ADMIN']))->clientIdForCurrentUser();
    }

    private function scope(?UserInterface $user): DashboardScope
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new DashboardScope($security);
    }

    /** @param string[] $roles */
    private function user(array $roles, ?int $clientId): User
    {
        $user = (new User())->setId(1)->setEmail('user@example.test');
        $user->setRoles($roles);
        $user->setClient($clientId !== null ? (new Client())->setId($clientId) : null);

        return $user;
    }
}
