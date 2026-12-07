<?php

namespace App\EventSubscriber;

use App\Entity\Order;
use App\Entity\User;
use App\Message\OrderStatusChangedMessage;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Event\GuardEvent;

class OrderWorkflowSubscriber implements EventSubscriberInterface
{
    /** Transitions onGuard() has a rule for; each must exist in config/packages/workflow.yaml. */
    public const GUARDED_TRANSITIONS = [self::TRANSITION_SHIP];

    private const TRANSITION_SHIP = 'ship';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly Security $security
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'workflow.order.completed' => 'onCompleted',
            'workflow.order.guard' => 'onGuard',
        ];
    }

    /**
     * Called when a workflow transition is completed
     */
    public function onCompleted(CompletedEvent $event): void
    {
        /** @var Order $order */
        $order = $event->getSubject();

        if ($order->isDraft()) {
            return;
        }

        $transition = $event->getTransition();

        // "shipped" = the parcel left the building. Stamp it whichever path applied the
        // transition: an admin status change, or DHL's pickup scan via TrackingService.
        if ($transition->getName() === 'ship' && $order->getDispatchedAt() === null) {
            $order->setDispatchedAt(new \DateTime());
        }
        $marking = $event->getMarking();
        $places = $marking->getPlaces();
        $newStatus = array_key_first($places);

        $fromPlaces = $transition->getFroms();
        $oldStatus = reset($fromPlaces) ?: 'unknown';

        // Draft submission (draft -> new) already sends the order confirmation via
        // OrderCreatedMessage (OrderPriceProcessor). Emitting a status-change email
        // here too would double-send the same confirmation, so skip it.
        if ($oldStatus === Order::STATUS_DRAFT && $newStatus === Order::STATUS_NEW) {
            return;
        }

        $user = $this->security->getUser();
        $modifiedBy = null;
        if ($user instanceof User) {
            $modifiedBy = [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'fullName' => $user->getFullName(),
                'firstName' => $user->getFirstName(),
                'lastName' => $user->getLastName()
            ];
        }

        $this->logger->info('Order workflow transition completed', [
            'order_id' => $order->getId(),
            'order_number' => $order->getOrderNumber(),
            'transition' => $transition->getName(),
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'workflow' => $event->getWorkflowName(),
            'modified_by' => $modifiedBy
        ]);

        $message = new OrderStatusChangedMessage(
            $order->getId(),
            $oldStatus,  // old status from transition
            $newStatus   // new status
        );

        if ($modifiedBy) {
            $message->setModifiedBy($modifiedBy);
        }

        $this->messageBus->dispatch($message);

        $this->logger->info('OrderStatusChangedMessage dispatched', [
            'order_id' => $order->getId(),
            'new_status' => $newStatus
        ]);
    }

    /**
     * Guard conditions to control who can perform transitions
     */
    public function onGuard(GuardEvent $event): void
    {
        /** @var Order $order */
        $order = $event->getSubject();
        $transition = $event->getTransition()->getName();

        switch ($transition) {
            case self::TRANSITION_SHIP:
                // An order cannot be shipped without a shipping address.
                if (empty($order->getShippingAddress())) {
                    $event->setBlocked(true, 'An order cannot be shipped without a shipping address.');

                    $this->logger->warning('Order shipment blocked: missing shipping address', [
                        'order_id' => $order->getId(),
                    ]);
                }
                break;
        }
    }
}
