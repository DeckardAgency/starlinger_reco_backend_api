<?php

namespace App\EventListener;

use App\Entity\Client;
use App\Entity\User;
use App\Service\AuditLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Audits user lifecycle changes wherever they originate (API, invitation acceptance,
 * admin tools, console): created, deleted, and the changes that decide who can log
 * in and what they reach, each with old and new value: roles, isActive, the company
 * (client) and the two login identifiers, e-mail and username.
 *
 * A Doctrine listener rather than code in each processor, so no write path can
 * forget it. Password changes are audited where they happen (they need to know
 * whether it was the user or an admin), not here.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
final class UserAuditListener
{
    /** @var \SplObjectStorage<User, array{id: int|null, email: string|null}> */
    private \SplObjectStorage $removed;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->removed = new \SplObjectStorage();
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User) {
            return;
        }

        $this->audit->log('user.created', [
            'target_email' => $user->getEmail(),
            'roles' => $this->roles($user->getRoles()),
            'client_id' => $user->getClient()?->getId(),
        ], $user->getId());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User) {
            return;
        }

        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);

        if (isset($changes['roles'])) {
            [$old, $new] = [$this->roles((array) $changes['roles'][0]), $this->roles((array) $changes['roles'][1])];
            if ($old !== $new) {
                $this->audit->log('user.roles_changed', [
                    'target_email' => $user->getEmail(),
                    'old_roles' => $old,
                    'new_roles' => $new,
                ], $user->getId());
            }
        }

        if (isset($changes['isActive']) && (bool) $changes['isActive'][0] !== (bool) $changes['isActive'][1]) {
            $this->audit->log('user.active_changed', [
                'target_email' => $user->getEmail(),
                'old_is_active' => (bool) $changes['isActive'][0],
                'new_is_active' => (bool) $changes['isActive'][1],
            ], $user->getId());
        }

        if (isset($changes['client'])) {
            $old = $changes['client'][0] instanceof Client ? $changes['client'][0]->getId() : null;
            $new = $changes['client'][1] instanceof Client ? $changes['client'][1]->getId() : null;
            if ($old !== $new) {
                $this->audit->log('user.client_changed', [
                    'target_email' => $user->getEmail(),
                    'old_client_id' => $old,
                    'new_client_id' => $new,
                ], $user->getId());
            }
        }

        foreach (['email' => 'user.email_changed', 'username' => 'user.username_changed'] as $field => $event) {
            if (isset($changes[$field]) && $changes[$field][0] !== $changes[$field][1]) {
                $this->audit->log($event, [
                    'target_email' => $user->getEmail(),
                    'old_' . $field => $changes[$field][0],
                    'new_' . $field => $changes[$field][1],
                ], $user->getId());
            }
        }
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $user = $args->getObject();
        if ($user instanceof User) {
            // The generated id is gone by postRemove, so remember it now and report it
            // only once the delete has happened.
            $this->removed[$user] = ['id' => $user->getId(), 'email' => $user->getEmail()];
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User || !isset($this->removed[$user])) {
            return;
        }

        $identity = $this->removed[$user];
        unset($this->removed[$user]);

        $this->audit->log('user.deleted', ['target_email' => $identity['email']], $identity['id']);
    }

    /**
     * @param string[] $roles
     *
     * @return string[] sorted, without the implicit ROLE_USER
     */
    private function roles(array $roles): array
    {
        $roles = array_values(array_diff(array_unique($roles), ['ROLE_USER']));
        sort($roles);

        return $roles;
    }
}
