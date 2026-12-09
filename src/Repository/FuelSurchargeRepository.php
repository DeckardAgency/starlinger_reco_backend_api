<?php

namespace App\Repository;

use App\Entity\FuelSurcharge;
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
     * The surcharge the old webshop charges (StarlingerHelperManager::getCurrentFuelSurcharge):
     * the row with the newest date, whatever its delivery type, a future date included.
     * Starlinger enters the next month's value about a week ahead, and the old shop
     * charges it from that day on (product decision, 7 Dec 2026: same as the old shop).
     */
    public function findCurrent(): ?FuelSurcharge
    {
        return $this->createQueryBuilder('fs')
            ->orderBy('fs.date', 'DESC')
            ->addOrderBy('fs.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
