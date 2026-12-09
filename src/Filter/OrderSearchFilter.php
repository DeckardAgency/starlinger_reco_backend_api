<?php

namespace App\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Service\RequestInput;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\PropertyInfo\Type;

/**
 * OR search filter for orders: matches the order number, the customer's own
 * reference, or the name of the company the order belongs to or of the agent
 * company that placed it. Tenant scoping is applied separately by
 * OrderClientExtension, so a search never widens what the caller may see.
 * Usage: ?search=query
 */
final class OrderSearchFilter extends AbstractFilter
{
    protected function filterProperty(
        string $property,
        $value,
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if ($property !== 'search') {
            return;
        }

        // ?search[]=x is not a search term.
        $value = trim((string) RequestInput::string($value));
        if ($value === '') {
            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];
        $paramName = $queryNameGenerator->generateParameterName('search');

        $queryBuilder
            // The company the order belongs to, and the agent company that placed it.
            ->leftJoin(sprintf('%s.client', $rootAlias), 'osf_client')
            ->leftJoin(sprintf('%s.placedByClient', $rootAlias), 'osf_placed_by')
            ->andWhere(sprintf(
                '%1$s.orderNumber LIKE :%2$s OR %1$s.customerReference LIKE :%2$s'
                . ' OR osf_client.name LIKE :%2$s OR osf_placed_by.name LIKE :%2$s',
                $rootAlias,
                $paramName
            ))
            ->setParameter($paramName, '%' . $value . '%');
    }

    public function getDescription(string $resourceClass): array
    {
        return [
            'search' => [
                'property' => null,
                'type' => Type::BUILTIN_TYPE_STRING,
                'required' => false,
                'description' => 'Search orders by order number, customer reference or company name',
                'openapi' => [
                    'example' => 'ORD-2026',
                ],
            ],
        ];
    }
}
