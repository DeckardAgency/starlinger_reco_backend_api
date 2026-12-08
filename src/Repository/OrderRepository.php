<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\User;
use App\Service\Erp\ErpAttention;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Order>
 *
 * @method Order|null find($id, $lockMode = null, $lockVersion = null)
 * @method Order|null findOneBy(array $criteria, array $orderBy = null)
 * @method Order[]    findAll()
 * @method Order[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /**
     * Find all draft orders for a user
     *
     * @param int|User $user
     * @return Order[]
     */
    public function findDraftsByUser(int|User $user): array
    {
        if ($user instanceof User) {
            $user = $user->getId();
        }

        return $this->findBy(
            ['user' => $user, 'isDraft' => true],
            ['lastSavedAt' => 'DESC']
        );
    }

    /**
     * Placed orders the catch-up run (app:erp:send-pending) sends: never sent or failed,
     * with fewer than $maxAttempts attempts, oldest first.
     *
     * @return list<Order>
     */
    public function findWaitingForErp(int $maxAttempts, int $limit): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.isDraft = false')
            ->andWhere('o.erpStatus IN (:statuses)')
            ->andWhere('o.erpAttempts < :maxAttempts')
            ->setParameter('statuses', [Order::ERP_PENDING, Order::ERP_FAILED])
            ->setParameter('maxAttempts', $maxAttempts)
            ->orderBy('o.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** Placed orders that need a person before they reach abas (see ErpAttention). */
    public function countNeedingErpAttention(): int
    {
        return (int) ErpAttention::restrict($this->createQueryBuilder('o'), 'o')
            ->select('COUNT(o.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
