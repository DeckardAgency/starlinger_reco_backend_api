<?php

namespace App\Controller;

use App\Entity\Order;
use App\Repository\ErpLogRepository;
use App\Repository\OrderRepository;
use App\Service\AuditLogger;
use App\Service\DeliveryCostCalculator;
use App\Service\Erp\ErpOrderPayloadBuilder;
use App\Service\Erp\ErpOrderSender;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin view of an order's ERP handoff: where it stands, the message that is
 * (or would be) sent, and the log of everything exchanged with the middleware.
 * Kept out of order:read on purpose: abas error texts are not for customers
 * (order:read carries only erpStatus and erpAttempts, and only for admins).
 */
#[IsGranted('ROLE_ADMIN')]
final class OrderErpController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ErpLogRepository $logRepository,
        private readonly ErpOrderSender $sender,
        private readonly ErpOrderPayloadBuilder $payloadBuilder,
        private readonly DeliveryCostCalculator $deliveryCostCalculator,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/api/v1/orders/{id}/erp', name: 'order_erp_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        return $this->json($this->describe($this->findOrder($id)));
    }

    /**
     * "Send to ERP": sends now (or logs, in log mode). Allowed for orders that
     * were never sent, failed, only logged or rejected by abas, and for one stuck in
     * "sending" longer than ErpOrderSender::STALE_CLAIM_MINUTES (its outcome is
     * unknown: check abas first; the card says so through outcomeUnknown).
     */
    #[Route('/api/v1/orders/{id}/erp/send', name: 'order_erp_send', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function send(int $id): JsonResponse
    {
        $order = $this->findOrder($id);

        if (!$this->sender->isEnabled()) {
            return $this->json(['error' => 'Sending orders to abas is switched off (ERP_SEND_MODE=off).'], Response::HTTP_CONFLICT);
        }
        if ($order->isDraft()) {
            return $this->json(['error' => 'Drafts are not sent to abas.'], Response::HTTP_CONFLICT);
        }

        $result = $this->sender->send($order, true);
        // erp_log has no user column: the audit log records who pressed "Send to ERP".
        $this->audit->log('erp.order_sent_manually', [
            'order_id' => $order->getId(),
            'order_number' => $order->getOrderNumber(),
            'result' => $result,
            'erp_status' => $order->getErpStatus(),
        ]);
        if ($result === ErpOrderSender::RESULT_SKIPPED) {
            return $this->json([
                'error' => sprintf('The order is already with abas (status "%s") and is not sent again.', $order->getErpStatus()),
            ], Response::HTTP_CONFLICT);
        }

        return $this->json(['result' => $result] + $this->describe($order));
    }

    private function findOrder(int $id): Order
    {
        return $this->orderRepository->find($id) ?? throw new NotFoundHttpException('Order not found.');
    }

    /** @return array<string, mixed> */
    private function describe(Order $order): array
    {
        // Preview with the delivery charge it would get, without fixing it yet.
        $deliveryCost = $order->getDeliveryCost() ?? $this->deliveryCostCalculator->forOrder($order);

        return [
            'mode' => $this->sender->getMode(),
            'status' => $order->getErpStatus(),
            'attempts' => $order->getErpAttempts(),
            'error' => $order->getErpError(),
            'erpReference' => $order->getErpReference(),
            'abasReference' => $order->getAbasReference(),
            'sentAt' => $order->getErpSentAt()?->format(DATE_ATOM),
            'resultAt' => $order->getErpResultAt()?->format(DATE_ATOM),
            'confirmedAt' => $order->getErpConfirmedAt()?->format(DATE_ATOM),
            'deliveryCost' => $deliveryCost,
            'problems' => $order->isDraft() ? [] : $this->payloadBuilder->problems($order, $deliveryCost),
            'payload' => $order->isDraft() ? null : $this->payloadBuilder->build($order, $deliveryCost),
            'canSend' => $this->sender->isEnabled() && !$order->isDraft() && (in_array($order->getErpStatus(), [
                null, Order::ERP_PENDING, Order::ERP_FAILED, Order::ERP_LOGGED, Order::ERP_REJECTED,
            ], true) || $this->sender->isStuckSending($order)),
            // A send that ended without an answer: abas may or may not have the order.
            // Check in abas before sending it again.
            'outcomeUnknown' => $this->sender->isStuckSending($order),
            'logs' => array_map(fn ($log) => $log->toArray(), $this->logRepository->findForOrder($order)),
        ];
    }
}
