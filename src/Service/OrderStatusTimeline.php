<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;

/**
 * Presentation of an order status in the status-change e-mails: headline, texts,
 * colour and the four-step progress timeline (submitted, confirmed, dispatched,
 * delivered).
 *
 * The payment statuses (waiting_for_payment, paid) say nothing about fulfilment:
 * an order is paid either before processing continues or after delivery. Their
 * position on the timeline is taken from the most recent fulfilment status in the
 * order history, and is at least "confirmed" (a payment request means the order
 * was accepted).
 */
final class OrderStatusTimeline
{
    public const STATE_COMPLETED = 'completed';
    public const STATE_CURRENT = 'current';
    public const STATE_PENDING = 'pending';

    private const STEP_LABELS = ['Order Submitted', 'Order Confirmed', 'Order Dispatched', 'Order Delivered'];

    /** Number of finished timeline steps per fulfilment status. */
    private const FINISHED_STEPS = [
        Order::STATUS_DRAFT => 0,
        Order::STATUS_NEW => 1,
        Order::STATUS_IN_PROCESS => 2,
        Order::STATUS_READY_FOR_SHIPMENT => 2,
        Order::STATUS_SHIPPED => 3,
        Order::STATUS_DELIVERED => 4,
    ];

    private const PAYMENT_STATUSES = [Order::STATUS_WAITING_FOR_PAYMENT, Order::STATUS_PAID];

    /** Statuses that end the order without delivery: no timeline is shown. */
    private const CLOSED_WITHOUT_DELIVERY = [Order::STATUS_CANCELED, Order::STATUS_REVERSAL];

    /** CSS colour class of the e-mail templates per status. */
    private const TONES = [
        Order::STATUS_DRAFT => 'draft',
        Order::STATUS_NEW => 'submitted',
        Order::STATUS_WAITING_FOR_PAYMENT => 'submitted',
        Order::STATUS_IN_PROCESS => 'confirmed',
        Order::STATUS_PAID => 'confirmed',
        Order::STATUS_READY_FOR_SHIPMENT => 'confirmed',
        Order::STATUS_SHIPPED => 'dispatched',
        Order::STATUS_DELIVERED => 'completed',
        Order::STATUS_CANCELED => 'canceled',
        Order::STATUS_REVERSAL => 'canceled',
    ];

    private const CUSTOMER_HEADLINES = [
        Order::STATUS_NEW => 'Your order has been received and is being reviewed',
        Order::STATUS_IN_PROCESS => 'Your order has been confirmed and is being processed',
        Order::STATUS_WAITING_FOR_PAYMENT => 'Your order is waiting for payment',
        Order::STATUS_PAID => 'We have received your payment',
        Order::STATUS_READY_FOR_SHIPMENT => 'Your order is ready for shipment',
        Order::STATUS_SHIPPED => 'Your order has been dispatched',
        Order::STATUS_DELIVERED => 'Your order has been delivered successfully',
        Order::STATUS_CANCELED => 'Your order has been canceled',
        Order::STATUS_REVERSAL => 'Your order has been reversed',
    ];

    private const CUSTOMER_DETAILS = [
        Order::STATUS_NEW => ["We're currently reviewing your order. You'll receive another notification once it's confirmed."],
        Order::STATUS_IN_PROCESS => ["Your order has been confirmed and will be dispatched soon. We'll notify you once it's on its way."],
        Order::STATUS_WAITING_FOR_PAYMENT => ['The payment for this order is still open. If you have already paid, no further action is needed.'],
        Order::STATUS_PAID => ['Thank you. Your payment has been registered.'],
        Order::STATUS_READY_FOR_SHIPMENT => ["Your order is packed and will be handed over to the carrier shortly. We'll notify you once it's on its way."],
        Order::STATUS_SHIPPED => ['Your order is on its way!'],
        Order::STATUS_DELIVERED => [
            "Thank you for your order! We hope you're satisfied with your purchase.",
            "If you have any feedback about your experience, we'd love to hear from you.",
        ],
        Order::STATUS_CANCELED => [
            'Your order has been canceled. If you have already paid for this order, a refund will be processed within 3 to 5 business days.',
            "If you have any questions about this cancellation, please don't hesitate to contact us.",
        ],
        Order::STATUS_REVERSAL => [
            'Your order has been reversed.',
            "If you have any questions about this reversal, please don't hesitate to contact us.",
        ],
    ];

