<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Rejects locked and deactivated accounts on every firewall that authenticates
 * users (login, JWT api, refresh) — wired via `user_checker` in security.yaml.
 *
 * Runs in checkPreAuth, i.e. BEFORE the password is verified: a locked account
 * stays locked until `lockedUntil` passes, even when the correct password is sent.
 *
 * The message is deliberately the same generic text a wrong password yields, so
 * the response never tells a caller whether an account is locked or deactivated.
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if ($user->isLocked() || !$user->getIsActive()) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
    }
}
