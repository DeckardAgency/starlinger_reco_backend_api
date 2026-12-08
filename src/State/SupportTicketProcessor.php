<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\SupportTicket;
use App\Service\MediaUploader;
use App\Service\RequestInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Security\Core\Security;

class SupportTicketProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MailerInterface $mailer,
        private Security $security,
        private RequestStack $requestStack,
        private ValidatorInterface $validator,
        private MediaUploader $uploader,
        #[Autowire('%env(ORDER_ADMIN_EMAIL)%')]
        private string $adminEmail
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // Set the current user if creating a new ticket
        if ($operation instanceof \ApiPlatform\Metadata\Post) {
            $request = $this->requestStack->getCurrentRequest();

            if (!$data instanceof SupportTicket) {
                // multipart/form-data is not deserialized: build the ticket from the form fields.
                $data = new SupportTicket();

                if ($request instanceof Request) {
                    $fields = $request->request->all();
                    $data->setSubject(trim((string) RequestInput::string($fields['subject'] ?? null)));
                    $data->setMessage(trim((string) RequestInput::string($fields['message'] ?? null)));
                    $data->setUrgency(RequestInput::string($fields['urgency'] ?? 'medium') ?? '');
                    $data->setOrderId(RequestInput::string($fields['orderId'] ?? null));
                    $data->setMachine(RequestInput::string($fields['machine'] ?? null));
                }
            }

            $user = $this->security->getUser();
            if ($user) {
                $data->setUser($user);
            }

            // The operation does not deserialize, so nothing has validated the ticket
            // yet. Before the attachment: an invalid ticket stores no file.
            $violations = $this->validator->validate($data);
            if (count($violations) > 0) {
                throw new ValidationException($violations);
            }

            // A refused attachment (size, type, empty) is a 400, so the client
            // knows the ticket was not created without it.
            if ($request instanceof Request && $request->files->get('attachment') !== null) {
                // Customers' attachments are kept out of the web root and handed out
                // only by SupportTicketAttachmentController, after the access check.
                $mediaItem = $this->uploader->store(
                    RequestInput::file($request, 'attachment'),
                    5 * MediaUploader::MB,
                    MediaUploader::DOCUMENT_TYPES,
                    'ticket-attachments',
                    true
                );
                $this->entityManager->persist($mediaItem);
                $data->setAttachment($mediaItem);
            }
        }

        $this->entityManager->persist($data);
        $this->entityManager->flush();

        // Send email notification to admin for new tickets
        if ($operation instanceof \ApiPlatform\Metadata\Post) {
            $this->sendAdminNotification($data);
        }

        return $data;
    }

    private function sendAdminNotification(SupportTicket $ticket): void
    {
        $user = $ticket->getUser();
        $userEmail = $user ? $user->getEmail() : 'Unknown';
        $userName = $user ? $user->getFullName() : 'Unknown User';

        $urgencyLabel = match($ticket->getUrgency()) {
            'high' => 'HIGH',
            'medium' => 'MEDIUM',
            'low' => 'LOW',
            default => 'MEDIUM'
        };

        // The type only: the file is opened in the admin, not named in a mail.
        $attachment = $ticket->getAttachment();
        $attachmentInfo = 'No';
        if ($attachment) {
            $attachmentInfo = sprintf('Yes (%s), open the ticket in the admin to download it', $attachment->getMimeType());
        }

        $emailBody = sprintf(
            "A new support ticket has been created:\n\n" .
            "Ticket ID: %s\n" .
            "Subject: %s\n" .
            "Urgency: %s\n" .
            "Status: %s\n\n" .
            "Submitted by: %s (%s)\n\n" .
            "Message:\n%s\n\n" .
            "---\n" .
            "Order ID: %s\n" .
            "Product: %s\n" .
            "Attachment: %s\n\n" .
            "Created at: %s",
            $ticket->getId(),
            $ticket->getSubject(),
            $urgencyLabel,
            strtoupper($ticket->getStatus()),
            $userName,
            $userEmail,
            $ticket->getMessage(),
            $ticket->getOrderId() ?: 'N/A',
            $ticket->getMachine() ?: 'N/A',
            $attachmentInfo,
            $ticket->getCreatedAt()->format('Y-m-d H:i:s')
        );

        $email = (new Email())
            ->from('noreply@starlinger.com')
            ->to($this->adminEmail)
            ->subject(sprintf('[Support Ticket] %s - %s', $urgencyLabel, $ticket->getSubject()))
            ->text($emailBody);

        try {
            $this->mailer->send($email);
        } catch (\Exception $e) {
            // An email failure must not fail the request.
        }
    }
}
