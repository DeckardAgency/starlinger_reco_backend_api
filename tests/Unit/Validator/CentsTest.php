<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\Cents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class CentsTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> */
    public static function prices(): iterable
    {
        yield 'whole euros' => [148.0, true];
        yield 'cents' => [19.99, true];
        yield 'a few cents' => [0.07, true];
        yield 'large' => [99999999.99, true];
        yield 'sum with float noise' => [0.1 + 0.2, true];
        yield 'decimal column with trailing zeros' => ['7.5000', true];
        yield 'zero' => [0.0, true];
        yield 'no price' => [null, true];
        yield 'third decimal' => [19.999, false];
        yield 'a tenth of a cent' => [0.001, false];
        yield 'decimal column with a third decimal' => ['7.1250', false];
    }

    #[DataProvider('prices')]
    public function testAPriceHasAtMostTwoDecimals(mixed $price, bool $valid): void
    {
        $violations = Validation::createValidator()->validate($price, [new Cents()]);

        self::assertSame($valid ? [] : [Cents::MESSAGE], array_map(
            static fn ($violation): string => (string) $violation->getMessage(),
            iterator_to_array($violations)
        ));
    }
}
