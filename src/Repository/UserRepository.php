<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<User>
 *
 * @method User|null find($id, $lockMode = null, $lockVersion = null)
 * @method User|null findOneBy(array $criteria, array $orderBy = null)
 * @method User[]    findAll()
 * @method User[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Login identifier resolution: email first, then username as a fallback.
     *
     * Email-first means an account's email can never be shadowed by another
     * user's username. The JWT identity claim and getUserIdentifier() are always
     * the email, whichever identifier was typed at login.
     */
    public function loadUserByIdentifier(string $identifier): ?UserInterface
    {
        return $this->createQueryBuilder('u')
            ->where('u.email = :id')
            ->setParameter('id', $identifier)
            ->getQuery()
            ->getOneOrNullResult()
            ?? $this->createQueryBuilder('u')
                ->where('u.username = :id')
                ->setParameter('id', $identifier)
                ->getQuery()
                ->getOneOrNullResult();
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', \get_class($user)));
        }

        $user->setPassword($newHashedPassword);

        $this->save($user, true);
    }

    /**
     * Save a user to the database
     */
    public function save(User $user, bool $flush = true): void
    {
        $this->getEntityManager()->persist($user);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Whether an account other than $exceptId has $value as its e-mail or username
     * ($field). The column collation compares case-insensitively, like the login.
     */
    public function otherAccountHasLogin(string $field, string $value, ?int $exceptId): bool
    {
        if (!in_array($field, ['email', 'username'], true)) {
            throw new \InvalidArgumentException('Unknown login field ' . $field);
        }

        $query = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where(sprintf('u.%s = :value', $field))
            ->setParameter('value', $value);
        if ($exceptId !== null) {
            $query->andWhere('u.id <> :id')->setParameter('id', $exceptId);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0;
    }
}
