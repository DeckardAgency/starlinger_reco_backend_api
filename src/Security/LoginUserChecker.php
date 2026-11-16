<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Login firewall only: on top of the deactivation check, a locked account is
 * refused BEFORE the password is verified, so it stays locked until `lockedUntil`
 * passes even when the correct password is sent.
 */
final class LoginUserChecker extends UserChecker
{
    public function checkPreAuth(UserInterface $user): void
    {
        parent::checkPreAuth($user);

        if ($user instanceof User && $user->isLocked()) {
            throw new CustomUserMessageAccountStatusException('Invalid credentials.');
        }
    }
}
