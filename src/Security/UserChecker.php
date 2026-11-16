<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Rejects deactivated accounts on the firewalls that carry an existing session
 * (JWT api, refresh) — wired via `user_checker` in security.yaml.
 *
 * The lockout is deliberately NOT checked here: it is a brute-force brake on the
 * login form (see LoginUserChecker). Enforcing it on live sessions would let anyone
 * who knows an e-mail address end that user's session with five wrong passwords.
 *
 * The message is the same generic text a wrong password yields, so the response
 * never tells a caller why the account was refused.
 */
class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && !$user->getIsActive()) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
    }
}
