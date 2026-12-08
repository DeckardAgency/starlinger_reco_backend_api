<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CSRF defence for cookie-authenticated writes.
 *
 * The auth cookie is issued with SameSite=None (frontend and API are on
 * different origins), so the browser attaches it to cross-site requests. A
 * multipart/form-data POST is a CORS "simple" request and triggers no preflight,
 * so an auto-submitting attacker form could drive a state change as the victim.
 * Every unsafe-method request that carries the BEARER auth cookie must therefore
 * present an Origin the CORS config trusts.
 *
 * The scope is narrow on purpose:
 *  - Safe methods (GET/HEAD/OPTIONS) are never checked.
 *  - Requests without the BEARER cookie are skipped: API clients that
 *    authenticate with the Authorization header are not exposed to CSRF.
 *    Login, refresh and logout are the exception: they issue or end the cookies,
 *    so a foreign page must not drive them either (it could log the visitor into
 *    another account, or out), and they are checked with or without a cookie.
 *  - Enforced on the Origin header. Browsers always send Origin on cross-site
 *    POST/PUT/PATCH/DELETE, so a mismatching Origin is rejected; without Origin a
 *    request is refused only when Sec-Fetch-Site says cross-site. Requests from
 *    the same origin that omit both pass.
 *  - ApiWriteContentTypeSubscriber refuses the content types a cross-site form can
 *    send, as a second line behind this check.
 */
final class CsrfOriginSubscriber implements EventSubscriberInterface
{
    private const AUTH_COOKIE = 'BEARER';
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    /** Routes that issue or end the auth cookies: checked even without a BEARER cookie. */
    private const SESSION_ROUTES = ['api_login_check', 'gesdinet_jwt_refresh_token', 'api_logout'];

    public function __construct(private readonly string $allowedOriginRegex)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Priority 9: after the router (32), so the route name is known, and before
        // the firewall (8), so a refused login or refresh issues no cookies.
        return [KernelEvents::REQUEST => ['onKernelRequest', 9]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return;
        }

        if (!$request->cookies->has(self::AUTH_COOKIE)
            && !in_array($request->attributes->get('_route'), self::SESSION_ROUTES, true)) {
            return;
        }

        $origin = $request->headers->get('Origin');
        if ($origin === null || $origin === '') {
            // Browsers send Origin on every cross-site write; should one not, its
            // Fetch Metadata still tells a cross-site request apart.
            if ($request->headers->get('Sec-Fetch-Site') === 'cross-site') {
                throw new AccessDeniedHttpException('Cross-origin state-changing request rejected.');
            }

            return;
        }

        if ($this->allowedOriginRegex === '' || !preg_match('#' . $this->allowedOriginRegex . '#i', $origin)) {
            throw new AccessDeniedHttpException('Cross-origin state-changing request rejected.');
        }
    }
}
