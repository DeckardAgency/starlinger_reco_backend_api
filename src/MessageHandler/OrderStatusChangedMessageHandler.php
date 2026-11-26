<?php

namespace App\MessageHandler;

use App\Message\OrderStatusChangedMessage;
use App\Entity\Order;
use App\Entity\OrderDocument;
use App\Repository\OrderDocumentRepository;
use App\Repository\OrderRepository;
use App\Service\OrderDocumentStorage;
use App\Service\PriceCalculator;
use App\Service\OrderLogService;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Twig\Environment;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\EntityManagerInterface;

#[AsMessageHandler]
class OrderStatusChangedMessageHandler
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly MailerInterface $mailer,
        private readonly Environment     $twig,
        private readonly LoggerInterface $logger,
        private readonly PriceCalculator $priceCalculator,
        private readonly OrderLogService $orderLogService,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $adminEmail = 'admin@example.com',
        private readonly string $senderEmail = 'noreply@example.com',
        private readonly string $clientAppUrl = 'http://localhost:4200',
        private readonly ?OrderDocumentRepository $documentRepository = null,
        private readonly ?OrderDocumentStorage $documentStorage = null,
    ) {
    }

    public function __invoke(OrderStatusChangedMessage $message): void
    {
        $orderId = $message->getOrderId();
        $newStatus = $message->getNewStatus();
        $previousStatus = $message->getOldStatus();
        $modifiedBy = $message->getModifiedBy();

        $this->logger->info('Handling OrderStatusChangedMessage', [
            'order_id' => $orderId,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'modified_by' => $modifiedBy
        ]);

        try {
            $order = $this->orderRepository->find($orderId);

            if (!$order) {
                $this->logger->error('Order not found in database', [
                    'order_id' => $orderId
                ]);
                return;
            }

            // Create description with user information
            $description = sprintf(
                'Status changed by %s via API',
                $message->getModifiedByFullName() ?? 'Unknown User'
            );

            // Log the status change with user information
            $log = $this->orderLogService->logStatusChange(
                $order,
                $previousStatus,
                $newStatus,
                $description,
                [
                    'message_id' => uniqid('msg_'),
                    'processed_at' => (new \DateTime())->format('Y-m-d H:i:s'),
                    'handler' => self::class,
                    'modified_by' => $modifiedBy
                ]
            );

            // Persist the log if created
            if ($log !== null) {
                $this->entityManager->flush();

                $this->logger->info('Order status change logged', [
                    'order_id' => $orderId,
                    'log_id' => $log->getId(),
                    'transition' => $log->getTransitionDescription(),
                    'modified_by_name' => $message->getModifiedByFullName()
                ]);
            }

            // Don't send notifications for draft status
            if ($newStatus === Order::STATUS_DRAFT) {
                $this->logger->info('Skipping notifications for draft status', [
                    'order_id' => $orderId
                ]);
                return;
            }

            // Calculate client-specific prices once and reuse for both
            // notification paths — item details and total are identical
            // for all recipients of this message.
            $items = $this->priceCalculator->getOrderItemsDetails($order);
            $totalAmount = $this->priceCalculator->calculateOrderTotal($order);

            // Send admin notification with user info
            $this->sendAdminNotification($order, $newStatus, $previousStatus, $modifiedBy, $items, $totalAmount);

            // Send customer notification
            $this->sendCustomerNotification($order, $newStatus, $previousStatus, $items, $totalAmount);

        } catch (\Exception $e) {
            $this->logger->error('Error in OrderStatusChangedMessageHandler', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // Re-throw to let the message bus handle retry logic
            throw $e;
        }
    }

    private function sendAdminNotification(Order $order, string $newStatus, string $previousStatus, ?array $modifiedBy, array $items, float $totalAmount): void
    {
        try {
            // Determine which template to use based on the new status
            $templateName = match ($newStatus) {
                Order::STATUS_NEW => 'emails/admin/order_submitted.html.twig',
                Order::STATUS_SHIPPED => 'emails/admin/order_dispatched.html.twig',
                Order::STATUS_DELIVERED => 'emails/admin/order_completed.html.twig',
                Order::STATUS_CANCELED => 'emails/admin/order_canceled.html.twig',
                default => 'emails/admin/order_status_changed.html.twig',
            };

            // Get the appropriate subject based on status
            $subject = match ($newStatus) {
                Order::STATUS_NEW => 'New Order Submitted: #' . $order->getOrderNumber(),
                Order::STATUS_SHIPPED => 'Order #' . $order->getOrderNumber() . ' has been shipped',
                Order::STATUS_DELIVERED => 'Order #' . $order->getOrderNumber() . ' has been delivered',
                Order::STATUS_CANCELED => 'Order #' . $order->getOrderNumber() . ' has been canceled',
                default => 'Order #' . $order->getOrderNumber() . ' status changed to ' . ucwords(str_replace('_', ' ', $newStatus)),
            };

            $this->logger->info('Preparing to send admin email notification', [
                'template' => $templateName,
                'subject' => $subject,
                'previous_status' => $previousStatus,
                'new_status' => $newStatus,
                'modified_by' => $modifiedBy
            ]);

            // Check if template exists
            if (!$this->twig->getLoader()->exists($templateName)) {
                $this->logger->warning('Template not found, falling back to generic template', [
                    'missing_template' => $templateName
                ]);
                $templateName = 'emails/admin/order_status_changed.html.twig';

                // Check if the fallback template exists
                if (!$this->twig->getLoader()->exists($templateName)) {
                    throw new \Exception('Email template not found: ' . $templateName);
                }
            }

            // Get order history for context
            $orderHistory = $this->orderLogService->getOrderHistory($order);

            // Prepare template parameters
            $templateParams = [
                'order' => $order,
                'status' => $newStatus,
                'previousStatus' => $previousStatus,
                'items' => $items,
                'totalAmount' => $totalAmount,
                'orderHistory' => $orderHistory,
                'statusChangeCount' => count($orderHistory),
                'base_url' => $this->getBaseUrl(),
                'modifiedBy' => $modifiedBy,
                'modifiedByName' => $this->getModifiedByName($modifiedBy),
            ];

            // Render email content using Twig
            $htmlContent = $this->twig->render($templateName, $templateParams);

            // Create and send the email
            $email = (new Email())
                ->from(new Address($this->senderEmail, 'Order System'))
                ->to(new Address($this->adminEmail, 'Admin'))
                ->subject($subject)
                ->html($htmlContent);

            $this->mailer->send($email);

            $this->logger->info('Admin email notification sent', [
                'status' => $newStatus,
                'order_number' => $order->getOrderNumber(),
                'modified_by' => $this->getModifiedByName($modifiedBy)
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to send admin email notification', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'order_id' => $order->getId()            ]);

            // Don't re-throw - email failure shouldn't break the process
        }
    }

    private function sendCustomerNotification(Order $order, string $newStatus, string $previousStatus, array $items, float $totalAmount): void
    {
        try {
            $user = $order->getUser();

            if (!$user || !$user->getEmail()) {
                $this->logger->warning('Cannot send customer status notification: no user or email', [
                    'order_id' => $order->getId(),
                    'order_number' => $order->getOrderNumber()
                ]);
                return;
            }

            $customerEmail = $user->getEmail();
            $customerName = $user->getFullName();

            // Get the appropriate subject based on status
            $subject = match ($newStatus) {
                Order::STATUS_NEW => 'Order Received: #' . $order->getOrderNumber(),
                Order::STATUS_SHIPPED => 'Your Starlinger Order #' . $order->getOrderNumber() . ' has Been Shipped',
                Order::STATUS_DELIVERED => 'Your Starlinger Order #' . $order->getOrderNumber() . ' has Been Delivered',
                Order::STATUS_CANCELED => 'Cancellation Confirmation for Starlinger Order #' . $order->getOrderNumber(),
                default => 'Update on Your Order #' . $order->getOrderNumber(),
            };

            // Determine which template to use based on the new status
            $templateName = match ($newStatus) {
                Order::STATUS_NEW => 'emails/customer/order_confirmation.html.twig',
                Order::STATUS_SHIPPED => 'emails/customer/order_dispatched.html.twig',
                Order::STATUS_DELIVERED => 'emails/customer/order_completed.html.twig',
                Order::STATUS_CANCELED => 'emails/customer/order_canceled.html.twig',
                default => 'emails/customer/order_status_changed.html.twig',
            };

            // Check if template exists, fall back to generic if not
            if (!$this->twig->getLoader()->exists($templateName)) {
                $templateName = 'emails/customer/order_status_changed.html.twig';
            }

            // Prepare template parameters
            $templateParams = [
                'order' => $order,
                'user' => $user,
                'status' => $newStatus,
                'previousStatus' => $previousStatus,
                'items' => $items,
                'totalAmount' => $totalAmount,
                'base_url' => $this->getBaseUrl(),
                'isFirstTimeCustomer' => $this->isFirstTimeCustomer($user),
                'supportEmail' => $_ENV['SUPPORT_EMAIL'] ?? 'support@starlinger.com',
                'supportPhone' => $_ENV['SUPPORT_PHONE'] ?? '+43 1 234 5678',
            ];

            // Render email content using Twig
            $htmlContent = $this->twig->render($templateName, $templateParams);

            // Create and send the email
            $email = (new Email())
                ->from(new Address($this->senderEmail, 'Starlinger Orders'))
                ->to(new Address($customerEmail, $customerName))
                ->subject($subject)
                ->html($htmlContent);

            // "In process" set by abas's order confirmation: the confirmation PDF
            // travels with this email, as in the old webshop.
            if ($newStatus === Order::STATUS_IN_PROCESS) {
                $this->attachOrderConfirmation($email, $order);
            }

            $this->mailer->send($email);

            $this->logger->info('Customer status notification email sent', [
                'customer_email' => $customerEmail,
                'status' => $newStatus,
                'order_number' => $order->getOrderNumber()
            ]);

            // Log email sent in order history (only if not same status)
            if ($previousStatus !== $newStatus) {
                $emailLog = $this->orderLogService->logStatusChange(
                    $order,
                    $newStatus,
                    $newStatus, // Same status - just logging email sent
                    'Customer notification email sent',
                    [
                        'email_type' => 'status_notification',
                        'recipient' => $customerEmail,
                        'subject' => $subject,
                        'template' => $templateName
                    ]
                );

                if ($emailLog !== null) {
                    $this->entityManager->flush();
                }
            }

        } catch (\Exception $e) {
            $this->logger->error('Failed to send customer status notification', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'order_id' => $order->getId()            ]);

            // Don't re-throw - email failure shouldn't break the process
        }
    }

    /**
     * Get the base URL for email links
     */
    private function attachOrderConfirmation(Email $email, Order $order): void
    {
        $document = $this->documentRepository?->findLatestOfType($order, OrderDocument::TYPE_ORDER_CONFIRMATION);
        $path = $document ? $this->documentStorage?->getPath($document->getFileName()) : null;
        if ($path) {
            $email->attachFromPath($path, OrderConfirmationMailMessageHandler::attachmentName((string) $order->getOrderNumber()), 'application/pdf');
        }
    }

    private function getBaseUrl(): string
    {
        // Configured customer-app URL (not $_SERVER['HTTP_HOST'], which is unset in
        // the async worker and host-header-poisonable if run synchronously).
        return rtrim($this->clientAppUrl, '/');
    }

    /**
     * Check if this is the customer's first order
     */
    private function isFirstTimeCustomer($user): bool
    {
        $orderCount = $this->orderRepository->count([
            'user' => $user,
            'status' => [
                Order::STATUS_DELIVERED,
                Order::STATUS_SHIPPED,
                Order::STATUS_IN_PROCESS
            ]
        ]);

        return $orderCount === 0;
    }

    /**
     * Get formatted name from modifiedBy array
     */
    private function getModifiedByName(?array $modifiedBy): string
    {
        if (!$modifiedBy) {
            return 'System';
        }

        return $modifiedBy['fullName'] ??
            ($modifiedBy['firstName'] . ' ' . $modifiedBy['lastName']) ??
            $modifiedBy['email'] ??
            'Unknown User';
    }
}
