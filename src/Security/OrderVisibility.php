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
 *  - a caller without a company sees the own orders that belong to no company.
 *
 * The company an order belongs to is stored on the order, so moving a user to another
 * company takes none of their orders along.
 */
final class OrderVisibility
{
    /** Restricts the query to the orders $user may see; $order is the order's alias. */
    public static function restrict(QueryBuilder $queryBuilder, string $order, User $user, string $prefix): void
    {
        $company = $user->getClient();
        if ($company === null) {
            $queryBuilder
                ->andWhere(sprintf('IDENTITY(%1$s.user) = :%2$s_user AND %1$s.client IS NULL', $order, $prefix))
                ->setParameter($prefix . '_user', $user->getId());

            return;
        }

        $condition = sprintf('IDENTITY(%s.client) = :%s_client', $order, $prefix);
        $managed = self::managedClientIds($company);
        if ($managed !== []) {
            $condition = sprintf(
                '(%1$s OR (IDENTITY(%2$s.placedByClient) = :%3$s_client AND IDENTITY(%2$s.client) IN (:%3$s_managed)))',
                $condition,
                $order,
                $prefix
            );
            $queryBuilder->setParameter($prefix . '_managed', $managed);
        }

        $queryBuilder
            ->andWhere($condition)
            ->setParameter($prefix . '_client', $company->getId());
    }

    public static function allows(User $user, Order $order): bool
    {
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
