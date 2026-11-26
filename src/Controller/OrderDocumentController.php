<?php

namespace App\Controller;

use App\Repository\OrderDocumentRepository;
use App\Repository\OrderRepository;
use App\Service\OrderDocumentStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Downloads an order document (abas order confirmation) for anyone who may see
 * the order: the same VIEW check as the order PDF export (owner, own company,
 * managing agent, admin).
 */
final class OrderDocumentController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly OrderDocumentRepository $documentRepository,
        private readonly OrderDocumentStorage $storage,
    ) {
    }

    #[Route(
        path: '/api/v1/orders/{id}/documents/{documentId}',
        name: 'order_document_download',
        methods: ['GET'],
        requirements: ['id' => '\d+', 'documentId' => '\d+']
    )]
    public function __invoke(int $id, int $documentId): BinaryFileResponse
    {
        $order = $this->orderRepository->find($id) ?? throw new NotFoundHttpException('Order not found.');
        $this->denyAccessUnlessGranted('VIEW', $order);

        $document = $this->documentRepository->find($documentId);
        $path = $document && $document->getOrder()?->getId() === $order->getId()
            ? $this->storage->getPath($document->getFileName())
            : null;
        if (!$path) {
            throw new NotFoundHttpException('Document not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('order-confirmation-%s.pdf', $order->getOrderNumber()),
        );

        return $response;
    }
}
