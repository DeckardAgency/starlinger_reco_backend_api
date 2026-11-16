<?php

namespace App\Dto;

use App\Validator\PasswordPolicy;
use Symfony\Component\Validator\Constraints as Assert;

class CompleteInvitationInput
{
    #[Assert\NotBlank(message: 'Password is required')]
    #[PasswordPolicy]
    public ?string $password = null;

    #[Assert\NotBlank(message: 'Password confirmation is required')]
    #[Assert\EqualTo(
        propertyPath: 'password',
        message: 'Passwords do not match'
    )]
    public ?string $passwordConfirm = null;
}
