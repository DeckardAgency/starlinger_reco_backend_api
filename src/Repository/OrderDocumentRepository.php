<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\OrderDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrderDocument>
 */
class OrderDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderDocument::class);
    }

    public function findLatestOfType(Order $order, string $type): ?OrderDocument
    {
        return $this->findOneBy(['order' => $order, 'type' => $type], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    public function findOneByHash(Order $order, string $type, string $sha1): ?OrderDocument
    {
        return $this->findOneBy(['order' => $order, 'type' => $type, 'sha1' => $sha1]);
    }
}
