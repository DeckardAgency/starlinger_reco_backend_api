<?php

namespace App\Controller;

use App\Entity\SupportTicket;
use App\Entity\User;
use App\Repository\SupportTicketRepository;
use App\Service\MediaUploader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Hands out a support ticket's attachment to whoever may read the ticket: admins, the
 * logins of the ticket owner's company, or the owner itself when it has no company
 * (the same scope as ClientOwnershipExtension for SupportTicket). Another company's
 * ticket answers like a missing one. The file lives outside the web root.
 */
#[AsController]
final class SupportTicketAttachmentController
{
    public function __construct(
        private readonly SupportTicketRepository $tickets,
        private readonly MediaUploader $uploader,
        private readonly Security $security,
    ) {
    }

    #[Route('/api/v1/support_tickets/{id}/attachment', name: 'support_ticket_attachment', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(string $id): BinaryFileResponse
    {
        $ticket = $this->tickets->find($id);
        $media = $ticket instanceof SupportTicket && $this->mayRead($ticket) ? $ticket->getAttachment() : null;
        $file = $media !== null ? $this->uploader->storedFileOf($media) : null;
        if ($file === null) {
            throw new NotFoundHttpException('Attachment not found.');
        }

        $response = new BinaryFileResponse($file, 200, [], false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Type', (string) $media->getMimeType());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $name = (string) $media->getFilename();
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
            preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'attachment'
        );

        return $response;
    }

    private function mayRead(SupportTicket $ticket): bool
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $caller = $this->security->getUser();
        $owner = $ticket->getUser();
        if (!$caller instanceof User || !$owner instanceof User) {
            return false;
        }
        if ($caller->getClient() === null) {
            return $owner->getId() === $caller->getId();
        }

        return $owner->getClient()?->getId() === $caller->getClient()->getId();
    }
}
