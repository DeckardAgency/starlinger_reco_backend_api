<?php

namespace App\Security;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Ends the refresh sessions of a login. A refresh token row stores the identifier it
 * was issued to (the user's e-mail), so revoking means deleting the rows of that
 * identifier. Plain SQL, so it is safe inside Doctrine listeners and after a flush.
 */
class SessionRevoker
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return int the number of refresh tokens deleted */
    public function revokeRefreshTokens(?string ...$identifiers): int
    {
        $identifiers = array_values(array_unique(array_filter($identifiers, static fn (?string $id): bool => $id !== null && $id !== '')));
        if ($identifiers === []) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            'DELETE FROM refresh_tokens WHERE username IN (:identifiers)',
            ['identifiers' => $identifiers],
            ['identifiers' => ArrayParameterType::STRING]
        );
    }
}
