<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\ErpCompareLegacyCommand;
use App\Command\ImportProductionDataCommand;
use App\Entity\Client;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Entity\OrderDocument;
use App\Entity\Product;
use App\Entity\User;
use App\Message\OrderConfirmationMailMessage;
use App\Message\OrderStatusChangedMessage;
use App\Message\SendOrderToErpMessage;
use App\MessageHandler\OrderConfirmationMailMessageHandler;
use App\MessageHandler\OrderStatusChangedMessageHandler;
use App\MessageHandler\SendOrderToErpMessageHandler;
use App\Repository\OrderRepository;
use App\Service\DeliveryCostCalculator;
use App\Service\Vat;
use App\Service\Erp\ErpClient;
use App\Service\Erp\ErpOrderPayloadBuilder;
use App\Service\Erp\ErpOrderSender;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Monolog\LogRecord;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Email;

/**
 * ERP middleware handoff (Nov 2026): placed orders go to the middleware in the
 * old webshop's message format, failures retry without ever sending twice,
 * "log" mode sends nothing, and the middleware's callbacks (token-protected)
 * record abas's result and bring in the order confirmation PDF, which moves a
 * new order to "in process" and reaches the customer exactly once. A scheduled
 * check finds the PDF when that callback failed or never came.
 */
final class ErpIntegrationApiTest extends WebTestCase
{
    use OrderPlacementFixtures;

    private const TOKEN = 'test-webhook-token-for-the-test-suite-only';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;

    private Client $company;
    private User $customer;
    private User $otherCustomer;
    private User $admin;
    private Product $product;

    /** @var array<string, list<MockResponse>> "METHOD path" => queued responses */
    private array $responses = [];
    /** @var list<array{method: string, path: string, body: string}> */
    private array $requests = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        self::getContainer()->set(ErpClient::class, new ErpClient(
            new MockHttpClient(fn (string $method, string $url, array $options) => $this->respond($method, $url, $options)),
            'http://middleware.test:5110',
            '/cupo/shp0/oc/{customerID}/{portalRefID}',
        ));

        $this->company = (new Client())->setName('Abas Test GmbH ' . $this->suffix)->setCode('4' . random_int(10000, 99999));
        $this->em->persist($this->company);
        $otherCompany = (new Client())->setName('Other GmbH ' . $this->suffix)->setCode('OT-' . $this->suffix);
        $this->em->persist($otherCompany);

        $this->customer = $this->user('customer', ['ROLE_CLIENT'], $this->company);
        $this->otherCustomer = $this->user('other', ['ROLE_CLIENT'], $otherCompany);
        $this->admin = $this->user('admin', ['ROLE_ADMIN'], null);

        $this->product = (new Product())
            ->setName('PELLETIZING KNIFE ' . $this->suffix)
            ->setSlug('erp-knife-' . $this->suffix)
            ->setPartNo('AZRE-' . $this->suffix)
            ->setWeight('0,016')
            ->setPrice(9.37);
        $this->em->persist($this->product);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->removePlacementFixtures($this->em);
                $conn = $this->em->getConnection();
                $like = ['s' => '%-' . $this->suffix . '@erp-test.example'];
                $orderIds = $conn->fetchFirstColumn('SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s', $like);
                foreach (self::documentFiles($conn, $orderIds) as $file) {
                    @unlink(self::getContainer()->getParameter('kernel.project_dir') . '/var/storage/order-documents/' . $file);
                }
                if ($orderIds) {
                    $ids = implode(',', array_map('intval', $orderIds));
                    $conn->executeStatement("DELETE FROM erp_log WHERE order_id IN ($ids)");
                    $conn->executeStatement("DELETE FROM order_document WHERE order_id IN ($ids)");
                    $conn->executeStatement("DELETE FROM order_log WHERE order_id IN ($ids)");
                    $conn->executeStatement("DELETE FROM order_item WHERE order_ref_id IN ($ids)");
                    $conn->executeStatement("DELETE FROM `order` WHERE id IN ($ids)");
                }
                $conn->executeStatement("DELETE FROM messenger_messages WHERE body LIKE '%SendOrderToErpMessage%' OR body LIKE '%OrderConfirmationMailMessage%'");
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', $like);
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', $like);
                $conn->executeStatement('DELETE FROM delivery_type WHERE name LIKE :s', $like);
                $conn->executeStatement('DELETE FROM client WHERE name LIKE :n', ['n' => '%' . $this->suffix]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testAPlacedOrderIsSentInTheOldWebshopFormat(): void
    {
        $order = $this->placeOrder(3);
        self::assertSame(Order::ERP_PENDING, $order->getErpStatus(), 'Placing the order queues it for abas');

        $this->queue('POST /cupo/shp0', ['error' => false, 'portalRefID' => 'Webshop-lite-Dev-00001']);
        $this->runWorker($order);

        self::assertCount(1, $this->requests);
        $sent = json_decode($this->requests[0]['body'], true);
        self::assertSame([
            'customerID' => $this->company->getCode(),
            'portalRefID' => $order->getOrderNumber(),
            'shopOrderNbr' => $order->getOrderNumber(),
            'orderRefType' => 'Webshop',
            'division' => 'RC',
            'SBShort' => 'LEI',
            'SBMail' => 'service.lei@starlinger.com',
            'TSShort' => '',
            'TSMail' => '',
            'AMShort' => 'JOV',
            'AMMail' => 'service.jov@starlinger.com',
            'userBackLink' => $sent['headData']['userBackLink'],
        ], $sent['headData']);
        self::assertStringEndsWith('/admin/shop-orders/' . $order->getId() . '/edit', $sent['headData']['userBackLink']);
        self::assertSame([[
            'articleNbr' => $this->product->getPartNo(),
            'portArtRefID' => '',
            'pcs' => 3,
            'unit' => '',
            'name' => $this->product->getName(),
            'pos' => 1,
            'price' => '28.11',
            'weight' => 0.016,
        ]], $sent['articlesSelected'], 'Line total net as text, unit weight in kg, no delivery line without a delivery charge');

        $order = $this->reload($order);
        self::assertSame(Order::ERP_SENT, $order->getErpStatus());
        self::assertSame('Webshop-lite-Dev-00001', $order->getErpReference());
        self::assertNotNull($order->getErpSentAt());
        self::assertSame(1, $order->getErpAttempts());
        self::assertSame(1, $this->countLogs($order, 'out', 'send_order'));
    }

    public function testAFailedSendIsRetriedLaterAndAnOrderIsNeverSentTwice(): void
    {
        $order = $this->placeOrder(1);

        $this->responses['POST /cupo/shp0'][] = new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]);
        $this->runWorker($order);

