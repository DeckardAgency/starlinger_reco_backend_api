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
    /**
     * Quantity of each product a company ordered since $since, as the old shop
     * counts it for its order limit (StarlingerCrmProcessManager::validateQuoteItemQty):
     * every placed order of the company except cancelled and reversed ones. The
     * company of a line is its own on-behalf-of client, else the order's, else the
     * ordering user's company.
     *
     * @param int[]|null $productIds null: every product
     * @return array<int, int> product id => quantity
     */
    public function orderedQuantitiesSince(int $clientId, ?array $productIds, \DateTimeInterface $since, ?int $excludeOrderId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('oi')
            ->select('IDENTITY(oi.product) AS productId', 'SUM(oi.quantity) AS quantity')
            ->join('oi.orderRef', 'o')
            ->where('o.isDraft = false')
            ->andWhere('o.status NOT IN (:excluded)')
            ->andWhere('o.createdAt > :since')
            // The line's customer, else the company stored on the order (a later move
            // of the user does not move its orders into another company's window).
            ->andWhere('COALESCE(IDENTITY(oi.onBehalfOfClient), IDENTITY(o.client)) = :client')
            ->setParameter('excluded', [Order::STATUS_DRAFT, Order::STATUS_CANCELED, Order::STATUS_REVERSAL])
            ->setParameter('since', $since)
            ->setParameter('client', $clientId)
            ->groupBy('oi.product');
        if ($productIds !== null) {
            $qb->andWhere('IDENTITY(oi.product) IN (:products)')
                ->setParameter('products', array_values(array_unique($productIds)));
        }
        if ($excludeOrderId !== null) {
            $qb->andWhere('o.id <> :exclude')->setParameter('exclude', $excludeOrderId);
        }

        $quantities = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $quantities[(int) $row['productId']] = (int) $row['quantity'];
        }

        return $quantities;
    }
}
