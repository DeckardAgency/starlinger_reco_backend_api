<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A login looks the identifier up as an e-mail first, then as a username. So no
 * account's username may be another account's e-mail, and no e-mail another
 * account's username: else the one account could log in, or refresh, as the other.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class UniqueLoginIdentifier extends Constraint
{
    public string $message = 'This is already the login of another account.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
