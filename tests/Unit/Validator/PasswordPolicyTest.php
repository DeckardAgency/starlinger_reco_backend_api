<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Command\Support\FixturePassword;
use App\Validator\PasswordPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class PasswordPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, string[]}> */
    public static function passwords(): iterable
    {
        yield 'compliant' => ['Recouser123!', []];
        yield 'fixture password (no uppercase)' => [FixturePassword::DEV_DEFAULT, ['Password must contain at least one uppercase letter.']];
        yield 'too short' => ['Ab1', ['Password must be at least 8 characters']];
        yield 'no lowercase' => ['RECOUSER123', ['Password must contain at least one lowercase letter.']];
        yield 'no digit' => ['Recouser!', ['Password must contain at least one number.']];
        yield 'too long' => [str_repeat('Aa1', 34), ['Password cannot be longer than 100 characters']];
    }

    /** @param string[] $expected */
    #[DataProvider('passwords')]
    public function testPolicy(string $password, array $expected): void
    {
        $violations = Validation::createValidator()->validate($password, [new PasswordPolicy()]);

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        self::assertSame($expected, $messages);
    }
}
