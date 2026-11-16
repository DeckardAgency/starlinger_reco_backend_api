<?php

namespace App\Command\Support;

/**
 * Keeps the well-known development password out of production databases.
 *
 * The seeding commands are also used on reachable servers, so in the `prod`
 * environment they must be given a password explicitly; the import command
 * falls back to a random one nobody knows (users then go through "forgot password").
 */
final class FixturePassword
{
    public const DEV_DEFAULT = 'recouser123!';

    public static function isProduction(): bool
    {
        return ($_SERVER['APP_ENV'] ?? 'dev') === 'prod';
    }

    /** Password for seeded demo/test accounts. */
    public static function forFixtures(?string $option): string
    {
        if (!self::isProduction()) {
            return $option ?? self::DEV_DEFAULT;
        }

        if ($option === null || $option === '' || $option === self::DEV_DEFAULT) {
            throw new \RuntimeException(
                'APP_ENV=prod: pass an explicit --password (not the development default) to seed accounts on this server.'
            );
        }

        return $option;
    }

    /** Placeholder password for imported users that have no legacy hash. */
    public static function forImport(?string $option): string
    {
        if ($option !== null && $option !== '') {
            return $option;
        }

        return self::isProduction() ? bin2hex(random_bytes(32)) : self::DEV_DEFAULT;
    }
}
