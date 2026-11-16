<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use App\Service\LoginAttemptService;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

class AuthenticationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private LoginAttemptService $loginAttemptService,
        private UserRepository $userRepository,
        private RequestStack $requestStack,
        private AuditLogger $audit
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

        // Reset failed login attempts on successful login
        $this->loginAttemptService->recordSuccessfulLogin($user);

        // Lexik fires this event for the refresh endpoint as well.
        $isRefresh = $this->requestStack->getCurrentRequest()?->getPathInfo() === '/api/token/refresh';
        $this->audit->log($isRefresh ? 'token.refresh.success' : 'login.success', [], $user->getId(), $user);
    }

    public function onAuthenticationFailure(AuthenticationFailureEvent $event): void
    {
        // Maintain the lockout counter server-side, but NEVER reveal account existence,
        // remaining-attempt counts, or lock state in the response — those differences let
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
                    }
                    $this->loginAttemptService->recordFailedAttempt($user);
                }
            }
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
}
