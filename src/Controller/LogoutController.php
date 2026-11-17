<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Stateless-JWT logout: clears the HttpOnly access + refresh cookies and revokes the
 * user's stored refresh tokens so a stolen refresh token cannot be reused after logout.
 */
class LogoutController extends AbstractController
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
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

    #[Route('/api/logout', name: 'api_logout', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function logout(): JsonResponse
    {
        $user = $this->security->getUser();
        if ($user instanceof User) {
            $this->entityManager->createQuery(
                'DELETE FROM App\Entity\RefreshToken r WHERE r.username = :username'
            )->setParameter('username', $user->getUserIdentifier())->execute();

            $this->audit->log('logout', [], $user->getId());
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
}
