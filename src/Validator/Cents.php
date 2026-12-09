<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * A price in euros has at most 2 decimals, like every price the old shop charged and
 * abas receives: a third decimal would be rounded away somewhere between the catalogue,
 * the order and the invoice. Trailing zeros pass ("7.5000"), null passes.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class Cents extends Compound
{
    public const MESSAGE = 'A price has at most 2 decimals.';

    protected function getConstraints(array $options): array
    {
        return [new Assert\DivisibleBy(value: 0.01, message: self::MESSAGE)];
    }
}
