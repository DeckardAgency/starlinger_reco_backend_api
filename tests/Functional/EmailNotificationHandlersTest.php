<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\Product;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Entity\UserInvitation;
use App\Message\OrderCreatedMessage;
use App\Message\OrderStatusChangedMessage;
use App\Message\OrderTrackingChangedMessage;
use App\Message\UserAccountCreatedMessage;
use App\Message\UserInvitedMessage;
use App\MessageHandler\OrderCreatedMessageHandler;
use App\MessageHandler\OrderStatusChangedMessageHandler;
use App\MessageHandler\OrderTrackingChangedMessageHandler;
use App\MessageHandler\UserAccountCreatedMessageHandler;
use App\MessageHandler\UserInvitedMessageHandler;
use App\Repository\OrderRepository;
use App\Repository\TrackingEventRepository;
use App\Repository\UserInvitationRepository;
use App\Repository\UserRepository;
use App\Service\OrderLogService;
use App\Service\OrderStatusTimeline;
use App\Service\PriceCalculator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Twig\Environment;

/**
 * The e-mail message handlers: who receives what, with which subject and template.
 *
 * Each handler is built with the real repositories, Twig and services of the test
 * container and a recording mailer, so nothing is queued on the shared transport.
 * Fixtures carry a unique per-run suffix and are deleted in tearDown.
 */
final class EmailNotificationHandlersTest extends KernelTestCase
{
    private const ADMIN_INBOX = 'order-desk@example.test';
    private const SENDER = 'sender@example.test';
    private const APP_URL = 'https://shop.example.test/';

    private EntityManagerInterface $em;
    private string $suffix;
    /** @var Email[] */
    private array $sent = [];
    private MailerInterface $mailer;

    private Client $company;
    private Client $otherCompany;
    private User $customer;
    private Product $product;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = 'enh' . bin2hex(random_bytes(4));
        $this->sent = [];

