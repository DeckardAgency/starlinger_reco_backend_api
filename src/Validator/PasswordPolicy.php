<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * The one password policy of the application: 8 to 100 characters with at least one
 * uppercase letter, one lowercase letter and one digit.
 *
 * Used by every path that sets a password from user input: the API
 * (User::$plainPassword), the reset-password endpoint and invitation acceptance.
 * Null/empty values pass (combine with NotBlank where a password is mandatory).
 * CLI fixture commands hash directly and are deliberately not subject to it.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class PasswordPolicy extends Compound
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 100;

    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Length([
                'min' => self::MIN_LENGTH,
                'minMessage' => 'Password must be at least {{ limit }} characters',
                'max' => self::MAX_LENGTH,
                'maxMessage' => 'Password cannot be longer than {{ limit }} characters',
            ]),
            new Assert\Regex([
                'pattern' => '/[A-Z]/',
                'message' => 'Password must contain at least one uppercase letter.',
            ]),
            new Assert\Regex([
                'pattern' => '/[a-z]/',
                'message' => 'Password must contain at least one lowercase letter.',
            ]),
            new Assert\Regex([
                'pattern' => '/[0-9]/',
                'message' => 'Password must contain at least one number.',
            ]),
        ];
    }
}
