<?php

namespace App\Repository;

use App\Entity\Documentation;
use App\Entity\DocumentationRevision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentationRevision>
 */
class DocumentationRevisionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentationRevision::class);
    }

    /**
     * Get the latest revision number for a documentation
     */
    public function getLatestRevisionNumber(Documentation $documentation): int
    {
        $result = $this->createQueryBuilder('r')
            ->select('MAX(r.revisionNumber)')
            ->andWhere('r.documentation = :documentation')
            ->setParameter('documentation', $documentation)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 0);
    }
}
