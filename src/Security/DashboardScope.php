<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Which tenant's figures the current user may see on the dashboard endpoints.
 *
 * Admins see all clients (null). Everyone else — customers, client admins, client
 * agents, finance — is scoped to their OWN client. A non-admin without a client is
 * refused: returning "no client filter" for them would expose every tenant's figures.
 */
final class DashboardScope
{
    public function __construct(private readonly Security $security)
    {
    }

    /**
     * @return int|null the client id to filter by, or null for "all clients" (admins only)
     *
     * @throws AccessDeniedHttpException for a non-admin that belongs to no client
     */
    public function clientIdForCurrentUser(): ?int
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        if (in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return null;
        }

        $clientId = $user->getClient()?->getId();
        if ($clientId === null) {
            throw new AccessDeniedHttpException('Your account is not associated with a client.');
        }

        return $clientId;
    }
}
