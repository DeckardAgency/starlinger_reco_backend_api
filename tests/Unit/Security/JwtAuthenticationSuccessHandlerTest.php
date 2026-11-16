<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Security\JwtAuthenticationSuccessHandler;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class JwtAuthenticationSuccessHandlerTest extends TestCase
{
    private const JWT = 'header.payload.signature';

    public function testCookieLoginKeepsTheAuthCookieAndLeaksNoToken(): void
    {
        $user = (new User())->setId(42)->setEmail('jane@example.test')->setFirstName('Jane')->setLastName('Doe');
        $user->setRoles(['ROLE_CLIENT_ADMIN']);
        $user->setPassword('stored-hash');

        $response = $this->handler(true)->onAuthenticationSuccess(
            new Request(),
            new UsernamePasswordToken($user, 'login', $user->getRoles())
        );

        // With the token in a cookie the login answers 204; the profile is read from /api/me.
        self::assertSame(204, $response->getStatusCode());
        self::assertStringNotContainsString(self::JWT, (string) $response->getContent(), 'the token never appears in the body');
        self::assertStringNotContainsString('stored-hash', (string) $response->getContent());

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies, 'the cookie set by the parent handler survives');
        self::assertSame('BEARER', $cookies[0]->getName());
        self::assertSame(self::JWT, $cookies[0]->getValue());
        self::assertTrue($cookies[0]->isHttpOnly());
    }

    public function testWithoutCookieProvidersTheTokenStaysInTheBody(): void
    {
        $user = (new User())->setId(1)->setEmail('jane@example.test')->setFirstName('Jane')->setLastName('Doe');

        $response = $this->handler(false)->onAuthenticationSuccess(
            new Request(),
            new UsernamePasswordToken($user, 'login', $user->getRoles())
        );
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::JWT, $body['token']);
        self::assertSame(
            ['id' => 1, 'email' => 'jane@example.test', 'firstName' => 'Jane', 'lastName' => 'Doe', 'roles' => ['ROLE_USER']],
            $body['user']
        );
        self::assertSame([], $response->headers->getCookies());
    }

    public function testForeignUserClassGetsNoProfile(): void
    {
        $user = new InMemoryUser('someone', null, ['ROLE_USER']);

        $response = $this->handler(false)->onAuthenticationSuccess(
            new Request(),
            new UsernamePasswordToken($user, 'login', $user->getRoles())
        );

        self::assertArrayNotHasKey('user', json_decode((string) $response->getContent(), true));
    }

    private function handler(bool $withCookie): JwtAuthenticationSuccessHandler
    {
        $jwtManager = $this->createStub(JWTTokenManagerInterface::class);
        $jwtManager->method('create')->willReturn(self::JWT);

        $providers = $withCookie
            ? [new JWTCookieProvider('BEARER', 3600, 'lax', '/', null, false, true)]
            : [];

        return new JwtAuthenticationSuccessHandler($jwtManager, new EventDispatcher(), $providers, true);
    }
}
