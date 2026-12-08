<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\LoginRateLimitSubscriber;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Limits mirror config/packages/rate_limiter.yaml, on in-memory storage so nothing
 * is left behind in the shared cache.
 */
final class LoginRateLimitSubscriberTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>, string}> audit calls: event, context, level */
    private array $audited = [];
    private ?User $currentUser = null;
    private LoginRateLimitSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->audited = [];
        $this->currentUser = null;

        $audit = $this->createStub(AuditLogger::class);
        $audit->method('log')->willReturnCallback(function (string $event, array $context = [], $target = null, $actor = null, string $level = 'info'): void {
            $this->audited[] = [$event, $context, $level];
        });
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturnCallback(fn () => $this->currentUser);

        // One known account (id 41) that logs in by e-mail or by username.
        $account = (new User())->setId(41)->setEmail('known@example.test');
        $users = $this->createStub(UserRepository::class);
        $users->method('loadUserByIdentifier')->willReturnCallback(
            static fn (string $id): ?User => in_array(mb_strtolower($id), ['known@example.test', 'known'], true) ? $account : null
        );

        $this->subscriber = new LoginRateLimitSubscriber(
            $users,
            $this->factory('login', 5, '1 minute'),
            $this->factory('login_username', 10, '15 minutes'),
            $this->factory('sensitive_operations', 3, '5 minutes'),
            $this->factory('api', 300, '1 minute'),
            $security,
            $audit
        );
    }

    public function testAuthPassRunsBeforeTheFirewallAndTheBaselinePassAfterIt(): void
    {
        self::assertSame(
            [KernelEvents::REQUEST => [['onAuthSensitiveRequest', 10], ['onApiRequest', 7]]],
            LoginRateLimitSubscriber::getSubscribedEvents()
        );
    }

    public function testSixthLoginFromOneIpIsRejectedAndAudited(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->subscriber->onAuthSensitiveRequest($this->login('user' . $i . '@example.test', '198.51.100.1'));
        }
        self::assertSame([], $this->audited);

        try {
            $this->subscriber->onAuthSensitiveRequest($this->login('user6@example.test', '198.51.100.1'));
            self::fail('the sixth login of the minute must be rejected');
        } catch (TooManyRequestsHttpException $e) {
            self::assertSame(429, $e->getStatusCode());
            self::assertSame('Too many attempts. Please try again later.', $e->getMessage());
            $retryAfter = (int) $e->getHeaders()['Retry-After'];
            self::assertGreaterThan(0, $retryAfter);
            self::assertLessThanOrEqual(120, $retryAfter, 'within the sliding window');
        }
        self::assertSame([['rate_limit.exceeded', ['limiter' => 'login_ip'], 'warning']], $this->audited);

        // Another address is not affected.
        $this->subscriber->onAuthSensitiveRequest($this->login('user6@example.test', '198.51.100.2'));
    }

    public function testEleventhLoginForOneIdentifierIsRejectedAcrossRotatingIps(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            // The identifier is counted case-insensitively.
            $name = $i % 2 === 0 ? 'Victim@Example.Test' : 'victim@example.test';
            $this->subscriber->onAuthSensitiveRequest($this->login($name, '198.51.100.' . $i));
        }

        try {
            $this->subscriber->onAuthSensitiveRequest($this->login('victim@example.test', '198.51.100.200'));
            self::fail('the eleventh attempt on one identifier must be rejected');
        } catch (TooManyRequestsHttpException) {
        }
        self::assertSame(
            [['rate_limit.exceeded', ['limiter' => 'login_identifier', 'identifier' => 'victim@example.test'], 'warning']],
            $this->audited
        );

        // A different identifier from a fresh address still gets through.
        $this->subscriber->onAuthSensitiveRequest($this->login('other@example.test', '198.51.100.201'));
    }

    public function testEMailUsernameAndPaddedSpellingsOfOneAccountShareOneBucket(): void
    {
        $spellings = ['known@example.test', 'known', ' KNOWN@example.test ', 'Known'];
        for ($i = 1; $i <= 10; ++$i) {
            $this->subscriber->onAuthSensitiveRequest($this->login($spellings[$i % 4], '198.51.100.' . $i));
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $this->subscriber->onAuthSensitiveRequest($this->login('known', '198.51.100.99'));
    }

    /** @return iterable<string, array{string}> */
    public static function encodedLoginPaths(): iterable
    {
        yield 'encoded underscore' => ['/api/login%5Fcheck'];
        yield 'encoded letter of the prefix' => ['/%61pi/login_check'];
    }

    #[DataProvider('encodedLoginPaths')]
    public function testAnEncodedPathIsTheSameLoginForTheLimiter(string $path): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->subscriber->onAuthSensitiveRequest($this->event($path, 'POST', '198.51.100.77', '{"username":"x' . $i . '@example.test"}'));
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $this->subscriber->onAuthSensitiveRequest($this->event($path, 'POST', '198.51.100.77', '{"username":"x6@example.test"}'));
    }

    public function testAnEncodedApiPathCountsAgainstTheBaseline(): void
    {
        for ($i = 1; $i <= 300; ++$i) {
            $this->subscriber->onApiRequest($this->event('/%61pi/v1/products', 'GET', '198.51.100.78'));
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $this->subscriber->onApiRequest($this->event('/api/v1/products', 'GET', '198.51.100.78'));
    }

    public function testLoginBodyWithoutAUsableUsernameOnlyCountsPerIp(): void
    {
        $bodies = ['not json', '[]', '{"username":""}', '{"username":["a","b"]}', '{"username":123}', ''];
        foreach (array_slice($bodies, 0, 5) as $body) {
            $this->subscriber->onAuthSensitiveRequest($this->event('/api/login_check', 'POST', '198.51.100.9', $body));
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $this->subscriber->onAuthSensitiveRequest($this->event('/api/login_check', 'POST', '198.51.100.9', $bodies[5]));
    }

    public function testForgotAndResetPasswordHaveSeparateBudgetsOfThreePerIp(): void
    {
        foreach (['/api/auth/forgot-password' => 'forgot_password_ip', '/api/auth/reset-password' => 'reset_password_ip'] as $path => $limiter) {
            $this->audited = [];
            for ($i = 1; $i <= 3; ++$i) {
                $this->subscriber->onAuthSensitiveRequest($this->event($path, 'POST', '198.51.100.20'));
            }

            try {
                $this->subscriber->onAuthSensitiveRequest($this->event($path, 'POST', '198.51.100.20'));
                self::fail('the fourth call to ' . $path . ' must be rejected');
            } catch (TooManyRequestsHttpException) {
            }
            self::assertSame([['rate_limit.exceeded', ['limiter' => $limiter], 'warning']], $this->audited, $path);

            $this->subscriber->onAuthSensitiveRequest($this->event($path, 'POST', '198.51.100.21'));
        }
    }

    public function testOtherPathsAndSubRequestsAreNotThrottledByTheAuthPass(): void
    {
        for ($i = 1; $i <= 20; ++$i) {
            $this->subscriber->onAuthSensitiveRequest($this->event('/api/v1/products', 'GET', '198.51.100.30'));
            $this->subscriber->onAuthSensitiveRequest($this->event('/api/auth/validate-reset-token/abc', 'GET', '198.51.100.30'));
            $this->subscriber->onAuthSensitiveRequest(
                $this->event('/api/login_check', 'POST', '198.51.100.30', '{"username":"a@example.test"}', HttpKernelInterface::SUB_REQUEST)
            );
        }

        self::assertSame([], $this->audited);
    }

    public function testBaselineLimitIsKeyedOnTheAuthenticatedUserNotTheAddress(): void
    {
        $this->currentUser = (new User())->setEmail('heavy@example.test');
        for ($i = 1; $i <= 300; ++$i) {
            // Rotating addresses do not give the same user a fresh budget.
            $this->subscriber->onApiRequest($this->event('/api/v1/products', 'GET', '203.0.113.' . ($i % 250)));
        }

        try {
            $this->subscriber->onApiRequest($this->event('/api/v1/products', 'GET', '203.0.113.251'));
            self::fail('request 301 of the minute must be rejected');
        } catch (TooManyRequestsHttpException) {
        }
        self::assertSame([], $this->audited, 'the baseline limiter is not a security event');

        // Another user behind the very same address has their own budget.
        $this->currentUser = (new User())->setEmail('light@example.test');
        $this->subscriber->onApiRequest($this->event('/api/v1/products', 'GET', '203.0.113.251'));
    }

    public function testAnonymousBaselineLimitIsKeyedOnTheAddress(): void
    {
        for ($i = 1; $i <= 300; ++$i) {
            $this->subscriber->onApiRequest($this->event('/api/v1/docs', 'GET', '203.0.113.5'));
        }
        // Outside /api nothing is counted, and another address is unaffected.
        $this->subscriber->onApiRequest($this->event('/health', 'GET', '203.0.113.5'));
        $this->subscriber->onApiRequest($this->event('/api/v1/docs', 'GET', '203.0.113.6'));
        $this->subscriber->onApiRequest($this->event('/api/v1/docs', 'GET', '203.0.113.5', null, HttpKernelInterface::SUB_REQUEST));

        $this->expectException(TooManyRequestsHttpException::class);
        $this->subscriber->onApiRequest($this->event('/api/v1/docs', 'GET', '203.0.113.5'));
    }

    private function factory(string $id, int $limit, string $interval): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval],
            new InMemoryStorage()
        );
    }

    private function login(string $username, string $ip): RequestEvent
    {
        return $this->event('/api/login_check', 'POST', $ip, json_encode(['username' => $username, 'password' => 'x']));
    }

    private function event(string $path, string $method, string $ip, ?string $body = null, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create($path, $method, [], [], [], ['REMOTE_ADDR' => $ip], $body);
        // What the router sets: it matches the decoded path.
        $routes = [
            '/api/login_check' => LoginRateLimitSubscriber::LOGIN_ROUTE,
            '/api/auth/forgot-password' => LoginRateLimitSubscriber::FORGOT_PASSWORD_ROUTE,
            '/api/auth/reset-password' => LoginRateLimitSubscriber::RESET_PASSWORD_ROUTE,
        ];
        $request->attributes->set('_route', $routes[rawurldecode($request->getPathInfo())] ?? null);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}
