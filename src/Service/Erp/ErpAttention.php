<?php

namespace App\Service\Erp;

use App\Entity\Order;
use Doctrine\ORM\QueryBuilder;

/**
 * Which placed orders need a person before they reach abas: the send failed or
 * abas rejected the order, or the order has waited (pending) or hung (sending)
 * for longer than STUCK_AFTER_MINUTES although the worker normally hands it over
 * within a minute. One definition for the admin order list filter and /health.
 */
final class ErpAttention
{
    public const STUCK_AFTER_MINUTES = 30;

    public const FAILED_STATES = [Order::ERP_FAILED, Order::ERP_REJECTED];
    public const WAITING_STATES = [Order::ERP_PENDING, Order::ERP_SENDING];

    public static function restrict(QueryBuilder $queryBuilder, string $alias): QueryBuilder
    {
        return $queryBuilder
            ->andWhere(sprintf(
                '%1$s.isDraft = false AND (%1$s.erpStatus IN (:erp_failed_states)'
                . ' OR (%1$s.erpStatus IN (:erp_waiting_states) AND %1$s.createdAt < :erp_stuck_before))',
                $alias
            ))
            ->setParameter('erp_failed_states', self::FAILED_STATES)
            ->setParameter('erp_waiting_states', self::WAITING_STATES)
            ->setParameter('erp_stuck_before', new \DateTimeImmutable(sprintf('-%d minutes', self::STUCK_AFTER_MINUTES)));
    }

    private function __construct()
    {
    }
}
