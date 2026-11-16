<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\Support\FixturePassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seeding commands must not put the well-known development password into a
 * production database. The guard reads $_SERVER['APP_ENV'], which is restored
 * after every test.
 */
final class FixturePasswordTest extends TestCase
{
    private bool $hadAppEnv = false;
    private mixed $appEnv = null;

    protected function setUp(): void
    {
        $this->hadAppEnv = array_key_exists('APP_ENV', $_SERVER);
        $this->appEnv = $_SERVER['APP_ENV'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadAppEnv) {
            $_SERVER['APP_ENV'] = $this->appEnv;
        } else {
            unset($_SERVER['APP_ENV']);
        }
    }

    public function testOutsideProductionTheDevelopmentDefaultIsUsed(): void
    {
        foreach (['dev', 'test', 'staging'] as $env) {
            $_SERVER['APP_ENV'] = $env;

            self::assertFalse(FixturePassword::isProduction(), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forFixtures(null), $env);
            self::assertSame('Chosen-Pass-1', FixturePassword::forFixtures('Chosen-Pass-1'), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forImport(null), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forImport(''), $env);
        }
    }

    public function testAMissingEnvironmentCountsAsDevelopment(): void
    {
        unset($_SERVER['APP_ENV']);

        self::assertFalse(FixturePassword::isProduction());
        self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forFixtures(null));
    }

    /** @return iterable<string, array{?string}> */
    public static function refusedInProduction(): iterable
    {
        yield 'no password' => [null];
        yield 'empty password' => [''];
        yield 'the development default' => [FixturePassword::DEV_DEFAULT];
    }

    #[DataProvider('refusedInProduction')]
    public function testProductionRefusesToSeedWithoutAnExplicitPassword(?string $option): void
    {
        $_SERVER['APP_ENV'] = 'prod';
        self::assertTrue(FixturePassword::isProduction());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV=prod');

        FixturePassword::forFixtures($option);
    }

    public function testProductionAcceptsAnExplicitPassword(): void
    {
        $_SERVER['APP_ENV'] = 'prod';

        self::assertSame('Explicit-Pass-7', FixturePassword::forFixtures('Explicit-Pass-7'));
        self::assertSame('Explicit-Pass-7', FixturePassword::forImport('Explicit-Pass-7'));
    }

    public function testProductionImportFallsBackToARandomPassword(): void
    {
        $_SERVER['APP_ENV'] = 'prod';

        $first = FixturePassword::forImport(null);
        $second = FixturePassword::forImport('');

        self::assertNotSame(FixturePassword::DEV_DEFAULT, $first);
        self::assertSame(64, strlen($first));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        self::assertNotSame($first, $second, 'a new random value on every call');
    }
}
