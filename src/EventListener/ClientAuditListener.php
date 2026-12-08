<?php

namespace App\EventListener;

use App\Entity\Client;
use App\Service\AuditLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;

/**
 * Audits the company records wherever they change (API, console): created,
 * deleted, changed (the changed fields, with old and new value for the fields that
 * decide access and money), and the links of an agent company to the companies it
 * manages, which decide for whom its agents may order.
 *
 * The links live only in the join table, so no entity update reports them: they are
 * collected in onFlush and written in postFlush, once the flush has succeeded.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ClientAuditListener
{
    /** Fields recorded with their old and new value; other changed fields are named only. */
    private const VALUE_FIELDS = ['name', 'code', 'email', 'isActive', 'isArchived', 'isClientAgent', 'purchaseLimit', 'amountSpent', 'maxActiveUsers'];

    /**
     * Bookkeeping that tells nothing about who changed what. (amountSpent is recorded:
     * orders move it in plain SQL, so a change seen here is a person's edit of the budget.)
     */
    private const IGNORED_FIELDS = ['updatedAt', 'createdAt'];

    /** @var \SplObjectStorage<Client, array{id: int|null, code: string|null}> */
    private \SplObjectStorage $removed;

    /** @var \SplObjectStorage<Client, array{added: \SplObjectStorage<Client, true>, removed: \SplObjectStorage<Client, true>}> */
    private \SplObjectStorage $linkChanges;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->removed = new \SplObjectStorage();
        $this->linkChanges = new \SplObjectStorage();
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $client = $args->getObject();
        if (!$client instanceof Client) {
            return;
        }

        $this->audit->log('client.created', [
            'client_id' => $client->getId(),
            'client_code' => $client->getCode(),
            'client_name' => $client->getName(),
            'is_client_agent' => $client->getIsClientAgent(),
        ]);
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $client = $args->getObject();
        if (!$client instanceof Client) {
            return;
        }

        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($client);
        $fields = array_values(array_diff(array_keys($changes), self::IGNORED_FIELDS));
        if ($fields === []) {
            return;
        }
        sort($fields);

        $values = [];
        foreach (self::VALUE_FIELDS as $field) {
            if (isset($changes[$field])) {
                $values[$field] = ['old' => $changes[$field][0], 'new' => $changes[$field][1]];
            }
        }

        $this->audit->log('client.changed', [
            'client_id' => $client->getId(),
            'client_code' => $client->getCode(),
            'fields' => $fields,
            'values' => $values,
        ]);
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $client = $args->getObject();
        if ($client instanceof Client) {
            // The id is gone by postRemove: remember it and report once the delete happened.
            $this->removed[$client] = ['id' => $client->getId(), 'code' => $client->getCode()];
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $client = $args->getObject();
        if (!$client instanceof Client || !isset($this->removed[$client])) {
            return;
        }

        $identity = $this->removed[$client];
        unset($this->removed[$client]);

        $this->audit->log('client.deleted', ['client_id' => $identity['id'], 'client_code' => $identity['code']]);
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledCollectionUpdates() as $collection) {
            if ($this->isAgentLinks($collection)) {
                $this->collect($collection->getOwner(), $collection->getInsertDiff(), $collection->getDeleteDiff());
            }
        }
        // A collection that is replaced or cleared as a whole is deleted with its snapshot.
        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            if ($this->isAgentLinks($collection)) {
                $this->collect($collection->getOwner(), [], $collection->getSnapshot());
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->linkChanges;
        $this->linkChanges = new \SplObjectStorage();

        foreach ($pending as $agent) {
            $added = $this->ids($pending[$agent]['added']);
            $removed = $this->ids($pending[$agent]['removed']);
            // A link removed and added again in the same flush did not change.
            [$added, $removed] = [array_values(array_diff($added, $removed)), array_values(array_diff($removed, $added))];
            if ($added === [] && $removed === []) {
                continue;
            }

            $this->audit->log('client.managed_clients_changed', [
                'client_id' => $agent->getId(),
                'client_code' => $agent->getCode(),
                'added_client_ids' => $added,
                'removed_client_ids' => $removed,
            ]);
        }
    }

    private function isAgentLinks(PersistentCollection $collection): bool
    {
        return $collection->getOwner() instanceof Client && $collection->getMapping()->fieldName === 'managedClients';
    }

    /**
     * @param iterable<Client> $added
     * @param iterable<Client> $removed
     */
    private function collect(Client $agent, iterable $added, iterable $removed): void
    {
        if (!isset($this->linkChanges[$agent])) {
            $this->linkChanges[$agent] = ['added' => new \SplObjectStorage(), 'removed' => new \SplObjectStorage()];
        }
        $entry = $this->linkChanges[$agent];
        foreach ($added as $client) {
            $entry['added'][$client] = true;
        }
        foreach ($removed as $client) {
            $entry['removed'][$client] = true;
        }
    }

    /**
     * @param \SplObjectStorage<Client, true> $clients
     *
     * @return int[] sorted ids
     */
    private function ids(\SplObjectStorage $clients): array
    {
        $ids = [];
        foreach ($clients as $client) {
            $ids[] = (int) $client->getId();
        }
        sort($ids);

        return array_values(array_unique($ids));
    }
}
