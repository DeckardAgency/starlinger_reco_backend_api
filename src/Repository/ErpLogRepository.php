<?php

namespace App\Repository;

use App\Entity\ErpLog;
use App\Entity\Order;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ErpLog>
 */
class ErpLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ErpLog::class);
    }

    /** @return list<ErpLog> newest first */
    public function findForOrder(Order $order, int $limit = 50): array
    {
        return $this->findBy(['order' => $order], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    public function findLatest(Order $order, string $direction, string $kind): ?ErpLog
    {
        return $this->findOneBy(['order' => $order, 'direction' => $direction, 'kind' => $kind], ['id' => 'DESC']);
    }
}
