<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Roles;
use App\Service\AuditLogger;
use App\Service\LoginAttemptService;
use App\Service\RequestInput;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

class AuthenticationSubscriber implements EventSubscriberInterface
{
    /** A hash of no real password, made once per process by the configured hasher. */
    private ?string $dummyHash = null;

    public function __construct(
        private LoginAttemptService $loginAttemptService,
        private UserRepository $userRepository,
        private RequestStack $requestStack,
        private AuditLogger $audit,
        private PasswordHasherFactoryInterface $hashers,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            Events::AUTHENTICATION_SUCCESS => 'onAuthenticationSuccess',
            Events::AUTHENTICATION_FAILURE => 'onAuthenticationFailure',
        ];
    }

    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$user instanceof User) {
            return;
        }

        $this->loginAttemptService->recordSuccessfulLogin($user);

        // Lexik fires this event for the refresh endpoint as well.
        $isRefresh = $this->requestStack->getCurrentRequest()?->attributes->get('_route') === 'gesdinet_jwt_refresh_token';
        if (!$isRefresh) {
            $this->loginAttemptService->recordLogin($user);
        }
        $this->audit->log($isRefresh ? 'token.refresh.success' : 'login.success', [], $user->getId(), $user);
    }

    public function onAuthenticationFailure(AuthenticationFailureEvent $event): void
    {
        // Maintain the lockout counter server-side, but never reveal account existence,
        // remaining-attempt counts, or lock state in the response: those differences let
        // an attacker enumerate valid accounts and read per-account lock state. Every
        // failure returns the same generic 401 that Lexik returns for unknown users.
        $request = $this->requestStack->getCurrentRequest();
        $identifier = null;
        $user = null;
        $reason = 'bad_credentials';
        if ($request) {
            $content = json_decode($request->getContent(), true);
            $username = is_array($content) ? ($content['username'] ?? null) : null;

            if (is_string($username) && $username !== '') {
                // Resolve exactly like login does (email first, then username), so the
                // lockout counter also covers logins by username.
                $identifier = $username;
                $user = $this->userRepository->loadUserByIdentifier($username);
                if (!$user instanceof User) {
                    $reason = 'unknown_account';
                } elseif ($this->loginAttemptService->checkAccountLock($user)['locked']) {
                    $reason = 'account_locked';
                } else {
                    if (!$user->getIsActive()) {
                        $reason = 'account_inactive';
                    } elseif (!Roles::mayLogIn($user->getRoles())) {
                        $reason = 'no_login_role';
                    }
                    $this->loginAttemptService->recordFailedAttempt($user);
                }
            }
        }

        // Only a wrong password of a usable account costs a hash check; an unknown,
        // locked, inactive or switched-off account is refused before it. Spend the same
        // check on a dummy hash then, so the response time does not tell them apart.
        if (!self::passwordWasChecked($event->getException())) {
            $body = $request ? json_decode($request->getContent(), true) : null;
            $this->spendAHashCheck((string) RequestInput::string(is_array($body) ? ($body['password'] ?? null) : null));
        }

        // The audit trail does record WHY (never the password); the response does not.
        $this->audit->log('login.failure', [
            'identifier' => $identifier,
            'reason' => $reason,
        ], $user instanceof User ? $user->getId() : null, null, LogLevel::WARNING);

        $event->setResponse(new JsonResponse([
            'code' => 401,
            'message' => 'Invalid credentials.',
        ], 401));
    }

    /** A wrong password is a bare BadCredentialsException; refusals before the check differ. */
    private static function passwordWasChecked(AuthenticationException $exception): bool
    {
        return $exception instanceof BadCredentialsException && $exception->getPrevious() === null;
    }

    private function spendAHashCheck(string $password): void
    {
        $hasher = $this->hashers->getPasswordHasher(User::class);
        $this->dummyHash ??= $hasher->hash(bin2hex(random_bytes(16)));
        $hasher->verify($this->dummyHash, $password);
    }
}
