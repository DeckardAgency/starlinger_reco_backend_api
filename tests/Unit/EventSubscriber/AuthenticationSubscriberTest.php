<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\AuthenticationSubscriber;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use App\Service\LoginAttemptService;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Login bookkeeping with the real LoginAttemptService: failed attempts are counted
 * and lead to a lock, the response never says why a login failed, and the audit
 * record does.
 */
final class AuthenticationSubscriberTest extends TestCase
{
    /** @var list<array{event: string, context: array<string, mixed>, target: ?int, level: string}> */
    private array $audited = [];
    /** @var array<string, User> */
    private array $users = [];
    private RequestStack $requestStack;
    private AuthenticationSubscriber $subscriber;
    /** password checks the subscriber spent on the dummy hash */
    private int $dummyChecks = 0;

    protected function setUp(): void
    {
        $this->audited = [];
        $this->users = [];
        $this->requestStack = new RequestStack();

        $audit = $this->createStub(AuditLogger::class);
        $audit->method('log')->willReturnCallback(function (string $event, array $context = [], ?int $target = null, ?User $actor = null, string $level = 'info'): void {
            $this->audited[] = ['event' => $event, 'context' => $context, 'target' => $target, 'level' => $level];
        });
        $repository = $this->createStub(UserRepository::class);
        $repository->method('loadUserByIdentifier')->willReturnCallback(fn (string $id) => $this->users[$id] ?? null);

        $this->dummyChecks = 0;
        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('hash')->willReturn('dummy-hash');
        $hasher->method('verify')->willReturnCallback(function (string $hash): bool {
            self::assertSame('dummy-hash', $hash);
            ++$this->dummyChecks;

            return false;
        });
        $hashers = $this->createStub(PasswordHasherFactoryInterface::class);
        $hashers->method('getPasswordHasher')->willReturn($hasher);

        $this->subscriber = new AuthenticationSubscriber(
            new LoginAttemptService($this->createStub(EntityManagerInterface::class), new NullLogger(), $audit),
            $repository,
            $this->requestStack,
            $audit,
            $hashers
        );
    }

    public function testSubscribesToTheLexikLoginEvents(): void
    {
        self::assertSame(
            [Events::AUTHENTICATION_SUCCESS => 'onAuthenticationSuccess', Events::AUTHENTICATION_FAILURE => 'onAuthenticationFailure'],
            AuthenticationSubscriber::getSubscribedEvents()
        );
    }

    public function testRefusalsBeforeThePasswordCheckSpendADummyCheckAndAWrongPasswordDoesNot(): void
    {
        $refusals = [
            'unknown account' => new BadCredentialsException('Bad credentials.', 0, new UserNotFoundException()),
            'locked, inactive or switched-off account' => new CustomUserMessageAccountStatusException('Invalid credentials.'),
        ];
        foreach ($refusals as $label => $exception) {
            $this->dummyChecks = 0;
            $this->requestStack->push(Request::create('/api/login_check', 'POST', [], [], [], [], '{"username":"x@example.test","password":"guess"}'));
            $this->subscriber->onAuthenticationFailure(new AuthenticationFailureEvent($exception, new Response()));
            self::assertSame(1, $this->dummyChecks, $label);
        }

        $this->dummyChecks = 0;
        $this->requestStack->push(Request::create('/api/login_check', 'POST', [], [], [], [], '{"username":"x@example.test","password":"guess"}'));
        $this->subscriber->onAuthenticationFailure(new AuthenticationFailureEvent(new BadCredentialsException('The presented password is invalid.'), new Response()));
        self::assertSame(0, $this->dummyChecks, 'a wrong password was already checked against the real hash');
    }

    public function testWrongPasswordCountsAndAnswersWithTheGenericMessage(): void
    {
        $user = $this->knownUser('jane@example.test');

        $event = $this->failedLogin('jane@example.test');

        self::assertSame(1, $user->getFailedLoginAttempts());
        self::assertNotNull($user->getLastFailedLoginAt());
        self::assertFalse($user->isLocked());
        $this->assertGenericResponse($event);
        self::assertSame(
            [['event' => 'login.failure', 'context' => ['identifier' => 'jane@example.test', 'reason' => 'bad_credentials'], 'target' => 5, 'level' => 'warning']],
            $this->audited
        );
    }

    public function testAFinanceLoginIsRecordedWithItsReasonAndAnsweredGenerically(): void
    {
        $this->knownUser('finance@example.test')->setRoles(['ROLE_FINANCE']);

        $event = $this->failedLogin('finance@example.test');

        $this->assertGenericResponse($event);
        self::assertSame('no_login_role', $this->audited[0]['context']['reason']);
    }

    public function testFifthFailureLocksTheAccountForThirtyMinutes(): void
    {
        $user = $this->knownUser('jane@example.test');

        for ($i = 1; $i <= 4; ++$i) {
            $this->failedLogin('jane@example.test');
            self::assertFalse($user->isLocked(), "attempt $i must not lock yet");
        }
        $event = $this->failedLogin('jane@example.test');

        self::assertSame(5, $user->getFailedLoginAttempts());
        self::assertTrue($user->isLocked());
        self::assertSame(30, $user->getRemainingLockMinutes());
        $this->assertGenericResponse($event);

        $events = array_column($this->audited, 'event');
        self::assertSame(1, count(array_keys($events, 'account.locked', true)), 'the lock is audited once');
        $locked = $this->audited[array_search('account.locked', $events, true)];
        self::assertSame(5, $locked['context']['failed_attempts']);
        self::assertSame('jane@example.test', $locked['context']['target_email']);
        self::assertSame('warning', $locked['level']);
    }

