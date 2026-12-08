<?php

namespace App\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Service\Erp\ErpAttention;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PropertyInfo\Type;

/**
 * ?erpAttention=1 on the order list: only the orders that need a person before they
 * reach abas (ErpAttention). Admins only; for anybody else the parameter does nothing,
 * as abas states are not shown to customers.
 */
final class ErpAttentionFilter implements FilterInterface
{
    public const PARAMETER = 'erpAttention';

    public function __construct(private readonly Security $security)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $value = $context['filters'][self::PARAMETER] ?? null;
        if (!in_array($value, ['1', 'true'], true) || !$this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        ErpAttention::restrict($queryBuilder, $queryBuilder->getRootAliases()[0]);
    }

    public function getDescription(string $resourceClass): array
    {
        return [
            self::PARAMETER => [
                'property' => null,
                'type' => Type::BUILTIN_TYPE_BOOL,
                'required' => false,
                'description' => 'Admins: only orders that need a person before they reach abas (failed, rejected, or waiting longer than 30 minutes)',
            ],
        ];
    }
}
