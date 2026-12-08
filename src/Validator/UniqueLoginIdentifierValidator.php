<?php

namespace App\Validator;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class UniqueLoginIdentifierValidator extends ConstraintValidator
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueLoginIdentifier) {
            throw new UnexpectedTypeException($constraint, UniqueLoginIdentifier::class);
        }
        if (!$value instanceof User) {
            return;
        }

        $username = trim((string) $value->getUsername());
        if ($username !== '' && $this->users->otherAccountHasLogin('email', $username, $value->getId())) {
            $this->context->buildViolation($constraint->message)->atPath('username')->addViolation();
        }

        $email = trim((string) $value->getEmail());
        if ($email !== '' && $this->users->otherAccountHasLogin('username', $email, $value->getId())) {
            $this->context->buildViolation($constraint->message)->atPath('email')->addViolation();
        }
    }
}
