<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Role vocabulary. ROLE_USER only means "authenticated". Only the SHOP roles may log
 * in (mayLogIn()): ROLE_FINANCE is an e-mail recipient for its company's orders and
 * never logs in, and an account with none of the FUNCTIONAL roles can do nothing at
 * all, so such accounts must never be created.
 */
final class Roles
{
    public const USER = 'ROLE_USER';
    public const CLIENT = 'ROLE_CLIENT';
    public const CLIENT_ADMIN = 'ROLE_CLIENT_ADMIN';
    public const CLIENT_AGENT = 'ROLE_USER_CLIENT_AGENT';
    public const FINANCE = 'ROLE_FINANCE';
    public const ADMIN = 'ROLE_ADMIN';

    /** Roles that grant an actual capability (ordering, administration, notifications). */
    public const FUNCTIONAL = [
        self::CLIENT,
        self::CLIENT_ADMIN,
        self::CLIENT_AGENT,
        self::FINANCE,
        self::ADMIN,
    ];

    /** Every role an account or an invitation may carry. */
    public const ASSIGNABLE = [
        self::USER,
        ...self::FUNCTIONAL,
    ];

    /**
     * Roles a client admin may grant to a colleague, through an invitation or through
     * /users alike. The agent role, ROLE_FINANCE and ROLE_ADMIN are granted by
     * Starlinger administrators only.
     */
    public const CLIENT_ADMIN_GRANTABLE = [
        self::USER,
        self::CLIENT,
        self::CLIENT_ADMIN,
    ];

    /** Roles that may place orders (the webshop shows the cart to exactly these). */
    public const SHOP = [
        self::CLIENT,
        self::CLIENT_ADMIN,
        self::CLIENT_AGENT,
        self::ADMIN,
    ];

    /** @param string[] $roles */
    public static function canShop(array $roles): bool
    {
        return array_intersect($roles, self::SHOP) !== [];
    }

    /**
     * Whether an account may log in or keep a session: the roles that work in the
     * webshop or the admin app. Finance-only and role-less accounts are refused by
     * UserChecker like a wrong password; finance still receives the order e-mails.
     *
     * @param string[] $roles
     */
    public static function mayLogIn(array $roles): bool
    {
        return self::canShop($roles);
    }

    /** @param string[] $roles */
    public static function hasFunctional(array $roles): bool
    {
        return array_intersect($roles, self::FUNCTIONAL) !== [];
    }

    /**
     * Ensures a role set is usable: adds ROLE_CLIENT when no functional role is present.
     *
     * @param string[] $roles
     * @return string[]
     */
    public static function withFunctionalDefault(array $roles): array
    {
        return self::hasFunctional($roles) ? $roles : array_values(array_unique([...$roles, self::CLIENT]));
    }

    private function __construct()
    {
    }
}
