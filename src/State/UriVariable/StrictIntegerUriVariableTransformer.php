<?php

declare(strict_types=1);

namespace App\State\UriVariable;

use ApiPlatform\Metadata\Exception\InvalidUriVariableException;
use ApiPlatform\Metadata\UriVariableTransformerInterface;
use Symfony\Component\PropertyInfo\Type;

/**
 * Integer ids in a URL must be plain digits. API Platform's own transformer casts
 * with (int), so "/clients/1.5", "/clients/1abc" or "/clients/1' OR '1'='1" would
 * all answer with client 1. Here anything but digits is an invalid identifier,
 * which API Platform answers with 404.
 *
 * Autoconfigured with the default priority, so it runs before the built-in
 * integer transformer (priority -100).
 */
final class StrictIntegerUriVariableTransformer implements UriVariableTransformerInterface
{
    /** Longest run of digits that is safely below PHP_INT_MAX. */
    private const MAX_DIGITS = 18;

    public function transform(mixed $value, array $types, array $context = []): int
    {
        if (!ctype_digit($value) || strlen($value) > self::MAX_DIGITS) {
            throw new InvalidUriVariableException('The identifier is not a whole number.');
        }

        return (int) $value;
    }

    public function supportsTransformation(mixed $value, array $types, array $context = []): bool
    {
        return Type::BUILTIN_TYPE_INT === $types[0] && \is_string($value);
    }
}
