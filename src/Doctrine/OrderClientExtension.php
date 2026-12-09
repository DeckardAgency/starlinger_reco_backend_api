<?php

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Security\OrderVisibility;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Scopes the Order family of resources (Order, OrderItem, OrderLog, TrackingEvent)
 * to the orders the caller may see (OrderVisibility): the orders of the caller's
 * company, plus, for an agent company, the orders it placed for customers it still
 * manages; a draft only to the user who created it. Item operations are scoped too,
 * so GET/PUT/PATCH/DELETE on any other row yields a 404. Admins bypass.
 *
 * This guards reads and item lookups, IRI resolution in a request body included:
 * a line of another company's order does not resolve. Inside the own company,
 * OrderPriceProcessor refuses a line that belongs to another order, and the
 * order PATCH and DELETE operations check OrderAccessVoter.
 */
final class OrderClientExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private Security $security
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        // Admins see everything.
        if (in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];

        // The alias of the owning order: the root itself, or a join from the child row.
        $orderAlias = match ($resourceClass) {
            Order::class => $rootAlias,
            OrderItem::class => $this->joinOrder($queryBuilder, $rootAlias . '.orderRef'),
            OrderLog::class => $this->joinOrder($queryBuilder, $rootAlias . '.order'),
            TrackingEvent::class => $this->joinOrder($queryBuilder, $rootAlias . '.orderRef'),
            default => null,
        };
        if ($orderAlias === null) {
            return;
        }

        OrderVisibility::restrict($queryBuilder, $orderAlias, $user, 'oce');
    }

    private function joinOrder(QueryBuilder $queryBuilder, string $association): string
    {
        $queryBuilder->join($association, 'oce_o');

        return 'oce_o';
    }
}
