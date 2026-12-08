<?php

namespace App\Controller;

use App\Repository\OrderDocumentRepository;
use App\Repository\OrderRepository;
use App\Security\Voter\OrderAccessVoter;
use App\Service\OrderDocumentStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Downloads an order document (abas order confirmation) for anyone who may see
 * the order: the same check as the order PDF export (own company, admin).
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
    #[IsGranted('ROLE_USER')]
    public function __invoke(int $id, int $documentId): BinaryFileResponse
    {
        $order = $this->orderRepository->find($id) ?? throw new NotFoundHttpException('Order not found.');
        // Whoever may read the order as JSON may read its documents. Others get the
        // same answer as for an order that does not exist.
        if (!$this->isGranted(OrderAccessVoter::OWN, $order)) {
            throw new NotFoundHttpException('Order not found.');
        }

        $document = $this->documentRepository->find($documentId);
        $path = $document && $document->getOrder()?->getId() === $order->getId()
            ? $this->storage->getPath($document->getFileName())
            : null;
        if (!$path) {
            throw new NotFoundHttpException('Document not found.');
        }

        // Not public: the file carries names, addresses and prices, and is only for whoever
        // passed the checks above; no shared cache or browser history may keep it.
        $response = new BinaryFileResponse($path, 200, [], false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('order-confirmation-%s.pdf', $order->getOrderNumber()),
        );

        return $response;
    }
}
