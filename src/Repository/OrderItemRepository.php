<?php

namespace App\Repository;

use App\Entity\OrderItem;
use App\Entity\Order;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrderItem>
 *
 * @method OrderItem|null find($id, $lockMode = null, $lockVersion = null)
 * @method OrderItem|null findOneBy(array $criteria, array $orderBy = null)
 * @method OrderItem[]    findAll()
 * @method OrderItem[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class OrderItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderItem::class);
    }

    /**
     * Find all items for a specific order
     *
     * @param int|Order $order
     * @return OrderItem[]
     */
    public function findByOrder(int|Order $order): array
    {
        if ($order instanceof Order) {
            $order = $order->getId();
        }

        return $this->findBy(['orderRef' => $order]);
    }
}