        $sent = &$this->sent;
        $this->mailer = new class($sent) implements MailerInterface {
            /** @param Email[] $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent[] = $message;
            }
        };

        $this->company = (new Client())->setName('Mail Co ' . $this->suffix)->setCode('ENH-A-' . $this->suffix);
        $this->otherCompany = (new Client())->setName('Other Co ' . $this->suffix)->setCode('ENH-B-' . $this->suffix);
        $this->em->persist($this->company);
        $this->em->persist($this->otherCompany);

        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);

        $this->product = (new Product())
            ->setName('Mail Product ' . $this->suffix)
            ->setSlug('mail-product-' . $this->suffix)
            ->setPartNo('MP-' . $this->suffix)
            ->setPrice(40.0);
        $this->em->persist($this->product);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->em->clear();
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix . '@example.test';
                $orders = 'SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s';
                $conn->executeStatement('DELETE FROM order_log WHERE order_id IN (SELECT id FROM (' . $orders . ') x)', ['s' => $like]);
                $conn->executeStatement('DELETE FROM tracking_event WHERE order_ref_id IN (SELECT id FROM (' . $orders . ') x)', ['s' => $like]);
                $conn->executeStatement('DELETE FROM order_item WHERE order_ref_id IN (SELECT id FROM (' . $orders . ') x)', ['s' => $like]);
                $conn->executeStatement('DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user_invitation WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM product WHERE slug = :s', ['s' => 'mail-product-' . $this->suffix]);
                $conn->executeStatement('DELETE FROM client WHERE code IN (:a, :b)', ['a' => 'ENH-A-' . $this->suffix, 'b' => 'ENH-B-' . $this->suffix]);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- order created --------------------------------------------------------------

    public function testOrderCreatedNotifiesAdminCustomerAndTheActiveFinanceUsersOfTheClient(): void
    {
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->company);
        $inactiveFinance = $this->makeUser('finance-off', ['ROLE_FINANCE'], $this->company);
        $inactiveFinance->setIsActive(false);
        $foreignFinance = $this->makeUser('finance-other', ['ROLE_FINANCE'], $this->otherCompany);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder(Order::STATUS_NEW);

        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $order->getId(), null, [
            'modifiedBy' => ['fullName' => 'Test Customer', 'email' => $this->customer->getEmail()],
            'operation' => 'create',
        ]));

        $number = $order->getOrderNumber();
        self::assertSame(
            [
                self::ADMIN_INBOX => 'New Order Received: #' . $number,
                // The old shop's subject
                $this->customer->getEmail() => 'Order confirmation #' . $number . ' - ' . $this->company->getName(),
                $finance->getEmail() => 'Order placed: #' . $number,
            ],
            $this->subjectsByRecipient()
        );
        self::assertArrayNotHasKey($inactiveFinance->getEmail(), $this->subjectsByRecipient());
        self::assertArrayNotHasKey($foreignFinance->getEmail(), $this->subjectsByRecipient());
        self::assertArrayNotHasKey($colleague->getEmail(), $this->subjectsByRecipient());

        // The customer's confirmation carries the old shop's content.
        $confirmation = (string) $this->sentTo($this->customer->getEmail())->getHtmlBody();
        foreach (['Thank you for your order!', 'Payment information', 'Delivery address:', 'Billing address:', 'Item code',
                  $this->product->getPartNo(), 'Subtotal:', 'Total value', 'Retention of Ownership',
                  'GENERAL TERMS OF DELIVERY of 08-06-2020'] as $expected) {
            self::assertStringContainsString($expected, $confirmation);
        }

        foreach ($this->sent as $email) {
            self::assertSame(self::SENDER, $email->getFrom()[0]->getAddress());
            self::assertCount(1, $email->getTo(), 'one recipient per message');
            self::assertStringContainsString((string) $number, (string) $email->getHtmlBody());
            self::assertStringContainsString($this->product->getName(), (string) $email->getHtmlBody());
        }

        // The links point at the configured webshop URL, never at a request host.
        self::assertStringContainsString('https://shop.example.test/', (string) $this->mailTo($this->customer->getEmail())->getHtmlBody());
        self::assertStringNotContainsString('shop.example.test//', (string) $this->mailTo($this->customer->getEmail())->getHtmlBody());
        // A finance-only account cannot log in: its mail has no link into an account.
        self::assertStringNotContainsString('/customer/orders/', (string) $this->mailTo($finance->getEmail())->getHtmlBody());
        self::assertStringContainsString('/customer/orders/', (string) $this->mailTo($this->customer->getEmail())->getHtmlBody());

        // The submission is written to the order history, then the confirmation that went out.
        $logs = $this->logs($order);
        self::assertCount(2, $logs);
        self::assertSame(['draft', 'new'], [$logs[0]['previous_status'], $logs[0]['new_status']]);
        self::assertSame(['new', 'new', 'Customer confirmation email queued'], array_values($logs[1]));
    }

    public function testOrderCreatedIsIdempotentOnRedelivery(): void
    {
        $order = $this->makeOrder(Order::STATUS_NEW);
        $message = new OrderCreatedMessage((int) $order->getId());

        $this->orderCreatedHandler()($message);
        $first = count($this->sent);
        self::assertSame(2, $first, 'admin and customer');

        $this->em->clear();
        $this->orderCreatedHandler()($message);

        self::assertCount($first, $this->sent, 'a redelivered message sends nothing again');
        self::assertCount(2, $this->logs($order), 'the submission and the confirmation e-mail, once each');
    }

    public function testOrderCreatedOnBehalfOfAManagedClientNotifiesThatClientsFinanceUsers(): void
    {
        $agentFinance = $this->makeUser('finance-agent', ['ROLE_FINANCE'], $this->company);
        $managedFinance = $this->makeUser('finance-managed', ['ROLE_FINANCE'], $this->otherCompany);
        $order = $this->makeOrder(Order::STATUS_NEW);
        // As if an agent of this company had placed it for the other one.
        $order->setOnBehalfOfClient($this->otherCompany)->assignCompanies();
        $this->em->flush();

        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $order->getId()));

        $recipients = array_keys($this->subjectsByRecipient());
        self::assertContains($managedFinance->getEmail(), $recipients);
        self::assertNotContains($agentFinance->getEmail(), $recipients);
        self::assertContains($this->customer->getEmail(), $recipients);
    }

    public function testOrderCreatedNamesTheCompanyTheOrderBelongsToEvenAfterTheUserMoved(): void
    {
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->company);
        $order = $this->makeOrder(Order::STATUS_NEW);
        // Moved to another company before the confirmation went out: the order stays with
        // the company it was placed for (Order::$client).
        $this->customer->setClient($this->otherCompany);
        $this->em->flush();

        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $order->getId()));

        $subjects = $this->subjectsByRecipient();
        self::assertSame('Order confirmation #' . $order->getOrderNumber() . ' - ' . $this->company->getName(), $subjects[$this->customer->getEmail()]);
        self::assertArrayHasKey($finance->getEmail(), $subjects);
    }

    /** "without 20 % VAT" only for a company that pays VAT; a VAT-exempt one reads "Total value" (the old shop's wording abroad). */
    public function testTheConfirmationMentionsVatOnlyForACompanyThatPaysIt(): void
    {
        $order = $this->makeOrder(Order::STATUS_NEW);
        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $order->getId()));
        self::assertStringContainsString('Total value without 20 % VAT:', (string) $this->sentTo($this->customer->getEmail())->getHtmlBody());

