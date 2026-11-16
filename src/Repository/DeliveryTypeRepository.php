<?php

namespace App\Repository;

use App\Entity\DeliveryType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeliveryType>
 *
 * @method DeliveryType|null find($id, $lockMode = null, $lockVersion = null)
 * @method DeliveryType|null findOneBy(array $criteria, array $orderBy = null)
 * @method DeliveryType[]    findAll()
 * @method DeliveryType[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class DeliveryTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeliveryType::class);
    }

    /**
     * Find the default delivery type
     */
    public function findDefault(): ?DeliveryType
    {
        return $this->findOneBy(['useAsDefault' => true, 'isActive' => true]);
    }

    /**
     * Find active delivery types ordered by sort order
     *
     * @return DeliveryType[]
     */
    public function findActive(): array
    {
        return $this->findBy(['isActive' => true], ['sortOrder' => 'ASC']);
    }
}