    private const ADMIN_DESCRIPTIONS = [
        Order::STATUS_DRAFT => 'This order is saved as a draft and has not been submitted yet.',
        Order::STATUS_NEW => 'This order has been submitted by the customer and is awaiting confirmation.',
        Order::STATUS_IN_PROCESS => 'This order has been reviewed and confirmed. It is being processed.',
        Order::STATUS_WAITING_FOR_PAYMENT => 'This order is waiting for the payment of the customer.',
        Order::STATUS_PAID => 'The payment for this order has been registered.',
        Order::STATUS_READY_FOR_SHIPMENT => "This order is packed. It's ready for dispatch.",
        Order::STATUS_SHIPPED => 'This order has been dispatched and is on its way to the customer.',
        Order::STATUS_DELIVERED => 'This order has been successfully delivered and completed.',
        Order::STATUS_CANCELED => 'This order has been canceled.',
        Order::STATUS_REVERSAL => 'This order has been reversed after dispatch.',
    ];

    /** Follow-up hint for the admin e-mail: [alert colour, label, text]. */
    private const ADMIN_ACTIONS = [
        Order::STATUS_NEW => ['warning', 'Action Required:', 'Please review this order and confirm it if everything is correct.'],
        Order::STATUS_IN_PROCESS => ['success', 'Next Step:', 'Prepare the order for dispatch.'],
        Order::STATUS_PAID => ['success', 'Next Step:', 'Continue processing unless the order has already been delivered.'],
        Order::STATUS_READY_FOR_SHIPMENT => ['success', 'Next Step:', 'Hand the order over to the carrier.'],
        Order::STATUS_SHIPPED => ['info', 'Remember:', 'Update tracking information and monitor delivery progress.'],
    ];

    /**
     * @param string   $status          the new order status
     * @param string[] $earlierStatuses statuses the order had before, newest first
     *
     * @return array{
     *     status: string,
     *     label: string,
     *     tone: string,
     *     headline: string,
     *     details: string[],
     *     adminDescription: string,
     *     adminAction: array{tone: string, label: string, text: string}|null,
     *     steps: list<array{number: int, label: string, state: string}>,
     *     isClosed: bool,
     *     isDelivered: bool
     * }
     */
    public static function describe(string $status, array $earlierStatuses = []): array
    {
        $label = ucwords(str_replace('_', ' ', $status));
        $action = self::ADMIN_ACTIONS[$status] ?? null;

        return [
            'status' => $status,
            'label' => $label,
            'tone' => self::TONES[$status] ?? 'draft',
            'headline' => self::CUSTOMER_HEADLINES[$status] ?? 'Your order status has been updated to: ' . $label,
            'details' => self::CUSTOMER_DETAILS[$status] ?? [],
            'adminDescription' => self::ADMIN_DESCRIPTIONS[$status]
                ?? 'This is a notification to inform you that the order status has been changed.',
            'adminAction' => $action === null ? null : ['tone' => $action[0], 'label' => $action[1], 'text' => $action[2]],
            'steps' => self::steps($status, $earlierStatuses),
            'isClosed' => in_array($status, self::CLOSED_WITHOUT_DELIVERY, true),
            'isDelivered' => self::finishedSteps($status, $earlierStatuses) === count(self::STEP_LABELS),
        ];
    }

    /**
     * @param string[] $earlierStatuses
     *
     * @return list<array{number: int, label: string, state: string}>
     */
    private static function steps(string $status, array $earlierStatuses): array
    {
        if (in_array($status, self::CLOSED_WITHOUT_DELIVERY, true)) {
            return [];
        }

        $finished = self::finishedSteps($status, $earlierStatuses);
        $steps = [];
        foreach (self::STEP_LABELS as $index => $label) {
            $steps[] = [
                'number' => $index + 1,
                'label' => $label,
                'state' => match (true) {
                    $index < $finished => self::STATE_COMPLETED,
                    // The step after the last finished one is in progress. A draft has
                    // not started: nothing is current.
                    $index === $finished && $finished > 0 => self::STATE_CURRENT,
                    default => self::STATE_PENDING,
                },
            ];
        }

        return $steps;
    }

    /** @param string[] $earlierStatuses */
    private static function finishedSteps(string $status, array $earlierStatuses): int
    {
        if (isset(self::FINISHED_STEPS[$status])) {
            return self::FINISHED_STEPS[$status];
        }

        if (!in_array($status, self::PAYMENT_STATUSES, true)) {
            return 0;
        }

        foreach ($earlierStatuses as $earlier) {
            if (isset(self::FINISHED_STEPS[$earlier])) {
                return max(2, self::FINISHED_STEPS[$earlier]);
            }
        }

        return 2;
    }

    private function __construct()
    {
    }
}
