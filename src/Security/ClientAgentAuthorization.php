<?php

namespace App\Security;

use App\Entity\Client;
use App\Entity\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Single source of truth for "may this user act on behalf of another client?".
 *
 * A user may set `onBehalfOfClient` (on an order) only when:
 *   1. they hold {@see self::ROLE_CLIENT_AGENT}, and
 *   2. their own company is flagged {@see Client::getIsClientAgent()}, and
 *   3. that company manages the target client ({@see Client::managesClient()}), and
 *   4. the target client is switched on ({@see Client::allowsAccess()}).
 *
 * Admins bypass the check.
 *
 * The refusals never name the target company: an agent must not learn the name of
 * a company its own company does not manage, and an unknown id is refused with the
 * same answer as a company that exists ({@see self::denyUnknownClient()}).
 */
final class ClientAgentAuthorization
{
    public const ROLE_CLIENT_AGENT = 'ROLE_USER_CLIENT_AGENT';
    public const ROLE_ADMIN = 'ROLE_ADMIN';

    public const NOT_MANAGED = 'Your company does not manage this client.';

    /**
     * Whether the user is even permitted to *attempt* acting on behalf of a
     * client (i.e. is an agent or an admin). Callers use this to decide between
     * validating the request and stripping the on-behalf-of fields entirely.
     */
    public function mayActOnBehalf(User $user): bool
    {
        $roles = $user->getRoles();

        return in_array(self::ROLE_CLIENT_AGENT, $roles, true)
            || in_array(self::ROLE_ADMIN, $roles, true);
    }

    /**
     * Assert the user may act on behalf of $client. A null client is a no-op
     * (nothing is being delegated). Admins are allowed unconditionally.
     *
     * @throws AccessDeniedHttpException when the user is not an authorised agent
     *                                   for the target client.
     */
    public function assertCanActFor(User $user, ?Client $client): void
    {
        if ($client === null) {
            return;
        }

        if (in_array(self::ROLE_ADMIN, $user->getRoles(), true)) {
            return;
        }

        if (!$this->agentCompanyOf($user)->managesClient($client)) {
            throw new AccessDeniedHttpException(self::NOT_MANAGED);
        }

        if (!$client->allowsAccess()) {
            throw new AccessDeniedHttpException('This client is not active.');
        }
    }

    /**
     * The answer for a client id that does not exist: an admin gets 404, everybody
     * else exactly the refusal they would get for an existing company they may not
     * act for, so the answer does not tell existing ids from missing ones.
     *
     * @throws NotFoundHttpException|AccessDeniedHttpException always
     */
    public function denyUnknownClient(User $user): never
    {
        if (in_array(self::ROLE_ADMIN, $user->getRoles(), true)) {
            throw new NotFoundHttpException('Client not found.');
        }

        $this->agentCompanyOf($user);

        throw new AccessDeniedHttpException(self::NOT_MANAGED);
    }

    /**
     * The company of an agent that may delegate.
     *
     * @throws AccessDeniedHttpException when the user is no agent or the company is not an agent company
     */
    private function agentCompanyOf(User $user): Client
    {
        if (!in_array(self::ROLE_CLIENT_AGENT, $user->getRoles(), true)) {
            throw new AccessDeniedHttpException('You are not allowed to act on behalf of other clients.');
        }

        $agentClient = $user->getClient();
        if ($agentClient === null || !$agentClient->getIsClientAgent()) {
            throw new AccessDeniedHttpException('Your company is not configured as a client agent.');
        }

        return $agentClient;
    }

    /**
     * Assert the user may act on behalf of the per-item clients of a collection.
     * Each element is expected to expose getOnBehalfOfClient().
     *
     * @param iterable<object> $items
     */
    public function assertCanActForItems(User $user, iterable $items): void
    {
        foreach ($items as $item) {
            if (method_exists($item, 'getOnBehalfOfClient')) {
                $this->assertCanActFor($user, $item->getOnBehalfOfClient());
            }
        }
    }

    /**
     * Strip every on-behalf-of reference (entity-level and per-item) so a user who
     * may not delegate can never have one persisted. The $entity must expose
     * set/getOnBehalfOfClient and the $items each expose set/getOnBehalfOfClient.
     *
     * @param iterable<object> $items
     */
    public function stripOnBehalfOf(object $entity, iterable $items): void
    {
        if (method_exists($entity, 'setOnBehalfOfClient')) {
            $entity->setOnBehalfOfClient(null);
        }
        foreach ($items as $item) {
            if (method_exists($item, 'setOnBehalfOfClient')) {
                $item->setOnBehalfOfClient(null);
            }
        }
    }
}
