<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use Psr\Log\LogLevel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Throttles the API surface in two passes:
 *
 *  1. onAuthSensitiveRequest (priority 10, after the router, before the security
 *     firewall): tight limits on unauthenticated auth endpoints, so brute force is
 *     blocked before credentials are checked:
 *       - /api/login_check          : per IP and per account (credential stuffing)
 *       - /api/auth/forgot-password : per IP (email bombing / enumeration)
 *       - /api/auth/reset-password  : per IP (token probing)
 *     They are matched by route name, not by the raw path: router and firewall decode
 *     the path, so /%61pi/login_check is the same login and must hit the same limits.
 *
 *  2. onApiRequest (priority 7, after the firewall): a generous baseline limit on
 *     every /api request, keyed on the authenticated user identity (falling back to IP
 *     for anonymous traffic). Keying on the validated identity rather than the raw
 *     token means an attacker cannot mint fresh buckets by rotating fake tokens (the
 *     firewall rejects them first), and users behind a shared egress (e.g. server-side
 *     rendering) are counted individually.
 */
class LoginRateLimitSubscriber implements EventSubscriberInterface
{
    public const LOGIN_ROUTE = 'api_login_check';
    public const FORGOT_PASSWORD_ROUTE = 'forgot_password';
    public const RESET_PASSWORD_ROUTE = 'reset_password';

    public function __construct(
        private UserRepository $users,
        private RateLimiterFactoryInterface $loginLimiter,
        private RateLimiterFactoryInterface $loginUsernameLimiter,
        private RateLimiterFactoryInterface $sensitiveOperationsLimiter,
        private RateLimiterFactoryInterface $apiLimiter,
        private Security $security,
        private AuditLogger $audit
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // The security firewall authenticates on kernel.request at priority 8, so the
        // auth-sensitive pass sits above it (10) and the baseline pass sits below it (7).
        return [
            KernelEvents::REQUEST => [
                ['onAuthSensitiveRequest', 10],
                ['onApiRequest', 7],
            ],
        ];
    }

    public function onAuthSensitiveRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $ip = $request->getClientIp() ?? 'unknown';

        if ($route === self::LOGIN_ROUTE) {
            $this->enforce($this->loginLimiter->create($ip), 'login_ip');

            $content = json_decode($request->getContent(), true);
            $username = is_array($content) ? ($content['username'] ?? null) : null;
            if (is_string($username) && trim($username) !== '') {
                $this->enforce($this->loginUsernameLimiter->create(self::identifierKey($username, $this->users->loadUserByIdentifier(trim($username)))), 'login_identifier', $username);
            }
            return;
        }

        if ($route === self::FORGOT_PASSWORD_ROUTE) {
            $this->enforce($this->sensitiveOperationsLimiter->create('forgot_' . $ip), 'forgot_password_ip');
            return;
        }

        if ($route === self::RESET_PASSWORD_ROUTE) {
            $this->enforce($this->sensitiveOperationsLimiter->create('reset_' . $ip), 'reset_password_ip');
        }
    }

    /**
     * One bucket per account: an existing account is keyed on its id, so its e-mail, its
     * username and every spelling the database collation treats as equal share it. An
     * unknown identifier is keyed on its trimmed, lower-cased form.
     */
    public static function identifierKey(string $username, ?UserInterface $account): string
    {
        if ($account instanceof User && $account->getId() !== null) {
            return 'login_user_' . $account->getId();
        }

        return 'login_' . mb_strtolower(trim($username));
    }

    public function onApiRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        // Decoded like the router and the firewall decode it: /%61pi/... is /api/...
        if (!str_starts_with(rawurldecode($request->getPathInfo()), '/api')) {
            return;
        }

        // Prefer the firewall-validated identity; anonymous traffic falls back to IP.
        $user = $this->security->getUser();
        $key = $user !== null
            ? 'user_' . $user->getUserIdentifier()
            : 'ip_' . ($request->getClientIp() ?? 'unknown');

        $this->enforce($this->apiLimiter->create('api_' . $key));
    }

    /**
     * @param string|null $auditLimiter set for the auth-sensitive limiters: a hit there is
     *                                  a security event (brute force / enumeration) and is
     *                                  audited; the general API limiter is not
     */
    private function enforce(LimiterInterface $limiter, ?string $auditLimiter = null, ?string $identifier = null): void
    {
        $limit = $limiter->consume(1);
        if (!$limit->isAccepted()) {
            if ($auditLimiter !== null) {
                $this->audit->log('rate_limit.exceeded', array_filter([
                    'limiter' => $auditLimiter,
                    'identifier' => $identifier,
                ]), null, null, LogLevel::WARNING);
            }

            throw new TooManyRequestsHttpException(
                $limit->getRetryAfter()->getTimestamp() - time(),
                'Too many attempts. Please try again later.'
            );
        }
    }
}