    public function testAttemptsOnALockedAccountAreNotCountedAndNotRevealed(): void
    {
        $user = $this->knownUser('jane@example.test');
        $user->setFailedLoginAttempts(5)->setLockedUntil(new \DateTime('+20 minutes'));
        $lockedUntil = $user->getLockedUntil();

        $event = $this->failedLogin('jane@example.test');

        self::assertSame(5, $user->getFailedLoginAttempts());
        self::assertEquals($lockedUntil, $user->getLockedUntil(), 'further attempts must not extend the lock');
        $this->assertGenericResponse($event);
        self::assertSame('account_locked', $this->audited[0]['context']['reason']);
    }

    public function testFailureCounterStartsOverAfterFifteenQuietMinutes(): void
    {
        $user = $this->knownUser('jane@example.test');
        $user->setFailedLoginAttempts(4)->setLastFailedLoginAt(new \DateTime('-16 minutes'));

        $this->failedLogin('jane@example.test');

        self::assertSame(1, $user->getFailedLoginAttempts());
        self::assertFalse($user->isLocked());
    }

    public function testRecentFailuresKeepCounting(): void
    {
        $user = $this->knownUser('jane@example.test');
        $user->setFailedLoginAttempts(4)->setLastFailedLoginAt(new \DateTime('-14 minutes'));

        $this->failedLogin('jane@example.test');

        self::assertSame(5, $user->getFailedLoginAttempts());
        self::assertTrue($user->isLocked());
    }

    public function testInactiveAccountIsCountedAndAuditedAsInactive(): void
    {
        $user = $this->knownUser('jane@example.test')->setIsActive(false);

        $event = $this->failedLogin('jane@example.test');

        self::assertSame(1, $user->getFailedLoginAttempts());
        $this->assertGenericResponse($event);
        self::assertSame('account_inactive', $this->audited[0]['context']['reason']);
    }

    public function testUnknownAccountGetsTheSameAnswer(): void
    {
        $event = $this->failedLogin('nobody@example.test');

        $this->assertGenericResponse($event);
        self::assertSame(
            [['event' => 'login.failure', 'context' => ['identifier' => 'nobody@example.test', 'reason' => 'unknown_account'], 'target' => null, 'level' => 'warning']],
            $this->audited
        );
    }

    public function testUnusableRequestBodiesStillGetTheGenericAnswer(): void
    {
        foreach (['not json', '[]', '{"username":""}', '{"username":["a"]}', '{"username":7}', ''] as $body) {
            $this->audited = [];
            $event = $this->failedLogin(null, $body);

            $this->assertGenericResponse($event);
            self::assertSame(['identifier' => null, 'reason' => 'bad_credentials'], $this->audited[0]['context'], $body);
        }
    }

    public function testFailureWithoutACurrentRequestStillAnswers(): void
    {
        $event = new AuthenticationFailureEvent(new BadCredentialsException(), new Response());
        $this->subscriber->onAuthenticationFailure($event);

        $this->assertGenericResponse($event);
    }

    public function testSuccessfulLoginClearsTheCounterAndIsAudited(): void
    {
        $user = $this->knownUser('jane@example.test');
        $user->setFailedLoginAttempts(3)->setLastFailedLoginAt(new \DateTime('-1 minute'));
        $this->requestStack->push(Request::create('/api/login_check', 'POST'));

        $this->subscriber->onAuthenticationSuccess(new AuthenticationSuccessEvent([], $user, new Response()));

        self::assertSame(0, $user->getFailedLoginAttempts());
        self::assertNull($user->getLastFailedLoginAt());
        self::assertSame([['event' => 'login.success', 'context' => [], 'target' => 5, 'level' => 'info']], $this->audited);
    }

    public function testRefreshIsAuditedAsARefresh(): void
    {
        $user = $this->knownUser('jane@example.test');
        // Matched like the router matches it: the subscriber looks at the route, not the raw path.
        $refresh = Request::create('/api/token/refresh', 'POST');
        $refresh->attributes->set('_route', 'gesdinet_jwt_refresh_token');
        $this->requestStack->push($refresh);

        $this->subscriber->onAuthenticationSuccess(new AuthenticationSuccessEvent([], $user, new Response()));

        self::assertSame('token.refresh.success', $this->audited[0]['event']);
    }

    public function testForeignUserClassIsIgnoredOnSuccess(): void
    {
        $this->subscriber->onAuthenticationSuccess(
            new AuthenticationSuccessEvent([], new InMemoryUser('someone', null), new Response())
        );

        self::assertSame([], $this->audited);
    }

    private function knownUser(string $email): User
    {
        return $this->users[$email] = (new User())->setId(5)->setEmail($email)->setRoles(['ROLE_CLIENT']);
    }

    private function failedLogin(?string $username, ?string $rawBody = null): AuthenticationFailureEvent
    {
        $body = $rawBody ?? json_encode(['username' => $username, 'password' => 'Wrong-Password-1']);
        while ($this->requestStack->pop() !== null) {
        }
        $this->requestStack->push(Request::create('/api/login_check', 'POST', [], [], [], [], $body));

        $event = new AuthenticationFailureEvent(new BadCredentialsException(), new Response());
        $this->subscriber->onAuthenticationFailure($event);

        return $event;
    }

    private function assertGenericResponse(AuthenticationFailureEvent $event): void
    {
        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['code' => 401, 'message' => 'Invalid credentials.'], json_decode((string) $response->getContent(), true));
    }
}
