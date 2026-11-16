<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\OrderLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrderLog>
 *
 * @method OrderLog|null find($id, $lockMode = null, $lockVersion = null)
 * @method OrderLog|null findOneBy(array $criteria, array $orderBy = null)
 * @method OrderLog[]    findAll()
 * @method OrderLog[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class OrderLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderLog::class);
    }

    /**
     * Find all logs for a specific order
     *
     * @return OrderLog[]
     */
    public function findByOrder(Order $order): array
    {
        return $this->createQueryBuilder('ol')
            ->andWhere('ol.order = :order')
            ->setParameter('order', $order)
            ->orderBy('ol.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get the latest log entry for an order
     */
    public function findLatestForOrder(Order $order): ?OrderLog
    {
        return $this->createQueryBuilder('ol')
            ->andWhere('ol.order = :order')
            ->setParameter('order', $order)
            ->orderBy('ol.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
