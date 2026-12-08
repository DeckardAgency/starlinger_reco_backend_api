<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\SessionRevoker;
use App\Service\AuditLogger;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Stateless-JWT logout: revokes the user's refresh tokens and clears the HttpOnly
 * access and refresh cookies.
 *
 * It lives below the refresh cookie's path (/api/token/refresh), on a firewall without
 * the jwt authenticator (security.yaml, `logout`), because a logout usually comes
 * after the 15-minute access token has expired: behind the jwt firewall that answered
 * 401 and left the 30-day refresh token alive. The session is identified by the
 * refresh token (cookie, or `refresh_token` in a JSON body), else by a still-valid
 * access token (cookie or Authorization header). The answer is always 200 with both
 * cookies cleared, whether or not a session was found. CsrfOriginSubscriber refuses
 * a foreign Origin, so another site cannot log the user out.
 */
#[AsController]
final class LogoutController
{
    public function __construct(
        private readonly RefreshTokenManagerInterface $refreshTokens,
        private readonly JWTTokenManagerInterface $accessTokens,
        private readonly UserRepository $users,
        private readonly SessionRevoker $sessions,
        private readonly AuditLogger $audit,
        // The same providers and settings the cookies are issued with, so the clearing
        // cookies always carry the same name, path, domain, Secure, SameSite and
        // Partitioned attributes. A browser ignores a clear that does not match
        // (prod issues SameSite=None; Partitioned).
        #[Autowire(service: 'lexik_jwt_authentication.cookie_provider.BEARER')] private readonly JWTCookieProvider $bearerCookieProvider,
        #[Autowire('%gesdinet_jwt_refresh_token.token_parameter_name%')] private readonly string $refreshCookieName,
        #[Autowire('%gesdinet_jwt_refresh_token.cookie%')] private readonly array $refreshCookie
    ) {
    }

    #[Route('/api/token/refresh/logout', name: 'api_logout', methods: ['POST'])]
    public function logout(Request $request): JsonResponse
    {
        $user = $this->sessionUser($request);
        if ($user instanceof User) {
            $this->sessions->revokeRefreshTokens($user->getUserIdentifier());
            $this->audit->log('logout', [], $user->getId(), $user);
        }

        $response = new JsonResponse(['success' => true]);
        // Clear both cookies, with the attributes they were set with (see constructor).
        // (The provider insists on a three-part JWT, hence the placeholder that is blanked.)
        $response->headers->setCookie($this->bearerCookieProvider->createCookie('x.x.x', null, 1)->withValue(''));
        $response->headers->setCookie(Cookie::create(
            $this->refreshCookieName,
            '',
            1,
            $this->refreshCookie['path'],
            $this->refreshCookie['domain'],
            $this->refreshCookie['secure'],
            $this->refreshCookie['http_only'],
            false,
            $this->refreshCookie['same_site'],
            $this->refreshCookie['partitioned']
        ));

        return $response;
    }

    private function sessionUser(Request $request): ?User
    {
        $body = json_decode($request->getContent(), true);
        $refresh = $request->cookies->get($this->refreshCookieName)
            ?? (is_array($body) && is_string($body[$this->refreshCookieName] ?? null) ? $body[$this->refreshCookieName] : null);
        if (is_string($refresh) && $refresh !== '') {
            $stored = $this->refreshTokens->get($refresh);
            if ($stored !== null && $stored->getUsername() !== null) {
                $user = $this->users->loadUserByIdentifier($stored->getUsername());

                return $user instanceof User ? $user : null;
            }
        }

        $access = $request->cookies->get('BEARER');
        $header = (string) $request->headers->get('Authorization', '');
        if ((!is_string($access) || $access === '') && str_starts_with($header, 'Bearer ')) {
            $access = substr($header, 7);
        }
        if (is_string($access) && $access !== '') {
            try {
                $payload = $this->accessTokens->parse($access);
            } catch (JWTDecodeFailureException) {
                return null; // expired or forged: nothing to identify the session by
            }
            $user = isset($payload['email']) ? $this->users->loadUserByIdentifier((string) $payload['email']) : null;

            return $user instanceof User ? $user : null;
        }

        return null;
    }
}
