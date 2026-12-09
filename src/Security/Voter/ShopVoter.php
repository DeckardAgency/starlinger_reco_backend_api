<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Security\Roles;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * "May this caller place orders?" Every endpoint that creates, drafts, submits or
 * checks out an order asks this one attribute, so the set of ordering roles
 * (Roles::SHOP) is decided in a single place. ROLE_FINANCE is notification-only
 * and is not part of it.
 */
final class ShopVoter extends Voter
{
    public const CAN_SHOP = 'CAN_SHOP';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::CAN_SHOP;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return Roles::canShop($token->getRoleNames());
    }
}
