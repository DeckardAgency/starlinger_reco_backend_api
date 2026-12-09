<?php

namespace App\Security\Voter;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Security\OrderVisibility;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * Tenant-ownership check for the Order family: the `security` of the order PATCH
 * and DELETE operations (`is_granted('OWN_ORDER', object)`) and the PDF and document
 * controllers. Admins pass; everybody else only for an order OrderVisibility lets
 * them see (the order's own company, or the agent company that placed it while it
 * still manages the customer). Lines named in the `items` of an order write are
 * checked by OrderPriceProcessor (a line never leaves the order it belongs to).
 */
class OrderAccessVoter extends Voter
{
    public const OWN = 'OWN_ORDER';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::OWN
            && ($subject instanceof Order || $subject instanceof OrderItem);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if (in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return true;
        }

        $order = match (true) {
            $subject instanceof Order => $subject,
            $subject instanceof OrderItem => $subject->getOrderRef(),
            default => null,
        };

        // Without an order its ownership cannot be established: deny for non-admins.
        return $order !== null && OrderVisibility::allows($user, $order);
    }
}
