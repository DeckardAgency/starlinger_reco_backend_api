<?php

namespace App\EventListener;

use App\Entity\Order;
use App\Message\SendOrderToErpMessage;
use App\Service\Erp\ErpOrderSender;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues an order for the ERP middleware the moment it is placed — whichever
 * path places it (API POST/PATCH, /submit, checkout), like OrderNumberListener.
 * The order is marked "pending" in the same flush and the send message goes out
 * after the commit, so the worker always finds the order in the database.
 *
 * Imported legacy orders (written with plain SQL) and later edits of placed
 * orders never trigger it; with ERP_SEND_MODE=off nothing is queued.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ErpHandoffListener
{
    /** @var list<Order> */
    private array $queued = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly string $mode,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!in_array($this->mode, [ErpOrderSender::MODE_LOG, ErpOrderSender::MODE_ON], true)) {
            return;
        }

        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $metadata = $em->getClassMetadata(Order::class);

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Order && self::isPlaced($entity)) {
                $this->queue($entity);
                $uow->recomputeSingleEntityChangeSet($metadata, $entity);
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Order || !self::isPlaced($entity)) {
                continue;
            }
            $change = $uow->getEntityChangeSet($entity)['isDraft'] ?? null;
            if ($change !== null && $change[0] === true && $change[1] === false) {
                $this->queue($entity);
                $uow->recomputeSingleEntityChangeSet($metadata, $entity);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $queued = $this->queued;
        $this->queued = [];

        foreach ($queued as $order) {
            if ($order->getId() !== null) {
                $this->bus->dispatch(new SendOrderToErpMessage($order->getId()));
            }
        }
    }

    private function queue(Order $order): void
    {
        $order->setErpStatus(Order::ERP_PENDING);
        $this->queued[] = $order;
    }

    private static function isPlaced(Order $order): bool
    {
        return !$order->isDraft()
            && $order->getErpStatus() === null
            && $order->getStatus() !== Order::STATUS_CANCELED;
    }
}
