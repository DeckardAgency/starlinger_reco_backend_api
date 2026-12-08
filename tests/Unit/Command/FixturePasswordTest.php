<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\Support\FixturePassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seeding commands must not put the well-known development password into any
 * database but a developer's own (APP_ENV exactly dev or test). The guard reads
 * $_SERVER['APP_ENV'], which is restored after every test.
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

    public function testInDevAndTestTheDevelopmentDefaultIsUsed(): void
    {
        foreach (['dev', 'test'] as $env) {
            $_SERVER['APP_ENV'] = $env;

            self::assertTrue(FixturePassword::isDevelopment(), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forFixtures(null), $env);
            self::assertSame('Chosen-Pass-1', FixturePassword::forFixtures('Chosen-Pass-1'), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forImport(null), $env);
            self::assertSame(FixturePassword::DEV_DEFAULT, FixturePassword::forImport(''), $env);
        }
    }

    /** @return iterable<string, array{?string}> */
    public static function reachableEnvironments(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'staging' => ['staging'];
        yield 'a misspelt dev' => ['Dev'];
        yield 'unset' => [null];
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function refusedSeedPasswords(): iterable
    {
        foreach (self::reachableEnvironments() as $label => [$env]) {
            yield $label . ', no password' => [$env, null];
            yield $label . ', empty password' => [$env, ''];
            yield $label . ', the development default' => [$env, FixturePassword::DEV_DEFAULT];
        }
    }

    #[DataProvider('refusedSeedPasswords')]
    public function testOutsideDevAndTestSeedingNeedsAnExplicitPassword(?string $env, ?string $option): void
    {
        $this->setEnvironment($env);
        self::assertFalse(FixturePassword::isDevelopment());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not a development environment');

        FixturePassword::forFixtures($option);
    }

    #[DataProvider('reachableEnvironments')]
    public function testOutsideDevAndTestTheImportRefusesTheDevelopmentDefault(?string $env): void
    {
        $this->setEnvironment($env);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not a development environment');

        FixturePassword::forImport(FixturePassword::DEV_DEFAULT);
    }

    #[DataProvider('reachableEnvironments')]
    public function testOutsideDevAndTestAnExplicitPasswordIsAccepted(?string $env): void
    {
        $this->setEnvironment($env);

        self::assertSame('Explicit-Pass-7', FixturePassword::forFixtures('Explicit-Pass-7'));
        self::assertSame('Explicit-Pass-7', FixturePassword::forImport('Explicit-Pass-7'));
    }

    #[DataProvider('reachableEnvironments')]
    public function testOutsideDevAndTestTheImportFallsBackToARandomPassword(?string $env): void
    {
        $this->setEnvironment($env);

        $first = FixturePassword::forImport(null);
        $second = FixturePassword::forImport('');

        self::assertNotSame(FixturePassword::DEV_DEFAULT, $first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        self::assertNotSame($first, $second, 'a new random value on every call');
    }

    private function setEnvironment(?string $env): void
    {
        if ($env === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $env;
        }
    }
}
