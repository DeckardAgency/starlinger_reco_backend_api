<?php

namespace App\Command\Support;

/**
 * Keeps the well-known development password out of every database that is not a
 * developer's own.
 *
 * The default is allowed only with APP_ENV exactly `dev` or `test`; any other value,
 * and a missing one, counts as a reachable server. There the seeding commands need
 * an explicit password other than the default, and the import gives users without a
 * legacy hash a random password nobody knows (they go through "forgot password").
 */
final class FixturePassword
{
    public const DEV_DEFAULT = 'recouser123!';

    private const DEVELOPMENT_ENVIRONMENTS = ['dev', 'test'];

    public static function isDevelopment(): bool
    {
        return in_array($_SERVER['APP_ENV'] ?? null, self::DEVELOPMENT_ENVIRONMENTS, true);
    }

    /** Password for seeded demo/test accounts. */
    public static function forFixtures(?string $option): string
    {
        if (self::isDevelopment()) {
            return ($option === null || $option === '') ? self::DEV_DEFAULT : $option;
        }

        if ($option === null || $option === '' || $option === self::DEV_DEFAULT) {
            throw new \RuntimeException(self::refusal('pass an explicit --password (not the development default) to seed accounts'));
        }

        return $option;
    }

    /** Placeholder password for imported users that have no legacy hash. */
    public static function forImport(?string $option): string
    {
        if ($option === null || $option === '') {
            return self::isDevelopment() ? self::DEV_DEFAULT : bin2hex(random_bytes(32));
        }

        if ($option === self::DEV_DEFAULT && !self::isDevelopment()) {
            throw new \RuntimeException(self::refusal('the development default is not accepted as --default-password'));
        }

        return $option;
    }

    private static function refusal(string $what): string
    {
        return sprintf('APP_ENV=%s is not a development environment: %s.', $_SERVER['APP_ENV'] ?? '(unset)', $what);
    }
}
