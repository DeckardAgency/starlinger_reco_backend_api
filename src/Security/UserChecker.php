<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Rejects deactivated accounts, accounts without a role that may log in (finance-only
 * and role-less accounts, Roles::mayLogIn()), and the users of a company that is
 * inactive or archived (Client::allowsAccess(); administrators excepted), on the
 * firewalls that carry an existing session (JWT api, refresh) and, through
 * LoginUserChecker, at login. Wired via `user_checker` in security.yaml.
 *
 * The lockout is deliberately not checked here: it is a brute-force brake on the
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
        if (!$user instanceof User) {
            return;
        }

        if (!$user->getIsActive()) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }

        if (!Roles::mayLogIn($user->getRoles())) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }

        $company = $user->getClient();
        if ($company !== null && !$company->allowsAccess() && !in_array(Roles::ADMIN, $user->getRoles(), true)) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
