<?php

namespace App\Repository;

use App\Entity\UserInvitation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserInvitation>
 */
class UserInvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserInvitation::class);
    }

    /**
     * Find a pending invitation by email address
     */
    public function findPendingByEmail(string $email): ?UserInvitation
    {
        return $this->createQueryBuilder('ui')
            ->where('ui.email = :email')
            ->andWhere('ui.status = :status')
            ->setParameter('email', $email)
            ->setParameter('status', UserInvitation::STATUS_PENDING)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Delete old completed/expired invitations (for cleanup)
     */
    public function deleteOldInvitations(int $daysOld = 30): int
    {
        $threshold = new \DateTime(sprintf('-%d days', $daysOld));

        return $this->createQueryBuilder('ui')
            ->delete()
            ->where('ui.status IN (:statuses)')
            ->andWhere('ui.updatedAt < :threshold')
            ->setParameter('statuses', [
                UserInvitation::STATUS_COMPLETED,
                UserInvitation::STATUS_EXPIRED,
                UserInvitation::STATUS_REVOKED
            ])
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute();
    }
}
