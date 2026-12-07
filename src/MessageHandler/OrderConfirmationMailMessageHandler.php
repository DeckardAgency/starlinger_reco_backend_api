<?php

namespace App\MessageHandler;

use App\Message\OrderConfirmationMailMessage;
use App\Repository\OrderDocumentRepository;
use App\Repository\OrderRepository;
use App\Service\OrderDocumentStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * Emails abas's order confirmation PDF to the customer when the order was
 * already past "new" (so no "in process" status email carries it).
 */
#[AsMessageHandler]
final class OrderConfirmationMailMessageHandler
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly OrderDocumentRepository $documentRepository,
        private readonly OrderDocumentStorage $documentStorage,
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
        private readonly string $senderEmail,
        private readonly string $clientAppUrl,
    ) {
    }

    public function __invoke(OrderConfirmationMailMessage $message): void
    {
        $order = $this->orderRepository->find($message->getOrderId());
        $document = $this->documentRepository->find($message->getDocumentId());
        $user = $order?->getUser();
        $path = $document ? $this->documentStorage->getPath($document->getFileName()) : null;

        if (!$order || !$document || $document->getOrder()?->getId() !== $order->getId() || !$path || !$user?->getEmail()) {
            $this->logger->warning('Order confirmation email skipped: order, document, file or recipient missing', [
                'order_id' => $message->getOrderId(),
                'document_id' => $message->getDocumentId(),
            ]);

            return;
        }

        $email = (new Email())
            ->from(new Address($this->senderEmail, 'Starlinger Orders'))
            ->to(new Address($user->getEmail(), (string) $user->getFullName()))
            ->subject('Order confirmation for your Starlinger order #' . $order->getOrderNumber())
            ->html($this->twig->render('emails/customer/order_erp_confirmation.html.twig', [
                'order' => $order,
                'user' => $user,
                'base_url' => rtrim($this->clientAppUrl, '/'),
            ]))
            ->attachFromPath($path, self::attachmentName((string) $order->getOrderNumber()), 'application/pdf');

        $this->mailer->send($email);
    }

    public static function attachmentName(string $orderNumber): string
    {
        return sprintf('Order confirmation %s.pdf', $orderNumber);
    }
}
