<?php

namespace App\Repository;

use App\Entity\FuelSurcharge;
use App\Entity\DeliveryType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FuelSurcharge>
 *
 * @method FuelSurcharge|null find($id, $lockMode = null, $lockVersion = null)
 * @method FuelSurcharge|null findOneBy(array $criteria, array $orderBy = null)
 * @method FuelSurcharge[]    findAll()
 * @method FuelSurcharge[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class FuelSurchargeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FuelSurcharge::class);
    }

    /**
     * Find the latest fuel surcharge for a delivery type
     */
    public function findLatestForDeliveryType(DeliveryType $deliveryType): ?FuelSurcharge
    {
        return $this->createQueryBuilder('fs')
            ->where('fs.deliveryType = :deliveryType')
            ->andWhere('fs.date <= :today')
            ->setParameter('deliveryType', $deliveryType)
            ->setParameter('today', new \DateTime())
            ->orderBy('fs.date', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
