<?php

namespace App\EventListener;

use App\Entity\ClientProductPrice;
use App\Entity\DeliveryPrice;
use App\Entity\Discount;
use App\Entity\PackagingPrice;
use App\Entity\ProductDiscount;
use App\Service\AuditLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Audits every change of what a customer pays: client prices, discounts, product
 * discounts, delivery and packaging prices. One record per write (price.created,
 * price.changed with old and new values, price.deleted with the last values), with
 * the actor from AuditLogger. Before, a changed or deleted price left only an
 * updated_at, without actor or previous value.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
final class PricingAuditListener
{
    private const AUDITED = [ClientProductPrice::class, Discount::class, ProductDiscount::class, DeliveryPrice::class, PackagingPrice::class];
    private const IGNORED_FIELDS = ['createdAt', 'updatedAt'];

    /** @var \SplObjectStorage<object, array<string, mixed>> */
    private \SplObjectStorage $removed;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->removed = new \SplObjectStorage();
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($this->isAudited($entity)) {
            $this->audit->log('price.created', $this->identify($entity) + ['values' => $this->snapshot($args->getObjectManager(), $entity)]);
        }
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$this->isAudited($entity)) {
            return;
        }

        $values = [];
        foreach ($args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity) as $field => [$old, $new]) {
            if (!in_array($field, self::IGNORED_FIELDS, true)) {
                $values[$field] = ['old' => self::scalar($old), 'new' => self::scalar($new)];
            }
        }
        if ($values !== []) {
            $this->audit->log('price.changed', $this->identify($entity) + ['values' => $values]);
        }
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($this->isAudited($entity)) {
            // The id is gone by postRemove: keep what the record should say.
            $this->removed[$entity] = $this->identify($entity) + ['values' => $this->snapshot($args->getObjectManager(), $entity)];
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if (isset($this->removed[$entity])) {
            $context = $this->removed[$entity];
            unset($this->removed[$entity]);
            $this->audit->log('price.deleted', $context);
        }
    }

    private function isAudited(object $entity): bool
    {
        foreach (self::AUDITED as $class) {
            if ($entity instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function identify(object $entity): array
    {
        return array_filter([
            'entity' => (new \ReflectionClass($entity))->getShortName(),
            'id' => method_exists($entity, 'getId') ? $entity->getId() : null,
            'client_id' => method_exists($entity, 'getClient') ? $entity->getClient()?->getId() : null,
            'product_id' => method_exists($entity, 'getProduct') ? $entity->getProduct()?->getId() : null,
        ], static fn ($value): bool => $value !== null);
    }

    /** @return array<string, mixed> the mapped fields of the row, relations as ids */
    private function snapshot(\Doctrine\Persistence\ObjectManager $manager, object $entity): array
    {
        $metadata = $manager->getClassMetadata($entity::class);
        $values = [];
        foreach ($metadata->getFieldNames() as $field) {
            if (!in_array($field, self::IGNORED_FIELDS, true) && $field !== 'id') {
                $values[$field] = self::scalar($metadata->getFieldValue($entity, $field));
            }
        }
        foreach ($metadata->getAssociationNames() as $association) {
            if ($metadata->isSingleValuedAssociation($association)) {
                $values[$association] = self::scalar($metadata->getFieldValue($entity, $association));
            }
        }

        return $values;
    }

    private static function scalar(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            is_object($value) && method_exists($value, 'getId') => $value->getId(),
            $value instanceof \BackedEnum => $value->value,
            is_object($value) => null,
            default => $value,
        };
    }
}