        $order = $this->reload($order);
        self::assertSame(Order::ERP_FAILED, $order->getErpStatus());
        self::assertStringContainsString('HTTP 502', (string) $order->getErpError());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE body LIKE '%SendOrderToErpMessage%' AND available_at > UTC_TIMESTAMP()"
        ), 'The next attempt is queued with a delay');

        $this->queue('POST /cupo/shp0', ['error' => false, 'portalRefID' => 'Webshop-lite-Dev-00002']);
        $this->runWorker($order);
        self::assertSame(Order::ERP_SENT, $this->reload($order)->getErpStatus());
        self::assertSame(2, $this->reload($order)->getErpAttempts());

        // A late duplicate message (or a second worker) finds nothing to send.
        $this->runWorker($order);
        self::assertCount(2, $this->requests, 'Sent exactly once after the failure');
    }

    public function testLogModeBuildsTheMessageButSendsNothing(): void
    {
        $order = $this->placeOrder(2);
        $container = self::getContainer();
        $sender = new ErpOrderSender(
            $container->get(ErpClient::class),
            $container->get(ErpOrderPayloadBuilder::class),
            $container->get(DeliveryCostCalculator::class),
            $this->em,
            new NullLogger(),
            ErpOrderSender::MODE_LOG,
            $container->get(Vat::class),
        );

        self::assertSame(ErpOrderSender::RESULT_LOGGED, $sender->send($this->reload($order)));
        self::assertSame([], $this->requests, 'Nothing reaches the middleware in log mode');
        self::assertSame(Order::ERP_LOGGED, $this->reload($order)->getErpStatus());
        self::assertSame(1, $this->countLogs($order, 'out', 'log_only'));
    }

    public function testAnOrderWithoutAnAbasCustomerNumberIsNotSent(): void
    {
        $noCode = (new Client())->setName('No Code GmbH ' . $this->suffix)->setCode('');
        $this->em->persist($noCode);
        $this->customer->setClient($noCode);
        $this->em->flush();

        $order = $this->placeOrder(1);
        $this->runWorker($order);

        $order = $this->reload($order);
        self::assertSame([], $this->requests);
        self::assertSame(Order::ERP_FAILED, $order->getErpStatus());
        self::assertStringContainsString('no abas customer number', (string) $order->getErpError());

        // A catch-up run finds it again: still not sent, and the problem is logged once.
        $this->runWorker($order);
        self::assertSame([], $this->requests);
        self::assertSame(Order::ERP_FAILED, $this->reload($order)->getErpStatus());
        self::assertSame(1, $this->countLogs($order, 'out', 'send_order'));
    }

    public function testTheDeliveryChargeTravelsAsTheDeliveryTypesArticle(): void
    {
        $deliveryType = (new DeliveryType())->setName('DHL ' . $this->suffix)->setRemoteCode('233');
        $this->em->persist($deliveryType);
        $this->em->flush();
        $deliveryTypeId = $deliveryType->getId();

        $order = $this->reload($this->placeOrder(1));
        $deliveryType = $this->em->find(DeliveryType::class, $deliveryTypeId);
        $order->setDeliveryType($deliveryType);
        $this->em->flush();

        $builder = self::getContainer()->get(ErpOrderPayloadBuilder::class);
        $articles = $builder->build($order, 54.0)['articlesSelected'];
        self::assertSame(
            ['articleNbr' => '233', 'portArtRefID' => '', 'pcs' => 1, 'unit' => '', 'name' => 'Delivery', 'pos' => 1, 'price' => 54.0, 'weight' => 0.0],
            end($articles),
        );
        self::assertSame([], $builder->problems($order, 54.0));

        $deliveryType->setRemoteCode(null);
        self::assertStringContainsString('remote code', implode(' ', $builder->problems($order, 54.0)));
    }

    public function testWebhooksRequireTheSharedToken(): void
    {
        $this->client->request('POST', '/webhook/ping', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(401, $this->httpStatus());
        self::assertSame(['missing_token'], $this->auditReasons(), 'a refused call is on record');

        $this->client->request('POST', '/webhook/ping', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TOKEN' => 'wrong'], '{}');
        self::assertSame(401, $this->httpStatus());
        self::assertSame(['wrong_token'], $this->auditReasons());

        $this->client->request('POST', '/webhook/cupo/shp0', [], [], ['CONTENT_TYPE' => 'application/json'], '{"portalRefID":"x"}');
        self::assertSame(401, $this->httpStatus());

        $this->webhook('/webhook/ping', []);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['error' => false], $this->json());
    }

    public function testTheResultCallbackRecordsAcceptanceAndRejection(): void
    {
        $accepted = $this->sentOrder('Webshop-lite-Dev-00010');
        $result = [
            'portalRefID' => 'Webshop-lite-Dev-00010',
            'ABASRefID' => '(12345678,3,0)',
            'errorCode' => '',
            'type' => 'WebshopOrderResponse',
            'error' => false,
            'errorMsg' => '',
            'shopOrderNbr' => '00012345',
        ];

        $this->webhook('/webhook/cupo/shp0', $result);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['error' => false, 'status' => 'received'], $this->json());
        $this->webhook('/webhook/cupo/shp0', $result);
        self::assertSame(200, $this->httpStatus(), 'A repeated callback is fine');

        $accepted = $this->reload($accepted);
        self::assertSame(Order::ERP_ACCEPTED, $accepted->getErpStatus());
        self::assertSame('(12345678,3,0)', $accepted->getAbasReference());
        self::assertSame(2, $this->countLogs($accepted, 'in', 'result'));

        $rejected = $this->sentOrder('Webshop-lite-Dev-00011');
        $this->webhook('/webhook/cupo/shp0?abasError=true', [
            'portalRefID' => 'Webshop-lite-Dev-00011',
            'ABASRefID' => '',
            'errorCode' => 'E42',
            'error' => true,
            'errorMsg' => "Customer doesn't exist.",
        ]);
        self::assertSame(200, $this->httpStatus());
        $rejected = $this->reload($rejected);
        self::assertSame(Order::ERP_REJECTED, $rejected->getErpStatus());
        self::assertSame("E42 Customer doesn't exist.", $rejected->getErpError());

        $this->webhook('/webhook/cupo/shp0', ['portalRefID' => 'Webshop-lite-Dev-NOPE', 'error' => false]);
        self::assertSame(404, $this->httpStatus());
    }

    public function testCallbacksLeaveOrdersAloneThatWereNeverHandedToAbas(): void
    {
        $pending = $this->placeOrder(1);
        $number = $pending->getOrderNumber();

        $this->webhook('/webhook/cupo/shp0', ['portalRefID' => $number, 'error' => false, 'ABASRefID' => '(1,1,1)']);
        self::assertSame(409, $this->httpStatus(), json_encode($this->json()));
        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => $number, 'error' => false]);
        self::assertSame(409, $this->httpStatus(), json_encode($this->json()));

        $pending = $this->reload($pending);
        self::assertSame(Order::ERP_PENDING, $pending->getErpStatus(), 'an order abas never got is not marked as accepted');
        self::assertNull($pending->getAbasReference());
        self::assertSame([], $this->requests, 'no confirmation was fetched for it');
    }

    public function testCallbackFieldsWithTheWrongTypeOrLengthAreRefused(): void
    {
        $sent = $this->sentOrder('Webshop-lite-Dev-00070');

        foreach ([
            'a number as error flag' => ['portalRefID' => 'Webshop-lite-Dev-00070', 'error' => 1],
            'a capitalised string' => ['portalRefID' => 'Webshop-lite-Dev-00070', 'error' => 'True'],
            'an over-long abas reference' => ['portalRefID' => 'Webshop-lite-Dev-00070', 'error' => false, 'ABASRefID' => str_repeat('9', 101)],
        ] as $label => $payload) {
            $this->webhook('/webhook/cupo/shp0', $payload);
            self::assertSame(422, $this->httpStatus(), $label);
        }
        self::assertSame(Order::ERP_SENT, $this->reload($sent)->getErpStatus());
    }

    public function testALateResultChangesNothingOnAConfirmedOrder(): void
    {
        $confirmed = $this->sentOrder('Webshop-lite-Dev-00071');
        $this->em->getConnection()->executeStatement(
            "UPDATE `order` SET erp_status = 'confirmed', abas_reference = '(7,7,7)' WHERE id = :id",
            ['id' => $confirmed->getId()]
        );

        $this->webhook('/webhook/cupo/shp0', ['portalRefID' => 'Webshop-lite-Dev-00071', 'error' => true, 'errorMsg' => 'Late noise']);

        self::assertSame(200, $this->httpStatus());
        $confirmed = $this->reload($confirmed);
        self::assertSame(Order::ERP_CONFIRMED, $confirmed->getErpStatus());
        self::assertSame('(7,7,7)', $confirmed->getAbasReference());
        self::assertNull($confirmed->getErpError());
    }

    public function testTheOrderConfirmationMovesANewOrderInProcessAndIsStoredOnce(): void
    {
        $order = $this->sentOrder('Webshop-lite-Dev-00020');
        $pdf = "%PDF-1.4\n% abas order confirmation " . $this->suffix;
        $ocPath = sprintf('GET /cupo/shp0/oc/%s/Webshop-lite-Dev-00020', $this->company->getCode());
        $this->responses[$ocPath][] = new MockResponse($pdf, ['http_code' => 200]);
        $this->responses[$ocPath][] = new MockResponse($pdf, ['http_code' => 200]);

        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => 'Webshop-lite-Dev-00020', 'error' => false]);
        self::assertSame(200, $this->httpStatus(), json_encode($this->json()));

        $order = $this->reload($order);
        self::assertSame(Order::STATUS_IN_PROCESS, $order->getStatus());
        self::assertSame(Order::ERP_CONFIRMED, $order->getErpStatus());
        self::assertNotNull($order->getErpConfirmedAt());
        self::assertCount(1, $order->getDocuments());

        // The same confirmation again changes nothing.
        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => 'Webshop-lite-Dev-00020', 'error' => false]);
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, $this->reload($order)->getDocuments());

        // The customer sees and downloads it; another company can't.
        $this->client->request('GET', '/api/v1/orders/' . $order->getId(), [], [], $this->headers($this->customer));
        $documents = $this->json()['documents'] ?? [];
        self::assertCount(1, $documents);
        self::assertSame('order_confirmation', $documents[0]['type']);

        $this->client->request('GET', $documents[0]['url'], [], [], $this->headers($this->customer));
        self::assertSame(200, $this->httpStatus());
        self::assertStringStartsWith('application/pdf', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $download = $this->client->getResponse();
        $cacheControl = (string) $download->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl, 'no cache or browser history may keep it');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);

        $this->client->request('GET', $documents[0]['url'], [], [], $this->headers($this->otherCustomer));
        self::assertContains($this->httpStatus(), [403, 404]);

        // The "in process" status email carries the PDF.
        $mail = $this->captureMail(fn () => self::getContainer()->get(OrderStatusChangedMessageHandler::class)(
            new OrderStatusChangedMessage((int) $order->getId(), Order::STATUS_NEW, Order::STATUS_IN_PROCESS)
        ), (string) $this->customer->getEmail());
        self::assertSame(['Order confirmation ' . $order->getOrderNumber() . '.pdf'], $this->attachmentNames($mail));
    }

    public function testAConfirmationForAnOrderAlreadyInProcessIsEmailedOnItsOwn(): void
    {
        $order = $this->sentOrder('Webshop-lite-Dev-00030');
        $this->em->getConnection()->executeStatement('UPDATE `order` SET status = :s WHERE id = :id', ['s' => Order::STATUS_IN_PROCESS, 'id' => $order->getId()]);
        $this->responses[sprintf('GET /cupo/shp0/oc/%s/Webshop-lite-Dev-00030', $this->company->getCode())][] =
            new MockResponse("%PDF-1.4\n% late confirmation", ['http_code' => 200]);

        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => 'Webshop-lite-Dev-00030', 'error' => false]);
        self::assertSame(200, $this->httpStatus());

        $order = $this->reload($order);
        self::assertSame(Order::STATUS_IN_PROCESS, $order->getStatus());
        $document = $order->getDocuments()->first();
        self::assertInstanceOf(OrderDocument::class, $document);

        $mail = $this->captureMail(fn () => self::getContainer()->get(OrderConfirmationMailMessageHandler::class)(
            new OrderConfirmationMailMessage((int) $order->getId(), (int) $document->getId())
        ), (string) $this->customer->getEmail());
        self::assertStringContainsString('#' . $order->getOrderNumber(), (string) $mail->getSubject());
        self::assertSame(['Order confirmation ' . $order->getOrderNumber() . '.pdf'], $this->attachmentNames($mail));
    }

    public function testAConfirmationWhosePdfCannotBeDownloadedIsReportedAndStoresNothing(): void
    {
        $order = $this->sentOrder('Webshop-lite-Dev-00040');
        $this->responses[sprintf('GET /cupo/shp0/oc/%s/Webshop-lite-Dev-00040', $this->company->getCode())][] =
            new MockResponse('not found', ['http_code' => 404]);

        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => 'Webshop-lite-Dev-00040', 'error' => false]);
        self::assertSame(502, $this->httpStatus());

        $order = $this->reload($order);
        self::assertSame(Order::STATUS_NEW, $order->getStatus());
        self::assertCount(0, $order->getDocuments());
    }

    public function testTheScheduledCheckFindsAConfirmationTheCallbackNeverAnnounced(): void
    {
        $order = $this->sentOrder('Webshop-lite-Dev-00060');
        $pdf = "%PDF-1.4\n% found by the scheduled check " . $this->suffix;
        $ocPath = sprintf('GET /cupo/shp0/oc/%s/Webshop-lite-Dev-00060', $this->company->getCode());

        // Staff have not archived it yet: nothing happens and nothing is logged.
        $this->responses[$ocPath][] = new MockResponse('{"error":true}', ['http_code' => 404]);
        self::assertStringContainsString('not there yet', $this->fetchConfirmations());
        self::assertSame(Order::STATUS_NEW, $this->reload($order)->getStatus());
        self::assertSame(0, $this->countLogs($order, 'out', 'document'));

        // Next run: the PDF is there. Same effect as the callback.
        $this->responses[$ocPath][] = new MockResponse($pdf, ['http_code' => 200]);
        self::assertStringContainsString('stored', $this->fetchConfirmations());
        $order = $this->reload($order);
        self::assertSame(Order::STATUS_IN_PROCESS, $order->getStatus());
        self::assertSame(Order::ERP_CONFIRMED, $order->getErpStatus());
        self::assertCount(1, $order->getDocuments());
        self::assertSame(1, $this->countLogs($order, 'out', 'document'));

        // The order has its confirmation: later runs don't ask the middleware again.
        $asked = count($this->requests);
        $this->fetchConfirmations();
        self::assertCount($asked, $this->requests);

        // The callback arriving late for the same PDF stores and emails nothing more.
        $this->responses[$ocPath][] = new MockResponse($pdf, ['http_code' => 200]);
        $this->webhook('/webhook/cupo/shp0/oc', ['portalRefID' => 'Webshop-lite-Dev-00060', 'error' => false]);
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, $this->reload($order)->getDocuments());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE body LIKE '%OrderConfirmationMailMessage%'"
        ));
    }

    public function testTheScheduledCheckLogsABrokenDownloadOnceAndRetriesOnTheNextRun(): void
    {
        $order = $this->sentOrder('Webshop-lite-Dev-00061');
        $ocPath = sprintf('GET /cupo/shp0/oc/%s/Webshop-lite-Dev-00061', $this->company->getCode());
        $broken = '{"error":true,"err":"ReferenceError: commonCode is not defined"}';

        $this->responses[$ocPath][] = new MockResponse($broken, ['http_code' => 500]);
        self::assertStringContainsString('HTTP 500', $this->fetchConfirmations());
        $this->responses[$ocPath][] = new MockResponse($broken, ['http_code' => 500]);
        $this->fetchConfirmations();

        self::assertSame(Order::STATUS_NEW, $this->reload($order)->getStatus());
        self::assertSame(1, $this->countLogs($order, 'out', 'document'), 'The same failure is logged once, not on every run');

        $this->responses[$ocPath][] = new MockResponse("%PDF-1.4\n% after the fix", ['http_code' => 200]);
        $this->fetchConfirmations();
        self::assertSame(Order::STATUS_IN_PROCESS, $this->reload($order)->getStatus());
    }

    public function testTheScheduledCheckOnlyAsksForOrdersThatAreWaiting(): void
    {
        // Any call to the middleware fails the test (see respond()).
        $this->sentOrder('Webshop-lite-Dev-00062', '-31 days');
        $cancelled = $this->sentOrder('Webshop-lite-Dev-00063');
        $rejected = $this->sentOrder('Webshop-lite-Dev-00064');
        $logged = $this->sentOrder('Webshop-lite-Dev-00065');
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE `order` SET status = :s WHERE id = :id', ['s' => Order::STATUS_CANCELED, 'id' => $cancelled->getId()]);
        $conn->executeStatement('UPDATE `order` SET erp_status = :s WHERE id = :id', ['s' => Order::ERP_REJECTED, 'id' => $rejected->getId()]);
        $conn->executeStatement('UPDATE `order` SET erp_status = :s WHERE id = :id', ['s' => Order::ERP_LOGGED, 'id' => $logged->getId()]);

        self::assertStringContainsString('No order is waiting', $this->fetchConfirmations());

        // An accepted order is listed; a dry run asks nothing.
        $accepted = $this->sentOrder('Webshop-lite-Dev-00066');
        $conn->executeStatement('UPDATE `order` SET erp_status = :s WHERE id = :id', ['s' => Order::ERP_ACCEPTED, 'id' => $accepted->getId()]);
        $output = $this->fetchConfirmations(['--dry-run' => true]);
        self::assertStringContainsString('Webshop-lite-Dev-00066', $output);
        self::assertStringNotContainsString('Webshop-lite-Dev-00062', $output);
        self::assertSame([], $this->requests);
    }

    /**
     * The import gives orders the old shop already sent to abas this state (they arrive
     * with no ERP state, which a click would send a second time). Neither a person, nor
     * the worker, nor the catch-up sends it again, and the confirmation check does not
     * ask the middleware about it, even sent today.
     */
    public function testAnOrderTheOldShopAlreadySentIsNeitherSentAgainNorPolled(): void
    {
        $order = $this->sentOrder('Webshop-lite-Prod-00004');
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET erp_status = :s WHERE id = :id',
            ['s' => ImportProductionDataCommand::ERP_STATUS_OF_SENT_ORDERS, 'id' => $order->getId()]
        );

        $this->client->request('GET', '/api/v1/orders/' . $order->getId() . '/erp', [], [], $this->headers($this->admin));
        self::assertFalse($this->json()['canSend'], 'no "Send to ERP" button');
        $this->client->request('POST', '/api/v1/orders/' . $order->getId() . '/erp/send', [], [], $this->headers($this->admin));
        self::assertSame(409, $this->httpStatus());

        $this->runWorker($order);
        $this->em->clear();
        self::assertNotContains($order->getId(), array_map(
            static fn (Order $waiting): ?int => $waiting->getId(),
            self::getContainer()->get(OrderRepository::class)->findWaitingForErp(20, 50)
        ), 'the catch-up (app:erp:send-pending) does not pick it up');

        self::assertStringContainsString('No order is waiting', $this->fetchConfirmations());
        self::assertSame([], $this->requests, 'the middleware is never called');
        self::assertSame(Order::ERP_CONFIRMED, $this->reload($order)->getErpStatus());
    }

    public function testOnlyStaffChangeOrderStatuses(): void
    {
        $order = $this->placeOrder(1);

        $this->patch($order, ['status' => Order::STATUS_IN_PROCESS], $this->customer);
        self::assertSame(403, $this->httpStatus());
        $this->patch($order, ['status' => Order::STATUS_CANCELED], $this->customer);
        self::assertSame(403, $this->httpStatus());
        self::assertSame(Order::STATUS_NEW, $this->reload($order)->getStatus());

        $this->patch($order, ['status' => Order::STATUS_IN_PROCESS], $this->admin);
        self::assertSame(200, $this->httpStatus(), json_encode($this->json()));
        self::assertSame(Order::STATUS_IN_PROCESS, $this->reload($order)->getStatus());
    }

    public function testAdminsSeeTheErpStateAndCanSendByHand(): void
    {
        $order = $this->placeOrder(2);

        $this->client->request('GET', '/api/v1/orders/' . $order->getId() . '/erp', [], [], $this->headers($this->customer));
        self::assertSame(403, $this->httpStatus());

        $this->client->request('GET', '/api/v1/orders/' . $order->getId() . '/erp', [], [], $this->headers($this->admin));
        self::assertSame(200, $this->httpStatus());
        $erp = $this->json();
        self::assertSame('on', $erp['mode']);
        self::assertSame(Order::ERP_PENDING, $erp['status']);
        self::assertSame([], $erp['problems']);
        self::assertSame($order->getOrderNumber(), $erp['payload']['headData']['shopOrderNbr']);
        self::assertTrue($erp['canSend']);

        $this->queue('POST /cupo/shp0', ['error' => false, 'portalRefID' => 'Webshop-lite-Dev-00050']);
        $this->client->request('POST', '/api/v1/orders/' . $order->getId() . '/erp/send', [], [], $this->headers($this->admin));
        self::assertSame(200, $this->httpStatus(), json_encode($this->json()));
        self::assertSame('sent', $this->json()['result']);
        self::assertSame('Webshop-lite-Dev-00050', $this->json()['erpReference']);
        self::assertNotEmpty($this->json()['logs']);

        $audit = array_values(array_filter(
            self::getContainer()->get('monolog.handler.audit_test')->getRecords(),
            static fn (LogRecord $record): bool => $record->message === 'erp.order_sent_manually'
        ));
        self::assertCount(1, $audit, 'who pressed "Send to ERP" is on record');
        self::assertSame($this->admin->getId(), $audit[0]->context['actor']['id']);
        self::assertSame([$order->getId(), 'sent'], [$audit[0]->context['order_id'], $audit[0]->context['result']]);

        $this->client->request('POST', '/api/v1/orders/' . $order->getId() . '/erp/send', [], [], $this->headers($this->admin));
        self::assertSame(409, $this->httpStatus(), 'An order abas already has is not sent again');
        self::assertCount(1, $this->requests);
    }

    public function testAnOrderStuckInSendingCanBeSentAgainOnceItsClaimIsStale(): void
    {
        $order = $this->placeOrder(1);
        $url = '/api/v1/orders/' . $order->getId() . '/erp';

        // A send in progress (claimed a moment ago) is not taken over.
        $this->em->getConnection()->executeStatement(
            "UPDATE `order` SET erp_status = 'sending', erp_claimed_at = UTC_TIMESTAMP() WHERE id = :id",
            ['id' => $order->getId()]
        );
        $this->client->request('GET', $url, [], [], $this->headers($this->admin));
        self::assertFalse($this->json()['canSend']);
        $this->client->request('POST', $url . '/send', [], [], $this->headers($this->admin));
        self::assertSame(409, $this->httpStatus());
        self::assertSame([], $this->requests);

        // Hanging for longer than a send can take (or from before the claim time existed).
        // The application writes its times in UTC (PHP's zone), not in MySQL's NOW() zone.
        foreach (['DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 MINUTE)', 'NULL'] as $i => $claimedAt) {
            $this->em->getConnection()->executeStatement(
                "UPDATE `order` SET erp_status = 'sending', erp_claimed_at = $claimedAt WHERE id = :id",
                ['id' => $order->getId()]
            );
            $this->client->request('GET', $url, [], [], $this->headers($this->admin));
            self::assertTrue($this->json()['canSend'], $claimedAt);
            self::assertTrue($this->json()['outcomeUnknown'], 'the card tells the admin to check abas first');

            $this->queue('POST /cupo/shp0', ['error' => false, 'portalRefID' => 'Webshop-lite-Dev-0008' . $i]);
            $this->client->request('POST', $url . '/send', [], [], $this->headers($this->admin));
            self::assertSame(200, $this->httpStatus(), json_encode($this->json()));
            self::assertSame('sent', $this->json()['result']);
        }
        self::assertCount(2, $this->requests);
    }

    public function testOrdersThatDoNotReachAbasAreReportedToTheOrderDesk(): void
    {
        $desk = (string) ($_SERVER['ORDER_ADMIN_EMAIL'] ?? $_ENV['ORDER_ADMIN_EMAIL'] ?? '');
        self::assertNotSame('', $desk);

        // No abas customer number: the message cannot be built.
        $noCode = (new Client())->setName('No Code GmbH ' . $this->suffix)->setCode('');
        $this->em->persist($noCode);
        $this->customer->setClient($noCode);
        $this->em->flush();
        $invalid = $this->placeOrder(1);

        $mail = $this->captureMail(fn () => $this->runWorker($invalid), $desk);
        self::assertStringContainsString($invalid->getOrderNumber(), (string) $mail->getSubject());
        self::assertStringContainsString('cannot be turned into a valid message', (string) $mail->getTextBody());
        self::assertStringContainsString('/admin/shop-orders/' . $invalid->getId() . '/edit', (string) $mail->getTextBody());

        // abas rejects an order.
        $rejected = $this->sentOrder('Webshop-lite-Dev-00061');
        $mail = $this->captureMail(fn () => $this->webhook('/webhook/cupo/shp0?abasError=true', [
            'portalRefID' => 'Webshop-lite-Dev-00061',
            'ABASRefID' => '',
            'errorCode' => 'E42',
            'error' => true,
            'errorMsg' => "Customer doesn't exist.",
        ]), $desk);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString($rejected->getOrderNumber(), (string) $mail->getSubject());
        self::assertStringContainsString('abas rejected it', (string) $mail->getTextBody());
        self::assertStringContainsString("E42 Customer doesn't exist.", (string) $mail->getTextBody());
    }

    public function testAdminsListTheOrdersThatNeedAPersonAndCustomersSeeNoAbasState(): void
    {
        $failed = $this->placeOrder(1);
        $this->responses['POST /cupo/shp0'][] = new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]);
        $this->runWorker($failed);
        $sent = $this->sentOrder('Webshop-lite-Dev-00062');

        $this->client->request('GET', '/api/v1/orders?erpAttention=1&itemsPerPage=100&order[id]=desc', [], [], $this->headers($this->admin));
        self::assertSame(200, $this->httpStatus(), json_encode($this->json()));
        $rows = array_column($this->json()['member'], null, 'id');
        self::assertSame(Order::ERP_FAILED, $rows[$failed->getId()]['erpStatus'] ?? null);
        self::assertSame(1, $rows[$failed->getId()]['erpAttempts'] ?? null);
        self::assertArrayNotHasKey($sent->getId(), $rows, 'a sent order needs nobody');

        $this->client->request('GET', '/api/v1/orders?erpAttention=1&itemsPerPage=100', [], [], $this->headers($this->customer));
        self::assertSame(200, $this->httpStatus());
        $rows = array_column($this->json()['member'], null, 'id');
        self::assertArrayHasKey($sent->getId(), $rows, 'the parameter does nothing for customers');
        foreach ($rows as $row) {
            self::assertArrayNotHasKey('erpStatus', $row);
            self::assertArrayNotHasKey('erpAttempts', $row);
        }
    }

    public function testTheLegacyComparisonSpotsEveryDifference(): void
    {
        $legacy = ['headData' => ['customerID' => '409332', 'shopOrderNbr' => '4000061', 'division' => 'RC'], 'articlesSelected' => [
            ['articleNbr' => 'AZRE-02711', 'pcs' => 100, 'name' => 'PELLETIZING KNIFE', 'price' => '937.00', 'weight' => 0.016],
            ['articleNbr' => '233', 'pcs' => 1, 'name' => 'Delivery', 'price' => 54, 'weight' => 0],
        ]];
        self::assertSame([], ErpCompareLegacyCommand::differences($legacy, $legacy));

        $ours = $legacy;
        $ours['headData']['division'] = 'TX';
        $ours['articlesSelected'][0]['price'] = '936.00';
        $ours['articlesSelected'][1]['price'] = 54.0;
        self::assertSame(['division: RC -> TX', 'AZRE-02711 price: 937.00 -> 936.00'], ErpCompareLegacyCommand::differences($legacy, $ours));
    }

    // ------------------------------------------------------------------

    private function user(string $name, array $roles, ?Client $company): User
    {
        $user = (new User())->setEmail($name . '-' . $this->suffix . '@erp-test.example')->setFirstName('Test')->setLastName(ucfirst($name));
        $user->setPassword('not-used');
        $user->setRoles($roles);
        if ($company) {
            $user->setClient($company);
        }
        $this->em->persist($user);

        return $user;
    }

    /** @return list<string> reasons of the webhook.rejected records of the last request */
    private function auditReasons(): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): string => (string) $record->context['reason'],
            array_filter(
                self::getContainer()->get('monolog.handler.audit_test')->getRecords(),
                static fn (LogRecord $record): bool => $record->message === 'webhook.rejected'
            )
        ));
    }

    private function placeOrder(int $quantity): Order
    {
        // A delivery address without a country: no delivery charge, no delivery line.
        $this->client->request('POST', '/api/v1/orders', [], [], $this->headers($this->customer, 'application/ld+json'), json_encode([
            'isDraft' => false,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => $quantity]],
        ] + $this->placement($this->em, $this->customer->getClient()), JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->httpStatus(), json_encode($this->json()));

        return $this->reload($this->em->find(Order::class, $this->json()['id']));
    }

    /** A placed order the middleware already accepted into its queue. */
    private function sentOrder(string $reference, string $sentAt = 'now'): Order
    {
        $order = $this->placeOrder(1);
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET erp_status = :s, erp_reference = :r, erp_sent_at = :at WHERE id = :id',
            ['s' => Order::ERP_SENT, 'r' => $reference, 'at' => (new \DateTime($sentAt))->format('Y-m-d H:i:s'), 'id' => $order->getId()],
        );

        return $this->reload($order);
    }

    /** Runs the scheduled check (app:erp:fetch-confirmations) and returns what it printed. */
    private function fetchConfirmations(array $input = []): string
    {
        $this->em->clear();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:erp:fetch-confirmations'));
        $tester->execute($input);

        return $tester->getDisplay();
    }

    private function runWorker(Order $order): void
    {
        self::getContainer()->get(SendOrderToErpMessageHandler::class)(new SendOrderToErpMessage((int) $order->getId()));
    }

    private function reload(Order $order): Order
    {
        $this->em->clear();

        return $this->em->find(Order::class, $order->getId());
    }

    private function patch(Order $order, array $payload, User $as): void
    {
        $this->client->request('PATCH', '/api/v1/orders/' . $order->getId(), [], [], $this->headers($as, 'application/merge-patch+json'), json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function webhook(string $path, array $payload): void
    {
        $this->client->request('POST', $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TOKEN' => self::TOKEN,
        ], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function headers(User $user, ?string $contentType = null): array
    {
        $headers = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
        // Without a body no content type, like a browser's call (the test client would add a form type).
        $headers['CONTENT_TYPE'] = $contentType ?? '';

        return $headers;
    }

    private function queue(string $key, array $body, int $status = 200): void
    {
        $this->responses[$key][] = new MockResponse(json_encode($body), ['http_code' => $status]);
    }

    private function respond(string $method, string $url, array $options): MockResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => (string) ($options['body'] ?? '')];
        $key = $method . ' ' . $path;
        if (empty($this->responses[$key])) {
            self::fail('Unexpected middleware call: ' . $key);
        }

        return array_shift($this->responses[$key]);
    }

    private function captureMail(callable $send, string $recipient): Email
    {
        $send();
        foreach ($this->getMailerMessages() as $message) {
            if ($message instanceof Email && $message->getTo()[0]?->getAddress() === $recipient) {
                return $message;
            }
        }
        self::fail('No email to ' . $recipient);
    }

    /** @return list<string> */
    private function attachmentNames(Email $mail): array
    {
        return array_values(array_map(fn ($part) => (string) $part->getFilename(), $mail->getAttachments()));
    }

    private function countLogs(Order $order, string $direction, string $kind): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM erp_log WHERE order_id = :id AND direction = :d AND kind = :k',
            ['id' => $order->getId(), 'd' => $direction, 'k' => $kind],
        );
    }

    /** @return list<string> */
    private static function documentFiles(\Doctrine\DBAL\Connection $conn, array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }

        return $conn->fetchFirstColumn('SELECT file_name FROM order_document WHERE order_id IN (' . implode(',', array_map('intval', $orderIds)) . ')');
    }

    private function json(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($body) ? $body : [];
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }
}
