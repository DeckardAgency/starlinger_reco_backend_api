<?php

namespace App\Repository;

use App\Entity\DeliveryPrice;
use App\Entity\DeliveryType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeliveryPrice>
 *
 * @method DeliveryPrice|null find($id, $lockMode = null, $lockVersion = null)
 * @method DeliveryPrice|null findOneBy(array $criteria, array $orderBy = null)
 * @method DeliveryPrice[]    findAll()
 * @method DeliveryPrice[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class DeliveryPriceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeliveryPrice::class);
    }

    /**
     * Find price for a specific weight and DHL zone
     */
    public function findPriceForWeightAndZone(DeliveryType $deliveryType, float|string $weight, int $dhlZone): ?DeliveryPrice
    {
        return $this->createQueryBuilder('dp')
            ->where('dp.deliveryType = :deliveryType')
            ->andWhere('dp.dhlZone = :dhlZone')
            // above sizeFrom, up to and including sizeTo (as the old webshop reads its tiers)
            ->andWhere('dp.sizeFrom < :weight')
            ->andWhere('dp.sizeTo >= :weight OR dp.sizeTo IS NULL')
            ->setParameter('deliveryType', $deliveryType)
            ->setParameter('dhlZone', $dhlZone)
            ->setParameter('weight', $weight)
            ->orderBy('dp.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