        $this->sent = [];
        $this->company->setVatExempt(true);
        $exempt = $this->makeOrder(Order::STATUS_NEW);
        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $exempt->getId()));
        $confirmation = (string) $this->sentTo($this->customer->getEmail())->getHtmlBody();
        self::assertStringContainsString('Total value:', $confirmation);
        self::assertStringNotContainsString('% VAT', $confirmation);
    }

    /**
     * As the old shop: the customer's confirmation goes in CC to the company's CC list and
     * in BCC to the office (ORDER_CONFIRMATION_BCC) and the company's BCC list. Every
     * address once across To, CC and BCC (To wins, then CC); an invalid office entry is
     * skipped and logged. The admin notice and the finance copies get no copies.
     */
    public function testTheConfirmationGoesToTheCompanysCopiesAndTheOffice(): void
    {
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->company);
        $this->company
            ->setOrderConfirmationCc(['Copy-A@example.test', strtoupper($this->customer->getEmail()), 'copy-b@example.test'])
            ->setOrderConfirmationBcc(['COPY-A@example.test', 'desk@example.test', 'office@example.test']);
        $this->em->flush();
        $order = $this->makeOrder(Order::STATUS_NEW);
        $logger = new \Symfony\Component\ErrorHandler\BufferingLogger();

        $this->orderCreatedHandler(' office@example.test, , not-an-address,Copy-B@example.test ', $logger)(new OrderCreatedMessage((int) $order->getId()));

        $confirmation = $this->sentTo($this->customer->getEmail());
        self::assertSame([$this->customer->getEmail()], self::addresses($confirmation->getTo()));
        self::assertSame(['Copy-A@example.test', 'copy-b@example.test'], self::addresses($confirmation->getCc()), 'the To address is not repeated');
        self::assertSame(['office@example.test', 'desk@example.test'], self::addresses($confirmation->getBcc()), 'the office first, each address once, none of To or CC');

        foreach ([self::ADMIN_INBOX, $finance->getEmail()] as $other) {
            self::assertSame([], $this->sentTo($other)->getCc());
            self::assertSame([], $this->sentTo($other)->getBcc());
        }

        $skipped = array_values(array_filter($logger->cleanLogs(), static fn (array $log): bool => $log[1] === 'Skipped an invalid order confirmation copy address'));
        self::assertCount(1, $skipped);
        self::assertSame(['order_id' => $order->getId(), 'source' => 'ORDER_CONFIRMATION_BCC', 'position' => 3], $skipped[0][2], 'named by its place, not its content');

        $metadata = json_decode((string) $this->em->getConnection()->fetchOne(
            "SELECT metadata FROM order_log WHERE order_id = :id AND comment = 'Customer confirmation email queued'",
            ['id' => $order->getId()]
        ), true);
        self::assertSame([2, 2], [$metadata['cc_count'], $metadata['bcc_count']], 'counts, not addresses');
    }

    public function testWithoutCopiesTheConfirmationHasNoCcOrBcc(): void
    {
        $order = $this->makeOrder(Order::STATUS_NEW);

        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $order->getId()));

        $confirmation = $this->sentTo($this->customer->getEmail());
        self::assertSame([], $confirmation->getCc());
        self::assertSame([], $confirmation->getBcc());
    }

    /** An agent's order belongs to the customer it was placed for: that company's copies, not the agent's. */
    public function testAnAgentsOrderCarriesTheCopiesOfTheCompanyItWasPlacedFor(): void
    {
        $this->company->setOrderConfirmationCc(['agent-cc@example.test'])->setOrderConfirmationBcc(['agent-bcc@example.test']);
        $this->otherCompany->setOrderConfirmationCc(['customer-cc@example.test'])->setOrderConfirmationBcc(['customer-bcc@example.test']);
        $order = $this->makeOrder(Order::STATUS_NEW);
        $order->setOnBehalfOfClient($this->otherCompany)->assignCompanies();
        $this->em->flush();

        $this->orderCreatedHandler('office@example.test')(new OrderCreatedMessage((int) $order->getId()));

        $confirmation = $this->sentTo($this->customer->getEmail());
        self::assertSame(['customer-cc@example.test'], self::addresses($confirmation->getCc()));
        self::assertSame(['office@example.test', 'customer-bcc@example.test'], self::addresses($confirmation->getBcc()));
    }

    /** Status e-mails go to the person who ordered only, as in the old shop. */
    public function testStatusEmailsGetNoCopies(): void
    {
        $this->company->setOrderConfirmationCc(['copy@example.test'])->setOrderConfirmationBcc(['desk@example.test']);
        $order = $this->makeOrder(Order::STATUS_IN_PROCESS);

        $this->statusChangedHandler()(new OrderStatusChangedMessage((int) $order->getId(), 'new', 'in_process'));

        $mail = $this->sentTo($this->customer->getEmail());
        self::assertSame([], $mail->getCc());
        self::assertSame([], $mail->getBcc());
    }

    public function testOrderCreatedSendsNothingForDraftsOrUnknownOrders(): void
    {
        $draft = $this->makeOrder(Order::STATUS_DRAFT);

        $this->orderCreatedHandler()(new OrderCreatedMessage((int) $draft->getId()));
        $this->orderCreatedHandler()(new OrderCreatedMessage(2147483000));

        self::assertSame([], $this->sent);
        self::assertSame([], $this->logs($draft));
    }

    // --- order status changed -------------------------------------------------------

    /** @return iterable<string, array{string, string, string, string, string, string}> */
    public static function statusChanges(): iterable
    {
        // old, new, admin subject, admin marker, customer subject, customer marker
        yield 'in_process' => ['new', 'in_process', 'Order #%s status changed to In Process', 'It is being processed.', 'Update on Your Order #%s', 'Your order has been confirmed and is being processed'];
        yield 'waiting_for_payment' => ['in_process', 'waiting_for_payment', 'Order #%s status changed to Waiting For Payment', 'waiting for the payment', 'Update on Your Order #%s', 'Your order is waiting for payment'];
        yield 'paid' => ['waiting_for_payment', 'paid', 'Order #%s status changed to Paid', 'payment for this order has been registered', 'Update on Your Order #%s', 'We have received your payment'];
        yield 'ready_for_shipment' => ['in_process', 'ready_for_shipment', 'Order #%s status changed to Ready For Shipment', 'ready for dispatch', 'Update on Your Order #%s', 'Your order is ready for shipment'];
        yield 'shipped' => ['ready_for_shipment', 'shipped', 'Order #%s has been shipped', '', 'Your Starlinger Order #%s has Been Shipped', ''];
        yield 'delivered' => ['shipped', 'delivered', 'Order #%s has been delivered', '', 'Your Starlinger Order #%s has Been Delivered', ''];
        yield 'canceled' => ['new', 'canceled', 'Order #%s has been canceled', '', 'Cancellation Confirmation for Starlinger Order #%s', ''];
        yield 'reversal' => ['delivered', 'reversal', 'Order #%s status changed to Reversal', 'reversed after dispatch', 'Update on Your Order #%s', 'Your order has been reversed'];
    }

    #[DataProvider('statusChanges')]
    public function testStatusChangeNotifiesAdminAndCustomer(
        string $old,
        string $new,
        string $adminSubject,
        string $adminMarker,
        string $customerSubject,
        string $customerMarker,
    ): void {
        $order = $this->makeOrder($new);
        $message = (new OrderStatusChangedMessage((int) $order->getId(), $old, $new))
            ->setModifiedBy(['fullName' => 'Olga Operator', 'email' => 'olga@example.test']);

        $this->statusChangedHandler()($message);

        $number = (string) $order->getOrderNumber();
        self::assertSame(
            [
                self::ADMIN_INBOX => sprintf($adminSubject, $number),
                $this->customer->getEmail() => sprintf($customerSubject, $number),
            ],
            $this->subjectsByRecipient()
        );

        $adminHtml = (string) $this->mailTo(self::ADMIN_INBOX)->getHtmlBody();
        $customerHtml = (string) $this->mailTo($this->customer->getEmail())->getHtmlBody();
        self::assertStringContainsString($number, $adminHtml);
        self::assertStringContainsString($number, $customerHtml);
        if ($adminMarker !== '') {
            self::assertStringContainsString($adminMarker, $adminHtml);
        }
        if ($customerMarker !== '') {
            self::assertStringContainsString($customerMarker, $customerHtml);
        }

        // The change itself is written to the order history, once, then the e-mail to the customer.
        $logs = $this->logs($order);
        self::assertCount(2, $logs);
        self::assertSame([$old, $new], [$logs[0]['previous_status'], $logs[0]['new_status']]);
        self::assertStringContainsString('Olga Operator', (string) $logs[0]['comment']);
        self::assertSame([$new, $new, 'Customer notification email queued'], array_values($logs[1]));
    }

    public function testStatusChangeToDraftOrForAnUnknownOrderSendsNothing(): void
    {
        $order = $this->makeOrder(Order::STATUS_DRAFT);

        $this->statusChangedHandler()(new OrderStatusChangedMessage((int) $order->getId(), 'new', 'draft'));
        $this->statusChangedHandler()(new OrderStatusChangedMessage(2147483000, 'new', 'in_process'));

        self::assertSame([], $this->sent);
        self::assertSame([], $this->logs($order));
    }

    public function testPaymentAfterDeliveryShowsAFinishedTimelineInTheCustomerMail(): void
    {
        $order = $this->makeOrder(Order::STATUS_PAID);
        $this->addLog($order, 'shipped', 'delivered', '-2 days');
        $this->addLog($order, 'delivered', 'waiting_for_payment', '-1 day');
        $this->em->flush();
        $this->em->clear();

        $this->statusChangedHandler()(new OrderStatusChangedMessage((int) $order->getId(), 'waiting_for_payment', 'paid'));

        $html = (string) $this->mailTo($this->customer->getEmail())->getHtmlBody();
        self::assertSame(['completed', 'completed', 'completed', 'completed'], $this->stepStates($html));
        self::assertStringContainsString('View All Orders', $html);
        self::assertStringNotContainsString('Track Your Order', $html);
    }

    public function testPrepaymentKeepsTheTimelineAtProcessingInTheCustomerMail(): void
    {
        $order = $this->makeOrder(Order::STATUS_PAID);
        $this->addLog($order, 'new', 'waiting_for_payment', '-1 day');
        $this->em->flush();
        $this->em->clear();

        $this->statusChangedHandler()(new OrderStatusChangedMessage((int) $order->getId(), 'waiting_for_payment', 'paid'));

        $html = (string) $this->mailTo($this->customer->getEmail())->getHtmlBody();
        self::assertSame(['completed', 'completed', 'current', 'pending'], $this->stepStates($html));
        self::assertStringContainsString('Track Your Order', $html);
    }

    // --- status templates -----------------------------------------------------------

    /** @return iterable<string, array{string, string[], string[]}> status, history, expected step states */
    public static function renderedTimelines(): iterable
    {
        yield 'new' => ['new', ['draft'], ['completed', 'current', 'pending', 'pending']];
        yield 'in_process' => ['in_process', ['new'], ['completed', 'completed', 'current', 'pending']];
        yield 'waiting_for_payment' => ['waiting_for_payment', ['in_process'], ['completed', 'completed', 'current', 'pending']];
        yield 'paid' => ['paid', ['waiting_for_payment', 'in_process'], ['completed', 'completed', 'current', 'pending']];
        yield 'ready_for_shipment' => ['ready_for_shipment', ['paid'], ['completed', 'completed', 'current', 'pending']];
        yield 'shipped' => ['shipped', ['ready_for_shipment'], ['completed', 'completed', 'completed', 'current']];
        yield 'delivered' => ['delivered', ['shipped'], ['completed', 'completed', 'completed', 'completed']];
        yield 'canceled' => ['canceled', ['new'], []];
        yield 'reversal' => ['reversal', ['delivered'], []];
    }

    /**
     * @param string[] $history
     * @param string[] $expectedSteps
     */
    #[DataProvider('renderedTimelines')]
    public function testCustomerStatusTemplateRendersTheTimelineOfEveryStatus(string $status, array $history, array $expectedSteps): void
    {
        $order = $this->makeOrder($status);
        $timeline = OrderStatusTimeline::describe($status, $history);

        $html = self::getContainer()->get(Environment::class)->render('emails/customer/order_status_changed.html.twig', [
            'order' => $order,
            'user' => $this->customer,
            'status' => $status,
            'previousStatus' => $history[0],
            'items' => [],
            'totalAmount' => 80.0,
            'base_url' => 'https://shop.example.test',
            'timeline' => $timeline,
        ]);

        self::assertSame($expectedSteps, $this->stepStates($html));
        self::assertSame(count(array_keys($expectedSteps, 'completed', true)), substr_count($html, '>Done</span>'));
        self::assertStringContainsString($timeline['headline'], $html);
        self::assertStringContainsString('class="status-update ' . $timeline['tone'] . '"', $html);
        self::assertStringNotContainsString('status has been updated to:', $html, 'no generic fallback for a workflow status');
        self::assertStringContainsString((string) $order->getOrderNumber(), $html);

        if ($expectedSteps === []) {
            self::assertStringNotContainsString('Order Progress:', $html);
            self::assertStringNotContainsString('Track Your Order', $html);
        } else {
            self::assertStringContainsString('Order Progress:', $html);
            foreach (['Order Submitted', 'Order Confirmed', 'Order Dispatched', 'Order Delivered'] as $label) {
                self::assertStringContainsString($label, $html);
            }
        }

        if ($status === 'delivered') {
            self::assertStringContainsString('View All Orders', $html);
        } elseif ($expectedSteps !== []) {
            self::assertStringContainsString('https://shop.example.test/customer/orders/' . $order->getId(), $html);
        }
        self::assertSame($status === 'shipped', str_contains($html, 'Estimated Delivery:'));
    }

    /**
     * @param string[] $history
     * @param string[] $expectedSteps
     */
    #[DataProvider('renderedTimelines')]
    public function testAdminStatusTemplateDescribesEveryStatus(string $status, array $history, array $expectedSteps): void
    {
        $order = $this->makeOrder($status);
        $timeline = OrderStatusTimeline::describe($status, $history);

        $html = self::getContainer()->get(Environment::class)->render('emails/admin/order_status_changed.html.twig', [
            'order' => $order,
            'status' => $status,
            'previousStatus' => $history[0],
            'items' => [],
            'totalAmount' => 80.0,
            'base_url' => 'https://shop.example.test',
            'modifiedBy' => null,
            'modifiedByName' => 'System',
            'timeline' => $timeline,
        ]);

        self::assertStringContainsString('status-' . $timeline['tone'] . '">' . $timeline['label'] . '</span>', $html);
        self::assertStringContainsString(htmlspecialchars($timeline['adminDescription'], ENT_QUOTES), $html);
        self::assertStringNotContainsString('inform you that the order status has been changed', $html, 'no generic fallback for a workflow status');
        self::assertStringContainsString($this->customer->getEmail(), $html);
        self::assertStringContainsString('https://shop.example.test/admin/orders/' . $order->getId(), $html);

        if ($timeline['adminAction'] !== null) {
            self::assertStringContainsString('alert-' . $timeline['adminAction']['tone'], $html);
            self::assertStringContainsString($timeline['adminAction']['text'], $html);
        } else {
            self::assertStringNotContainsString('Next Step:', $html);
            self::assertStringNotContainsString('Action Required:', $html);
        }
    }

    // --- tracking -------------------------------------------------------------------

    public function testTrackingChangeNotifiesTheCustomerOnly(): void
    {
        $order = $this->makeOrder(Order::STATUS_SHIPPED);
        $order->setTrackingNumber('TRK' . $this->suffix)->setTrackingUrl('https://tracking.example.test/TRK' . $this->suffix);
        $event = (new TrackingEvent())
            ->setOrderRef($order)
            ->setStatus('out_for_delivery')
            ->setLocation('Vienna Hub ' . $this->suffix)
            ->setDescription('With the delivery courier')
            ->setOccurredAt(new \DateTime('-1 hour'));
        $this->em->persist($event);
        $this->em->flush();

        $this->trackingHandler()(new OrderTrackingChangedMessage((int) $order->getId(), (int) $event->getId()));

        self::assertSame(
            [$this->customer->getEmail() => 'Order #' . $order->getOrderNumber() . ': tracking update'],
            $this->subjectsByRecipient()
        );
        $email = $this->sent[0];
        self::assertSame(self::SENDER, $email->getFrom()[0]->getAddress());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Out for delivery', $html);
        self::assertStringContainsString('Vienna Hub ' . $this->suffix, $html);
        self::assertStringContainsString('With the delivery courier', $html);
        self::assertStringContainsString('https://tracking.example.test/TRK' . $this->suffix, $html);
    }

    public function testTrackingChangeForAMissingOrderOrEventSendsNothing(): void
    {
        $order = $this->makeOrder(Order::STATUS_SHIPPED);

        $this->trackingHandler()(new OrderTrackingChangedMessage((int) $order->getId(), 2147483000));
        $this->trackingHandler()(new OrderTrackingChangedMessage(2147483000, 2147483000));

        self::assertSame([], $this->sent);
    }

    // --- invitation -----------------------------------------------------------------

    public function testInvitationMailGoesToTheInviteeWithTheRegistrationLink(): void
    {
        $invitation = $this->makeInvitation('invitee');

        $this->invitationHandler()(new UserInvitedMessage((int) $invitation->getId(), $invitation->getPlainToken()));

        self::assertSame(
            [$invitation->getEmail() => "You've been invited to Starlinger RECO"],
            $this->subjectsByRecipient()
        );
        $email = $this->sent[0];
        self::assertSame(self::SENDER, $email->getFrom()[0]->getAddress());
        self::assertSame('Starlinger RECO', $email->getFrom()[0]->getName());
        self::assertSame('Ina Vited', $email->getTo()[0]->getName());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('https://shop.example.test/register?token=' . $invitation->getPlainToken(), $html);
        self::assertStringNotContainsString((string) $invitation->getToken(), $html, 'the link carries the token, not its hash');
        self::assertStringContainsString('Ina', $html);
    }

    public function testInvitationMailIsNotSentForCompletedRevokedOrUnknownInvitations(): void
    {
        $completed = $this->makeInvitation('done');
        $completed->markAsCompleted();
        $revoked = $this->makeInvitation('revoked');
        $revoked->markAsRevoked();
        $this->em->flush();

        $this->invitationHandler()(new UserInvitedMessage((int) $completed->getId()));
        $this->invitationHandler()(new UserInvitedMessage((int) $revoked->getId()));
        $this->invitationHandler()(new UserInvitedMessage(2147483000));

        self::assertSame([], $this->sent);
    }

    // --- account created ------------------------------------------------------------

    public function testAccountCreatedMailGoesToTheNewUserWithTheLoginLink(): void
    {
        $user = $this->makeUser('welcome', ['ROLE_CLIENT'], $this->company);

        $this->accountCreatedHandler()(new UserAccountCreatedMessage((int) $user->getId()));

        self::assertSame(
            [$user->getEmail() => 'Your Starlinger RECO account has been created'],
            $this->subjectsByRecipient()
        );
        $html = (string) $this->sent[0]->getHtmlBody();
        self::assertStringContainsString('https://shop.example.test/login', $html);
        self::assertStringNotContainsString('not-used-in-tests', $html, 'no password material in the mail');
    }

    public function testAccountCreatedMailIsNotSentToAnAccountThatCannotLogIn(): void
    {
        $finance = $this->makeUser('welcome-finance', ['ROLE_FINANCE'], $this->company);

        $this->accountCreatedHandler()(new UserAccountCreatedMessage((int) $finance->getId()));

        self::assertSame([], $this->sent);
    }

    public function testAccountCreatedMailIsNotSentForAnUnknownUser(): void
    {
        $this->accountCreatedHandler()(new UserAccountCreatedMessage(2147483000));

        self::assertSame([], $this->sent);
    }

    // --- helpers --------------------------------------------------------------------

    private function orderCreatedHandler(string $officeCopies = '', ?\Psr\Log\LoggerInterface $logger = null): OrderCreatedMessageHandler
    {
        $c = self::getContainer();

        return new OrderCreatedMessageHandler(
            $c->get(OrderRepository::class),
            $this->mailer,
            $logger ?? new NullLogger(),
            $c->get(Environment::class),
            $c->get(PriceCalculator::class),
            $c->get(OrderLogService::class),
            $this->em,
            self::ADMIN_INBOX,
            self::SENDER,
            self::APP_URL,
            $officeCopies,
        );
    }

    /** @param Address[] $addresses @return string[] */
    private static function addresses(array $addresses): array
    {
        return array_map(static fn (Address $a): string => $a->getAddress(), $addresses);
    }

    private function statusChangedHandler(): OrderStatusChangedMessageHandler
    {
        $c = self::getContainer();

        return new OrderStatusChangedMessageHandler(
            $c->get(OrderRepository::class),
            $this->mailer,
            $c->get(Environment::class),
            new NullLogger(),
            $c->get(PriceCalculator::class),
            $c->get(OrderLogService::class),
            $this->em,
            self::ADMIN_INBOX,
            self::SENDER,
            self::APP_URL,
        );
    }

    private function trackingHandler(): OrderTrackingChangedMessageHandler
    {
        $c = self::getContainer();

        return new OrderTrackingChangedMessageHandler(
            $c->get(OrderRepository::class),
            $c->get(TrackingEventRepository::class),
            $this->mailer,
            $c->get(Environment::class),
            new NullLogger(),
            self::SENDER,
        );
    }

    private function invitationHandler(): UserInvitedMessageHandler
    {
        $c = self::getContainer();

        return new UserInvitedMessageHandler(
            $c->get(UserInvitationRepository::class),
            $this->mailer,
            new NullLogger(),
            $c->get(Environment::class),
            self::APP_URL,
            self::SENDER,
        );
    }

    private function accountCreatedHandler(): UserAccountCreatedMessageHandler
    {
        $c = self::getContainer();

        return new UserAccountCreatedMessageHandler(
            $c->get(UserRepository::class),
            $this->mailer,
            new NullLogger(),
            $c->get(Environment::class),
            self::APP_URL,
            self::SENDER,
        );
    }

    /** @return array<string, string> recipient address to subject */
    private function sentTo(string $address): \Symfony\Component\Mime\Email
    {
        foreach ($this->sent as $email) {
            if ($email->getTo()[0]->getAddress() === $address) {
                return $email;
            }
        }

        self::fail('No email was sent to ' . $address);
    }

    private function subjectsByRecipient(): array
    {
        $map = [];
        foreach ($this->sent as $email) {
            $map[$email->getTo()[0]->getAddress()] = (string) $email->getSubject();
        }

        return $map;
    }

    private function mailTo(string $address): Email
    {
        foreach ($this->sent as $email) {
            if ($email->getTo()[0]->getAddress() === $address) {
                return $email;
            }
        }

        self::fail('No e-mail was sent to ' . $address);
    }

    /** @return string[] state of each timeline step in the rendered markup, in order */
    private function stepStates(string $html): array
    {
        preg_match_all('/class="timeline-icon (\w+)"/', $html, $matches);

        return $matches[1];
    }

    /** @return list<array<string, mixed>> */
    private function logs(Order $order): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT previous_status, new_status, comment FROM order_log WHERE order_id = :id ORDER BY id',
            ['id' => $order->getId()]
        );
    }

    private function addLog(Order $order, string $from, string $to, string $when): void
    {
        $log = new OrderLog();
        $log->setOrder($order);
        $log->setPreviousStatus($from);
        $log->setNewStatus($to);
        $log->setCreatedAt(new \DateTimeImmutable($when));
        $this->em->persist($log);
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setPassword('not-used-in-tests');
        $user->setRoles($roles);
        $user->setClient($client);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function makeOrder(string $status): Order
    {
        $order = (new Order())->setUser($this->customer);
        $order->setStatus($status);
        $order->setShippingAddress('Mail Street 1, 1010 Vienna');
        $item = (new OrderItem())
            ->setProduct($this->product)
            ->setQuantity(2)
            ->setUnitPrice(40.0)
            ->setSubtotal(80.0);
        $order->addItem($item);
        $order->setTotalAmount(80.0);
        $this->em->persist($order);
        $this->em->persist($item);
        $this->em->flush();

        return $order;
    }

    private function makeInvitation(string $tag): UserInvitation
    {
        $invitation = (new UserInvitation())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Ina')
            ->setLastName('Vited');
        $invitation->generateToken();
        $invitation->setDefaultExpiration(7);
        $invitation->setRoles(['ROLE_CLIENT']);
        $invitation->setClient($this->company);
        $invitation->setCreatedBy($this->customer);
        $this->em->persist($invitation);
        $this->em->flush();

        return $invitation;
    }
}
