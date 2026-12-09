<?php

namespace App\MessageHandler;

use App\Message\OrderCreatedMessage;
use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Security\Roles;
use App\Service\PriceCalculator;
use App\Service\OrderLogService;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Psr\Log\LoggerInterface;
use Twig\Environment;
use Doctrine\ORM\EntityManagerInterface;

#[AsMessageHandler]
class OrderCreatedMessageHandler
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly Environment $twig,
        private readonly PriceCalculator $priceCalculator,
        private readonly OrderLogService $orderLogService,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $adminEmail = 'admin@example.com',
        private readonly string $senderEmail = 'noreply@example.com',
        private readonly string $clientAppUrl = 'http://localhost:4200'
    ) {
    }

    public function __invoke(OrderCreatedMessage $message): void
    {
        $orderId = $message->getOrderId();
        $metadata = $message->getMetadata();
        $modifiedBy = $metadata['modifiedBy'] ?? null;

        $this->logger->info('Handling OrderCreatedMessage', [
            'order_id' => $orderId,
            'metadata' => $metadata
        ]);

        try {
            $order = $this->orderRepository->find($orderId);

            if (!$order) {
                $this->logger->error('Order not found in database', [
                    'order_id' => $orderId
                ]);
                return;
            }

            $this->logger->info('Found order', [
                'order_number' => $order->getOrderNumber(),
                'order_status' => $order->getStatus(),
                'is_draft' => $order->isDraft(),
                'total_amount' => $order->getTotalAmount(),
                'items_count' => $order->getItems()->count(),
                'created_by' => $modifiedBy
            ]);

            if ($order->isDraft() || $order->getStatus() === Order::STATUS_DRAFT) {
                $this->logger->info('Skipping notifications for draft order', [
                    'order_id' => $orderId
                ]);
                return;
            }

            // Idempotency guard: the submission log (draft -> new) is written by this
            // handler before the emails go out and by nothing else, so its presence
            // means this message was already processed. On a messenger retry (e.g. a
            // later flush failed) skipping here prevents duplicate confirmation emails
            // and duplicate order logs.
            foreach ($this->orderLogService->getOrderHistory($order) as $existingLog) {
                if ($existingLog->getPreviousStatus() === Order::STATUS_DRAFT
                    && $existingLog->getNewStatus() === Order::STATUS_NEW) {
                    $this->logger->info('OrderCreatedMessage already processed; skipping to stay idempotent', [
                        'order_id' => $orderId,
                    ]);
                    return;
                }
            }

            $description = sprintf(
                'Order created and submitted by %s',
                $this->getModifiedByName($modifiedBy)
            );

            if ($order->getStatus() === Order::STATUS_NEW) {
                $log = $this->orderLogService->logOrderSubmission(
                    $order,
                    $description,
                    [
                        'created_by' => $modifiedBy,
                        'operation' => $metadata['operation'] ?? 'create'
                    ]
                );

                if ($log !== null) {
                    $this->entityManager->flush();

                    $this->logger->info('Order creation logged', [
                        'order_id' => $orderId,
                        'log_id' => $log->getId(),
                        'created_by_name' => $this->getModifiedByName($modifiedBy)
                    ]);
                }
            }

            // Calculate client-specific prices once and reuse them for every
            // notification path (admin, customer, finance): the item details
            // and total are identical for all recipients of this message.
            $items = $this->priceCalculator->getOrderItemsDetails($order);
            $totalAmount = $this->priceCalculator->calculateOrderTotal($order);

            $this->sendAdminNotification($order, $modifiedBy, $items, $totalAmount);

            $this->sendCustomerNotification($order, $items, $totalAmount);

            $this->sendFinanceNotifications($order, $items, $totalAmount);

        } catch (\Exception $e) {
            $this->logger->error('Error in OrderCreatedMessageHandler', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // Re-throw to let the message bus handle retry logic
            throw $e;
        }
    }

    private function sendAdminNotification(Order $order, ?array $modifiedBy, array $items, float $totalAmount): void
    {
        try {
            $templateParams = [
                'order' => $order,
                'items' => $items,
                'totalAmount' => $totalAmount,
                'base_url' => $this->getBaseUrl(),
                'createdBy' => $modifiedBy,
                'createdByName' => $this->getModifiedByName($modifiedBy),
            ];

            $htmlContent = $this->twig->render('emails/admin/order_submitted.html.twig', $templateParams);

            $email = (new Email())
                ->from(new Address($this->senderEmail, 'Order System'))
                ->to(new Address($this->adminEmail, 'Admin'))
                ->subject('New Order Received: #' . $order->getOrderNumber())
                ->html($htmlContent);

            $this->logger->info('Sending admin email notification', [
                'from' => $this->senderEmail,
                'to' => $this->adminEmail,
                'subject' => 'New Order Received: #' . $order->getOrderNumber(),
                'created_by' => $this->getModifiedByName($modifiedBy)
            ]);

            $this->mailer->send($email);

            $this->logger->info('Admin email notification sent successfully');
        } catch (\Exception $e) {
            $this->logger->error('Failed to send admin email notification', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'order_id' => $order->getId()            ]);

            // Don't re-throw - email failure shouldn't break the process
        }
    }

    private function sendCustomerNotification(Order $order, array $items, float $totalAmount): void
    {
        try {
            $user = $order->getUser();

            if (!$user || !$user->getEmail()) {
                $this->logger->warning('Cannot send customer notification: no user or email', [
                    'order_id' => $order->getId(),
                    'order_number' => $order->getOrderNumber()
                ]);
                return;
            }

            $customerEmail = $user->getEmail();
            $customerName = $user->getFullName();

            // The company the order belongs to (Order::$client: an agent's customer, else
            // the user's company when it was placed) and its shipping address: the old
            // shop's confirmation shows both.
            $company = $order->getClient() ?? $user->getClient();
            $shippingAddress = $order->getShippingAddressId() !== null
                ? $this->entityManager->find(\App\Entity\Address::class, $order->getShippingAddressId())
                : null;

            $templateParams = [
                'order' => $order,
                'user' => $user,
                'items' => $items,
                'totalAmount' => $totalAmount,
                'companyName' => $company?->getName(),
                'shippingAddressEntity' => $shippingAddress,
                'base_url' => $this->getBaseUrl(),
                'supportEmail' => $_ENV['SUPPORT_EMAIL'] ?? 'support@starlinger.com',
                'supportPhone' => $_ENV['SUPPORT_PHONE'] ?? null,
            ];

            $htmlContent = $this->twig->render('emails/customer/order_confirmation.html.twig', $templateParams);

            // The old shop's subject: "Order confirmation #<number> - <company>"
            $subject = 'Order confirmation #' . $order->getOrderNumber() . ($company?->getName() ? ' - ' . $company->getName() : '');
            $email = (new Email())
                ->from(new Address($this->senderEmail, 'Starlinger Orders'))
                ->to(new Address($customerEmail, $customerName))
                ->subject($subject)
                ->html($htmlContent);

            $this->logger->info('Sending customer email notification', [
                'from' => $this->senderEmail,
                'to' => $customerEmail,
                'subject' => $subject
            ]);

            $this->mailer->send($email);

            // Queued for the worker (async transport), not yet delivered.
            $this->logger->info('Customer email notification queued');

            $this->orderLogService->logEmailSent(
                $order,
                'Customer confirmation email queued',
                [
                    'email_type' => 'order_confirmation',
                    'recipient' => $customerEmail,
                    'subject' => $subject
                ]
            );
            $this->entityManager->flush();

        } catch (\Exception $e) {
            $this->logger->error('Failed to send customer email notification', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'order_id' => $order->getId()            ]);

            // Don't re-throw - email failure shouldn't break the process
        }
    }

    /**
     * Notify all ROLE_FINANCE users of the company the order belongs to: the managed
     * client when a client agent ordered on its behalf, otherwise the ordering
     * user's company at the time (Order::$client). Finance users only receive
     * notifications; they cannot log in.
     */
    private function sendFinanceNotifications(Order $order, array $items, float $totalAmount): void
    {
        try {
            $client = $order->getClient();
            if (!$client) {
                return;
            }

            $qb = $this->entityManager->createQueryBuilder();
            $qb->select('u')
                ->from(\App\Entity\User::class, 'u')
                ->where('u.client = :client')
                ->andWhere('u.isActive = true')
                ->andWhere('u.roles LIKE :role')
                ->setParameter('client', $client)
                ->setParameter('role', '%ROLE_FINANCE%');

            $financeUsers = $qb->getQuery()->getResult();

            if (empty($financeUsers)) {
                return;
            }

            $templateParams = [
                'order' => $order,
                'user' => $order->getUser(),
                'items' => $items,
                'totalAmount' => $totalAmount,
                'companyName' => $client->getName(),
                'shippingAddressEntity' => $order->getShippingAddressId() !== null
                    ? $this->entityManager->find(\App\Entity\Address::class, $order->getShippingAddressId())
                    : null,
                'base_url' => $this->getBaseUrl(),
                'supportEmail' => $_ENV['SUPPORT_EMAIL'] ?? 'support@starlinger.com',
                'supportPhone' => $_ENV['SUPPORT_PHONE'] ?? null,
            ];

            foreach ($financeUsers as $financeUser) {
                if (!$financeUser->getEmail()) {
                    continue;
                }

                // A finance-only account cannot log in: no link to an account it cannot open.
                $htmlContent = $this->twig->render('emails/customer/order_confirmation.html.twig', $templateParams + [
                    'show_account_link' => Roles::mayLogIn($financeUser->getRoles()),
                ]);

                $email = (new Email())
                    ->from(new Address($this->senderEmail, 'Starlinger Orders'))
                    ->to(new Address($financeUser->getEmail(), $financeUser->getFullName() ?? 'Finance'))
                    ->subject('Order placed: #' . $order->getOrderNumber())
                    ->html($htmlContent);

                $this->mailer->send($email);

                $this->logger->info('Finance notification sent', [
                    'recipient' => $financeUser->getEmail(),
                    'order' => $order->getOrderNumber(),
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to send finance notifications', [
                'error' => $e->getMessage(),
                'order_id' => $order->getId(),
            ]);
            // Don't re-throw: email failures shouldn't break the order process
        }
    }

    /**
     * Get the base URL for email links
     */
    private function getBaseUrl(): string
    {
        // Use the configured customer-app URL, not $_SERVER['HTTP_HOST']: that is
        // unset in the async worker and host-header-poisonable when run synchronously.
        return rtrim($this->clientAppUrl, '/');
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
