<?php

namespace App\Service\Erp;

use App\Entity\Order;
use App\Entity\OrderDocument;
use App\Message\OrderConfirmationMailMessage;
use App\Repository\OrderDocumentRepository;
use App\Service\OrderDocumentStorage;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Brings abas's order confirmation PDF for one order into the shop: downloads
 * it from the middleware, stores it, and tells the customer. A "new" order
 * moves to "in process" (that status email carries the PDF); an order that is
 * already further along gets the PDF in an email of its own.
 *
 * Two callers: the middleware's callback (ErpCallbackHandler) and the scheduled
 * check (app:erp:fetch-confirmations) for confirmations whose callback failed
 * or never came. The same PDF is stored and emailed once, whoever asks first.
 */
class ErpConfirmationImporter
{
    public function __construct(
        private readonly ErpClient $client,
        private readonly OrderDocumentRepository $documentRepository,
        private readonly OrderDocumentStorage $documentStorage,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus,
        private readonly WorkflowInterface $orderStateMachine,
    ) {
    }

    /**
     * @param string|null $reference used when the order has no middleware reference of its own
     *
     * @return bool true when a new PDF was stored, false when this PDF was already there
     *
     * @throws ErpException when the middleware has no PDF (yet) or cannot be reached
     */
    public function import(Order $order, ?string $reference = null): bool
    {
        $pdf = $this->client->fetchOrderConfirmation(
            (string) ErpOrderPayloadBuilder::customerCode($order),
            (string) ($order->getErpReference() ?: $reference),
        );
        $sha1 = sha1($pdf);

        $document = $this->entityManager->wrapInTransaction(function () use ($order, $pdf, $sha1): ?OrderDocument {
            // Callback and scheduled check can arrive together: one at a time per
            // order, so the second one finds the PDF the first one stored.
            $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
            if ($this->documentRepository->findOneByHash($order, OrderDocument::TYPE_ORDER_CONFIRMATION, $sha1)) {
                return null;
            }

            $document = (new OrderDocument())
                ->setType(OrderDocument::TYPE_ORDER_CONFIRMATION)
                ->setFileName($this->documentStorage->save($order, OrderDocument::TYPE_ORDER_CONFIRMATION, $pdf))
                ->setSha1($sha1)
                ->setSize(strlen($pdf));
            $order->addDocument($document);
            $this->entityManager->persist($document);
            $order->setErpStatus(Order::ERP_CONFIRMED)->setErpConfirmedAt(new \DateTime())->setErpError(null);

            return $document;
        });

        if (!$document) {
            return false;
        }

        // "new" to "in process": the status email (OrderStatusChangedMessageHandler)
        // attaches this PDF. Any other status: send the PDF on its own.
        if ($order->getStatus() === Order::STATUS_NEW && $this->orderStateMachine->can($order, 'start_processing')) {
            $this->orderStateMachine->apply($order, 'start_processing');
            $this->entityManager->flush();
        } else {
            $this->bus->dispatch(new OrderConfirmationMailMessage((int) $order->getId(), (int) $document->getId()));
        }

        return true;
    }
}
