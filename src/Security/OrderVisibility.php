<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;

/**
 * Which orders a caller other than an administrator may see. One rule for the order
 * resources (OrderClientExtension), the order voter, the Excel export and the
 * dashboard:
 *
 *  - the orders that belong to the caller's company (Order::$client), whoever placed
 *    them, an agent included;
 *  - an agent company also sees the orders it placed for a customer, for as long as
 *    it still manages that customer;
 *  - a caller without a company sees the own orders that belong to no company;
 *  - drafts are personal: a draft is seen (and so changed, submitted or deleted) by
 *    the user who created it and nobody else, colleagues and client admins included.
 *
 * The company an order belongs to is stored on the order, so moving a user to another
 * company takes none of their orders along. Dashboard figures (sql()) count the
 * company's drafts without showing them.
 */
final class OrderVisibility
{
    /** Restricts the query to the orders $user may see; $order is the order's alias. */
    public static function restrict(QueryBuilder $queryBuilder, string $order, User $user, string $prefix): void
    {
        $queryBuilder
            ->andWhere(sprintf(
                '((%1$s.isDraft = true AND IDENTITY(%1$s.user) = :%2$s_user) OR (%1$s.isDraft = false AND %3$s))',
                $order,
                $prefix,
                self::placedOrders($queryBuilder, $order, $user, $prefix)
            ))
            ->setParameter($prefix . '_user', $user->getId());
    }

    public static function allows(User $user, Order $order): bool
    {
        if ($order->isDraft()) {
            return $order->getUser()?->getId() === $user->getId();
        }

        $company = $user->getClient();
        $owner = $order->getClient();
        if ($company === null) {
            return $owner === null && $order->getUser()?->getId() === $user->getId();
        }
        if ($owner === null) {
            return false;
        }
        if ($owner->getId() === $company->getId()) {
            return true;
        }

        return $order->getPlacedByClient()?->getId() === $company->getId()
            && in_array($owner->getId(), self::managedClientIds($company), true);
    }

    /** The DQL condition for the placed orders $user may see (sets its own parameters). */
    private static function placedOrders(QueryBuilder $queryBuilder, string $order, User $user, string $prefix): string
    {
        $company = $user->getClient();
        if ($company === null) {
            return sprintf('IDENTITY(%1$s.user) = :%2$s_user AND %1$s.client IS NULL', $order, $prefix);
        }

        $queryBuilder->setParameter($prefix . '_client', $company->getId());
        $condition = sprintf('IDENTITY(%s.client) = :%s_client', $order, $prefix);
        $managed = self::managedClientIds($company);
        if ($managed === []) {
            return $condition;
        }

        $queryBuilder->setParameter($prefix . '_managed', $managed);

        return sprintf(
            '(%1$s OR (IDENTITY(%2$s.placedByClient) = :%3$s_client AND IDENTITY(%2$s.client) IN (:%3$s_managed)))',
            $condition,
            $order,
            $prefix
        );
    }

    /**
     * The same rule in SQL for a company id (the dashboard), `$order` being the alias
     * of the `order` table and `:$parameter` the company id.
     */
    public static function sql(string $order, string $parameter): string
    {
        return sprintf(
            '(%1$s.client_id = :%2$s OR (%1$s.placed_by_client_id = :%2$s AND %1$s.client_id IN ('
            . 'SELECT ov_m.managed_client_id FROM client_agent_managed_clients ov_m'
            . ' JOIN client ov_a ON ov_a.id = ov_m.agent_client_id'
            . ' WHERE ov_m.agent_client_id = :%2$s AND ov_a.is_client_agent = 1)))',
            $order,
            $parameter
        );
    }

    /** @return int[] the customers an agent company manages; none for any other company */
    private static function managedClientIds(Client $company): array
    {
        if (!$company->getIsClientAgent()) {
            return [];
        }

        $ids = [];
        foreach ($company->getManagedClients() as $managed) {
            if ($managed->getId() !== null) {
                $ids[] = $managed->getId();
            }
        }

        return $ids;
    }

    private function __construct()
    {
    }
}
