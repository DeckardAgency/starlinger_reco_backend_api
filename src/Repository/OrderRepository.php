<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\User;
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
}
