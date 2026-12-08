<?php

namespace App\EventListener;

use App\Entity\Order;
use App\Service\AuditLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * A deleted order takes its status history (order_log) along, so the deletion
 * itself is recorded: order.deleted with id, number, status, company and actor.
 * Drafts deleted from the webshop are recorded too (is_draft tells them apart).
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
final class OrderDeletionAuditListener
{
    /** @var \SplObjectStorage<Order, array<string, mixed>> */
    private \SplObjectStorage $removed;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->removed = new \SplObjectStorage();
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $order = $args->getObject();
        if (!$order instanceof Order) {
            return;
        }

        // The id is gone by postRemove: keep what the record should say.
        $this->removed[$order] = [
            'order_id' => $order->getId(),
            'order_number' => $order->getOrderNumber(),
            'status' => $order->getStatus(),
            'is_draft' => $order->isDraft(),
            'client_id' => ($order->getOnBehalfOfClient() ?? $order->getUser()?->getClient())?->getId(),
            'total_amount' => $order->getTotalAmount(),
            'erp_status' => $order->getErpStatus(),
        ];
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $order = $args->getObject();
        if ($order instanceof Order && isset($this->removed[$order])) {
            $context = $this->removed[$order];
            unset($this->removed[$order]);
            $this->audit->log('order.deleted', $context);
        }
    }
}
