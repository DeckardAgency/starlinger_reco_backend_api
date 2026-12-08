<?php

namespace App\EventListener;

use App\Entity\User;
use App\Security\SessionRevoker;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Refresh tokens are bound to the e-mail they were issued to. When an account is
 * deleted, deactivated or gets another e-mail, its refresh tokens are deleted: else
 * reactivating the account, or a new account on the same address, would bring them
 * back to life for whoever still holds one.
 */
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final class RevokeSessionsOnAccountChangeListener
{
    public function __construct(private readonly SessionRevoker $sessions)
    {
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User) {
            return;
        }

        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
        $deactivated = isset($changes['isActive']) && $changes['isActive'][0] && !$changes['isActive'][1];
        $oldEmail = isset($changes['email']) && $changes['email'][0] !== $changes['email'][1] ? $changes['email'][0] : null;

        if ($deactivated || $oldEmail !== null) {
            $this->sessions->revokeRefreshTokens($user->getEmail(), $oldEmail);
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $user = $args->getObject();
        if ($user instanceof User) {
            $this->sessions->revokeRefreshTokens($user->getEmail());
        }
    }
}
