<?php

namespace App\Validator;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

class ActiveUserLimitValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ActiveUserLimit) {
            throw new UnexpectedTypeException($constraint, ActiveUserLimit::class);
        }

        if (!$value instanceof User) {
            throw new UnexpectedValueException($value, User::class);
        }

        // If the user is not being set to active, no validation needed
        if (!$value->getIsActive()) {
            return;
        }

        // If the user doesn't belong to a client, no validation needed
        $client = $value->getClient();
        if (!$client) {
            return;
        }

        // If the client has no limit (null), allow unlimited active users
        $maxActiveUsers = $client->getMaxActiveUsers();
        if ($maxActiveUsers === null) {
            return;
        }

        $uow = $this->entityManager->getUnitOfWork();
        $originalData = $uow->getOriginalEntityData($value);

        // An update of a user who already holds an active seat of this client
        // takes no new seat.
        if (($originalData['isActive'] ?? false) === true && ($originalData['client'] ?? null) === $client) {
            return;
        }

        $query = $this->entityManager
            ->getRepository(User::class)
            ->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.client = :client')
            ->andWhere('u.isActive = :active')
            ->setParameter('client', $client)
            ->setParameter('active', true);

        // An unsaved user has no id; comparing with NULL would match no row at all.
        if ($value->getId() !== null) {
            $query->andWhere('u.id != :userId')->setParameter('userId', $value->getId());
        }

        $currentActiveCount = (int) $query->getQuery()->getSingleScalarResult();

        if ($currentActiveCount >= $maxActiveUsers) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ company }}', $client->getName())
                ->setParameter('{{ limit }}', (string) $maxActiveUsers)
                ->addViolation();
        }
    }
}
