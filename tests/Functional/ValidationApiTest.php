<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\SupportTicket;
use App\Entity\TaxType;
use App\Entity\User;
use App\Entity\UserInvitation;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Input validation of the write operations: every invalid payload is answered with a
 * client error (400 or 422, with the violation on the expected property) and never
 * with a 500, and nothing is stored.
 *
 * The cases live in one data provider. Placeholders in URLs and payloads
 * ({client}, {product}, {sfx}, {x:300}, ...) are replaced with the fixtures of the
 * running test. Fixtures carry a unique per-run suffix and are deleted in tearDown,
 * together with any row an unexpectedly accepted payload created.
 */
final class ValidationApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    /** @var array<string, int|string> placeholder name => id */
    private array $ids = [];
    /** @var list<array{class-string, int|string}> rows created by requests */
    private array $created = [];
    /** @var array<string, User> */
    private array $users = [];
    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        // Other test processes share the database: retry when their cleanup locks collide.
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->createFixtures();

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 3) {
                    throw $e;
                }
                self::getContainer()->get('doctrine')->resetManager();
                $this->em = self::getContainer()->get('doctrine')->getManager();
                $this->users = [];
            }
        }
    }

    private function createFixtures(): void
    {
        $company = (new Client())->setName('Validation ' . $this->suffix)->setCode('VL-' . $this->suffix);
        $this->em->persist($company);

        $this->users['admin'] = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->users['customer'] = $this->makeUser('customer', ['ROLE_CLIENT'], $company);
        $this->users['clientAdmin'] = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $company);

        $product = (new Product())
            ->setName('Validation Product ' . $this->suffix)
            ->setSlug('validation-product-' . $this->suffix)
            ->setPartNo('VL-' . $this->suffix)
            ->setPrice(100.0);
        $this->em->persist($product);

        $taxType = (new TaxType())->setName('VL Tax ' . $this->suffix)->setPercent('20.00');
        $this->em->persist($taxType);

        $deliveryType = (new DeliveryType())->setName('VL Delivery ' . $this->suffix);
        $this->em->persist($deliveryType);

        $address = (new Address())
            ->setClient($company)
            ->setStreet('VL Street ' . $this->suffix)
            ->setCity('Weissenbach')
            ->setPostalCode('1000')
            ->setIsDelivery(true)
            ->setIsBilling(false);
        $this->em->persist($address);

        $order = (new Order())
            ->setUser($this->users['customer'])
            ->setStatus(Order::STATUS_NEW)
            ->setIsDraft(false)
            ->setCreatedAt(new \DateTime())
            ->setUpdatedAt(new \DateTime());
        $item = (new OrderItem())->setProduct($product)->setQuantity(1)->setUnitPrice(100.0);
        $order->addItem($item);
        $this->em->persist($order);

        $draft = (new Order())
            ->setUser($this->users['customer'])
            ->setIsDraft(true)
            ->setCreatedAt(new \DateTime())
            ->setUpdatedAt(new \DateTime());
        $this->em->persist($draft);

        $ticket = (new SupportTicket())
            ->setSubject('VL Ticket ' . $this->suffix)
            ->setMessage('A message that is long enough.')
            ->setUser($this->users['customer']);
        $this->em->persist($ticket);

        $this->em->flush();

        $this->userIds = array_values(array_map(static fn (User $u) => (int) $u->getId(), $this->users));
        $this->ids = [
            'client' => $company->getId(),
            'product' => $product->getId(),
            'taxType' => $taxType->getId(),
            'deliveryType' => $deliveryType->getId(),
            'address' => $address->getId(),
            'order' => $order->getId(),
            'orderItem' => $item->getId(),
            'draft' => $draft->getId(),
            'ticket' => $ticket->getId(),
            'customer' => $this->users['customer']->getId(),
            'missing' => 2147483000,
        ];
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                // A request that failed in the database closes the EntityManager.
                if (!$this->em->isOpen()) {
                    self::getContainer()->get('doctrine')->resetManager();
                    $this->em = self::getContainer()->get('doctrine')->getManager();
                }
                $this->em->clear();
                $like = '%' . $this->suffix . '%';

                foreach (array_reverse($this->created) as [$class, $id]) {
                    $this->deleteRow($class, $id);
                }

                $this->purge('DELETE FROM messenger_messages WHERE body LIKE :s', ['s' => $like]);

                // By id: a request may have changed the e-mail or code of a fixture.
                $users = implode(',', array_map('intval', $this->userIds)) ?: '0';
                $company = (int) ($this->ids['client'] ?? 0);
                $orders = "SELECT id FROM (SELECT id FROM `order` WHERE user_id IN ({$users})) o";
                $this->purge("DELETE FROM order_item WHERE order_ref_id IN ({$orders})");
                $this->purge("DELETE FROM order_log WHERE order_id IN ({$orders}) OR changed_by_id IN ({$users})");
                $this->purge("DELETE FROM documentation_revision WHERE edited_by_id IN ({$users})");
                $this->purge("DELETE FROM `order` WHERE user_id IN ({$users})");
                $this->purge("DELETE FROM support_ticket WHERE user_id IN ({$users})");
                // Queued invitation mails name the invitation id only.
                $invitationIds = $this->em->getConnection()->fetchFirstColumn(
                    "SELECT id FROM user_invitation WHERE created_by_id IN ({$users}) OR email LIKE :s",
                    ['s' => $like]
                );
                foreach ($invitationIds as $invitationId) {
                    $this->purge(
                        'DELETE FROM messenger_messages WHERE body LIKE :id',
                        ['id' => '%UserInvitedMessage%invitationId_";i:' . (int) $invitationId . ';%']
                    );
                }
                $this->purge("DELETE FROM user_invitation WHERE created_by_id IN ({$users}) OR email LIKE :s", ['s' => $like]);
                $this->purge("DELETE FROM address WHERE client_id = {$company}");
                $this->purge("DELETE FROM client_product_price WHERE client_id = {$company}");
                $this->purge("DELETE FROM user WHERE id IN ({$users})");
                $this->purge('DELETE FROM product WHERE id = :id', ['id' => $this->ids['product'] ?? 0]);
                $this->purge('DELETE FROM delivery_type WHERE id = :id', ['id' => $this->ids['deliveryType'] ?? 0]);
                $this->purge('DELETE FROM tax_type WHERE id = :id', ['id' => $this->ids['taxType'] ?? 0]);
                $this->purge("DELETE FROM client WHERE id = {$company}");
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @param list<int>   $expected allowed status codes
     * @param string|null $path     property the violation must be reported on (422 only)
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadIsRejected(string $as, string $method, string $url, mixed $payload, array $expected, ?string $path = null): void
    {
        $response = $this->request($method, $this->fill($url), $this->users[$as], $this->fill($payload));

        $paths = array_column($response['body']['violations'] ?? [], 'propertyPath');
        $statusOk = in_array($response['status'], $expected, true);
        $pathOk = $path === null || $response['status'] !== 422 || in_array($path, $paths, true);

        self::assertTrue($statusOk, sprintf(
            '%s %s answered %d, expected %s: %s',
            $method,
            $url,
            $response['status'],
            implode(' or ', $expected),
            substr((string) json_encode($response['body']), 0, 600)
        ));
        self::assertTrue($pathOk, sprintf('expected a violation on "%s", got: %s', $path, (string) json_encode($response['body']['violations'] ?? null)));
    }

    /** @return iterable<string, array{0:string, 1:string, 2:string, 3:mixed, 4:list<int>, 5?:string|null}> */
    public static function invalidPayloads(): iterable
    {
        $invalid = [422];
        $badInput = [400, 422];
        $long = '{x:300}';

        // --- clients ---------------------------------------------------------------
        $clientBase = ['name' => 'VL New {sfx}', 'code' => 'VLN-{sfx}'];
        yield 'client: name missing' => ['admin', 'POST', '/api/v1/clients', ['code' => 'VLN-{sfx}'], $invalid, 'name'];
        yield 'client: name blank' => ['admin', 'POST', '/api/v1/clients', ['name' => ''] + $clientBase, $invalid, 'name'];
        yield 'client: code missing' => ['admin', 'POST', '/api/v1/clients', ['name' => 'VL New {sfx}'], $invalid, 'code'];
        yield 'client: code too short' => ['admin', 'POST', '/api/v1/clients', ['code' => 'V'] + $clientBase, $invalid, 'code'];
        yield 'client: code too long' => ['admin', 'POST', '/api/v1/clients', ['code' => '{sfx}{x:60}'] + $clientBase, $invalid, 'code'];
        yield 'client: code already used' => ['admin', 'POST', '/api/v1/clients', ['code' => 'VL-{sfx}'] + $clientBase, $invalid, 'code'];
        yield 'client: invalid email' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['email' => 'not-an-email'], $invalid, 'email'];
        yield 'client: invalid other email' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['otherEmail' => 'a@@b'], $invalid, 'otherEmail'];
        yield 'client: negative user limit' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['maxActiveUsers' => -1], $invalid, 'maxActiveUsers'];
        yield 'client: user limit is a string' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['maxActiveUsers' => 'many'], $badInput, 'maxActiveUsers'];
        yield 'client: name is a number' => ['admin', 'POST', '/api/v1/clients', ['name' => 12345] + $clientBase, $badInput, 'name'];
        yield 'client: name too long' => ['admin', 'POST', '/api/v1/clients', ['name' => 'VL {sfx} ' . $long] + $clientBase, $invalid, 'name'];
        yield 'client: phone number too long' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['phoneNumber' => '{d:40}'], $invalid, 'phoneNumber'];
        yield 'client: non-numeric purchase limit' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['purchaseLimit' => 'plenty'], $invalid, 'purchaseLimit'];
        yield 'client: negative purchase limit' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['purchaseLimit' => '-50.00'], $invalid, 'purchaseLimit'];
        yield 'client: isActive is a string' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['isActive' => 'yes'], $badInput, 'isActive'];
        yield 'client: unknown managed client' => ['admin', 'POST', '/api/v1/clients', $clientBase + ['managedClients' => ['/api/v1/clients/{missing}']], $badInput];
        yield 'client patch: blank name' => ['admin', 'PATCH', '/api/v1/clients/{client}', ['name' => ''], $invalid, 'name'];
        yield 'client patch: invalid email' => ['admin', 'PATCH', '/api/v1/clients/{client}', ['email' => 'nope'], $invalid, 'email'];

        // --- users -----------------------------------------------------------------
        $userBase = [
            'email' => 'new-{sfx}@example.test',
            'plainPassword' => 'Correct-Horse-9',
            'firstName' => 'New',
            'lastName' => 'User',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/{client}',
        ];
        yield 'user: email missing' => ['admin', 'POST', '/api/v1/users', array_diff_key($userBase, ['email' => 1]), $invalid, 'email'];
        yield 'user: invalid email' => ['admin', 'POST', '/api/v1/users', ['email' => 'new-{sfx}-at-example'] + $userBase, $invalid, 'email'];
        yield 'user: email already used' => ['admin', 'POST', '/api/v1/users', ['email' => 'customer-{sfx}@example.test'] + $userBase, $invalid, 'email'];
        yield 'user: email too long' => ['admin', 'POST', '/api/v1/users', ['email' => '{x:200}-{sfx}@example.test'] + $userBase, $invalid, 'email'];
        yield 'user: password missing' => ['admin', 'POST', '/api/v1/users', array_diff_key($userBase, ['plainPassword' => 1]), $invalid, 'plainPassword'];
        yield 'user: password too long' => ['admin', 'POST', '/api/v1/users', ['plainPassword' => 'Aa1{x:120}'] + $userBase, $invalid, 'plainPassword'];
        yield 'user: first name missing' => ['admin', 'POST', '/api/v1/users', array_diff_key($userBase, ['firstName' => 1]), $invalid, 'firstName'];
        yield 'user: first name too short' => ['admin', 'POST', '/api/v1/users', ['firstName' => 'N'] + $userBase, $invalid, 'firstName'];
        yield 'user: last name too long' => ['admin', 'POST', '/api/v1/users', ['lastName' => '{x:101}'] + $userBase, $invalid, 'lastName'];
        yield 'user: phone number too long' => ['admin', 'POST', '/api/v1/users', $userBase + ['phoneNumber' => '{d:30}'], $invalid, 'phoneNumber'];
        yield 'user: username too long' => ['admin', 'POST', '/api/v1/users', $userBase + ['username' => '{x:200}{sfx}'], $invalid, 'username'];
        yield 'user: roles is a string' => ['admin', 'POST', '/api/v1/users', ['roles' => 'ROLE_CLIENT'] + $userBase, $badInput, 'roles'];
        yield 'user: unknown role' => ['admin', 'POST', '/api/v1/users', ['roles' => ['ROLE_SUPERHERO']] + $userBase, $invalid, 'roles'];
        yield 'user: unknown client' => ['admin', 'POST', '/api/v1/users', ['client' => '/api/v1/clients/{missing}'] + $userBase, $badInput];
        yield 'user: client is not an IRI' => ['admin', 'POST', '/api/v1/users', ['client' => 'the first one'] + $userBase, $badInput];
        yield 'user: client IRI of another resource' => ['admin', 'POST', '/api/v1/users', ['client' => '/api/v1/products/{product}'] + $userBase, $badInput];
        yield 'user patch: invalid email' => ['admin', 'PATCH', '/api/v1/users/{customer}', ['email' => 'broken'], $invalid, 'email'];
        yield 'user patch: first name too short' => ['admin', 'PATCH', '/api/v1/users/{customer}', ['firstName' => 'X'], $invalid, 'firstName'];
        yield 'user patch: isActive is a string' => ['admin', 'PATCH', '/api/v1/users/{customer}', ['isActive' => 'no'], $badInput, 'isActive'];

        // --- invitations -----------------------------------------------------------
        $invitationBase = ['email' => 'invite-{sfx}@example.test', 'firstName' => 'Invited', 'lastName' => 'Person', 'roles' => ['ROLE_CLIENT']];
        yield 'invitation: email missing' => ['clientAdmin', 'POST', '/api/v1/user_invitations', array_diff_key($invitationBase, ['email' => 1]), $invalid, 'email'];
        yield 'invitation: invalid email' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['email' => 'invite-{sfx}'] + $invitationBase, $invalid, 'email'];
        yield 'invitation: email too long' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['email' => '{x:200}-{sfx}@example.test'] + $invitationBase, $invalid, 'email'];
        yield 'invitation: first name too short' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['firstName' => 'I'] + $invitationBase, $invalid, 'firstName'];
        yield 'invitation: last name missing' => ['clientAdmin', 'POST', '/api/v1/user_invitations', array_diff_key($invitationBase, ['lastName' => 1]), $invalid, 'lastName'];
        yield 'invitation: last name too long' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['lastName' => '{x:101}'] + $invitationBase, $invalid, 'lastName'];
        yield 'invitation: roles is a string' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['roles' => 'ROLE_CLIENT'] + $invitationBase, $badInput, 'roles'];
        yield 'invitation: unknown role' => ['admin', 'POST', '/api/v1/user_invitations', ['roles' => ['ROLE_SUPERHERO']] + $invitationBase, $badInput, 'roles'];
        yield 'invitation: existing account' => ['clientAdmin', 'POST', '/api/v1/user_invitations', ['email' => 'customer-{sfx}@example.test'] + $invitationBase, $badInput];

        // --- addresses -------------------------------------------------------------
        $addressBase = ['street' => 'VL New Street {sfx}', 'city' => 'Vienna', 'postalCode' => '1010', 'isDelivery' => true, 'isBilling' => false];
        yield 'address: street missing' => ['customer', 'POST', '/api/v1/addresses', array_diff_key($addressBase, ['street' => 1]), $invalid, 'street'];
        yield 'address: city blank' => ['customer', 'POST', '/api/v1/addresses', ['city' => ''] + $addressBase, $invalid, 'city'];
        yield 'address: invalid email' => ['customer', 'POST', '/api/v1/addresses', $addressBase + ['email' => 'nobody'], $invalid, 'email'];
        yield 'address: street too long' => ['customer', 'POST', '/api/v1/addresses', ['street' => 'VL {sfx} ' . $long] + $addressBase, $invalid, 'street'];
        yield 'address: phone too long' => ['customer', 'POST', '/api/v1/addresses', $addressBase + ['phone' => '{d:80}'], $invalid, 'phone'];
        yield 'address: postal code too long' => ['customer', 'POST', '/api/v1/addresses', ['postalCode' => '{d:300}'] + $addressBase, $invalid, 'postalCode'];
        yield 'address: isDelivery is a string' => ['customer', 'POST', '/api/v1/addresses', ['isDelivery' => 'yes'] + $addressBase, $badInput, 'isDelivery'];
        yield 'address: unknown country' => ['customer', 'POST', '/api/v1/addresses', $addressBase + ['country' => '/api/v1/countries/{missing}'], $badInput];
        yield 'address: unknown client' => ['admin', 'POST', '/api/v1/addresses', $addressBase + ['client' => '/api/v1/clients/{missing}'], $badInput];
        yield 'address: admin without a client' => ['admin', 'POST', '/api/v1/addresses', $addressBase, $badInput, 'client'];
        yield 'address patch: blank street' => ['customer', 'PATCH', '/api/v1/addresses/{address}', ['street' => ''], $invalid, 'street'];
        yield 'client address: street missing' => ['admin', 'POST', '/api/v1/clients/{client}/addresses', ['city' => 'Vienna'], $invalid, 'street'];

        // --- orders ----------------------------------------------------------------
        $orderBase = ['isDraft' => true, 'items' => [['product' => '/api/v1/products/{product}', 'quantity' => 1]]];
        $withItem = static fn (array $item): array => ['isDraft' => true, 'items' => [$item]];
        yield 'order: negative quantity' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{product}', 'quantity' => -3]), $badInput];
        yield 'order: negative quantity on submit' => ['customer', 'POST', '/api/v1/orders', ['isDraft' => false, 'items' => [['product' => '/api/v1/products/{product}', 'quantity' => -3]]], $badInput];
        yield 'order: zero quantity' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{product}', 'quantity' => 0]), $badInput];
        yield 'order: quantity is a string' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{product}', 'quantity' => 'two']), $badInput];
        yield 'order: fractional quantity' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{product}', 'quantity' => 1.5]), $badInput];
        yield 'order: huge quantity' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{product}', 'quantity' => 99999999999]), $badInput];
        yield 'order: unknown product' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => '/api/v1/products/{missing}', 'quantity' => 1]), $badInput];
        yield 'order: item without product' => ['customer', 'POST', '/api/v1/orders', $withItem(['quantity' => 1]), $badInput];
        yield 'order: product is not an IRI' => ['customer', 'POST', '/api/v1/orders', $withItem(['product' => 'first', 'quantity' => 1]), $badInput];
        yield 'order: items is a string' => ['customer', 'POST', '/api/v1/orders', ['isDraft' => true, 'items' => 'everything'], $badInput];
        yield 'order: customer reference too long' => ['customer', 'POST', '/api/v1/orders', $orderBase + ['customerReference' => '{x:101}'], $invalid, 'customerReference'];
        yield 'order: shipping address too long' => ['customer', 'POST', '/api/v1/orders', $orderBase + ['shippingAddress' => $long], $invalid, 'shippingAddress'];
        yield 'order: isDraft is a string' => ['customer', 'POST', '/api/v1/orders', ['isDraft' => 'maybe'] + $orderBase, $badInput];
        yield 'order: unknown payment type' => ['customer', 'POST', '/api/v1/orders', $orderBase + ['paymentType' => '/api/v1/payment_types/{missing}'], $badInput];
        yield 'order: unknown delivery type' => ['customer', 'POST', '/api/v1/orders', $orderBase + ['deliveryType' => '/api/v1/delivery_types/{missing}'], $badInput];
        yield 'order: unknown on-behalf-of client' => ['admin', 'POST', '/api/v1/orders', $orderBase + ['onBehalfOfClient' => '/api/v1/clients/{missing}'], $badInput];
        yield 'order patch: customer reference too long' => ['customer', 'PATCH', '/api/v1/orders/{draft}', ['customerReference' => '{x:101}'], $invalid, 'customerReference'];
        yield 'order patch: invalid status' => ['admin', 'PATCH', '/api/v1/orders/{order}', ['status' => 'teleported'], $badInput];
        yield 'order patch: tracking number too long' => ['admin', 'PATCH', '/api/v1/orders/{order}', ['trackingNumber' => $long], $invalid, 'trackingNumber'];
        yield 'order patch: tracking carrier too long' => ['admin', 'PATCH', '/api/v1/orders/{order}', ['trackingCarrier' => $long], $invalid, 'trackingCarrier'];
        yield 'order patch: cancel without reason' => ['admin', 'PATCH', '/api/v1/orders/{order}', ['status' => 'canceled'], $badInput];
        yield 'checkout: empty body' => ['customer', 'POST', '/api/v1/orders/checkout', [], $badInput];
        yield 'checkout: items is a string' => ['customer', 'POST', '/api/v1/orders/checkout', ['items' => 'all'], $badInput];
        yield 'checkout: negative quantity' => ['customer', 'POST', '/api/v1/orders/checkout', ['items' => [['product' => '/api/v1/products/{product}', 'productId' => '{product}', 'quantity' => -1]]], $badInput];

        // --- tracking events ---------------------------------------------------------
        $trackingBase = ['orderRef' => '/api/v1/orders/{order}', 'status' => 'in_transit', 'source' => 'manual', 'occurredAt' => '2026-01-05T10:00:00+00:00', 'description' => 'VL {sfx}'];
        yield 'tracking event: order missing' => ['admin', 'POST', '/api/v1/tracking_events', array_diff_key($trackingBase, ['orderRef' => 1]), $invalid, 'orderRef'];
        yield 'tracking event: status missing' => ['admin', 'POST', '/api/v1/tracking_events', array_diff_key($trackingBase, ['status' => 1]), $invalid, 'status'];
        yield 'tracking event: invalid status' => ['admin', 'POST', '/api/v1/tracking_events', ['status' => 'lost_in_space'] + $trackingBase, $invalid, 'status'];
        yield 'tracking event: date missing' => ['admin', 'POST', '/api/v1/tracking_events', array_diff_key($trackingBase, ['occurredAt' => 1]), $invalid, 'occurredAt'];
        yield 'tracking event: malformed date' => ['admin', 'POST', '/api/v1/tracking_events', ['occurredAt' => 'the day before yesterday at noon-ish'] + $trackingBase, $badInput, 'occurredAt'];
        yield 'tracking event: invalid source' => ['admin', 'POST', '/api/v1/tracking_events', ['source' => 'rumour'] + $trackingBase, $invalid, 'source'];
        yield 'tracking event: location too long' => ['admin', 'POST', '/api/v1/tracking_events', $trackingBase + ['location' => $long], $invalid, 'location'];
        yield 'tracking event: unknown order' => ['admin', 'POST', '/api/v1/tracking_events', ['orderRef' => '/api/v1/orders/{missing}'] + $trackingBase, $badInput];

        // --- support tickets ---------------------------------------------------------
        yield 'ticket patch: invalid status' => ['customer', 'PATCH', '/api/v1/support_tickets/{ticket}', ['status' => 'ignored'], $invalid, 'status'];
        yield 'ticket patch: status is a number' => ['customer', 'PATCH', '/api/v1/support_tickets/{ticket}', ['status' => 7], $badInput, 'status'];

        // --- products ----------------------------------------------------------------
        $productBase = ['name' => 'VL New Product {sfx}', 'partNo' => 'VLN-{sfx}', 'price' => 10.0];
        yield 'product: name missing' => ['admin', 'POST', '/api/v1/products', array_diff_key($productBase, ['name' => 1]), $invalid, 'name'];
        yield 'product: name blank' => ['admin', 'POST', '/api/v1/products', ['name' => ''] + $productBase, $invalid, 'name'];
        yield 'product: name too long' => ['admin', 'POST', '/api/v1/products', ['name' => 'VL {sfx} ' . $long] + $productBase, $invalid, 'name'];
        yield 'product: negative price' => ['admin', 'POST', '/api/v1/products', ['price' => -5.0] + $productBase, $invalid, 'price'];
        yield 'product: price with three decimals' => ['admin', 'POST', '/api/v1/products', ['price' => 10.005] + $productBase, $invalid, 'price'];
        yield 'product: price is a string' => ['admin', 'POST', '/api/v1/products', ['price' => 'cheap'] + $productBase, $badInput, 'price'];
        yield 'product: invalid product type' => ['admin', 'POST', '/api/v1/products', $productBase + ['productType' => 'XX'], $invalid, 'productType'];
        yield 'product: part number too long' => ['admin', 'POST', '/api/v1/products', ['partNo' => '{sfx}{x:60}'] + $productBase, $invalid, 'partNo'];
        yield 'product: currency too long' => ['admin', 'POST', '/api/v1/products', $productBase + ['currency' => 'EUROSANDMORE'], $invalid, 'currency'];
        yield 'product: negative quantity step' => ['admin', 'POST', '/api/v1/products', $productBase + ['qtyStep' => -1], $invalid, 'qtyStep'];
        yield 'product: unknown featured image' => ['admin', 'POST', '/api/v1/products', $productBase + ['featuredImage' => '/api/v1/media_items/{missing}'], $badInput];
        yield 'product patch: invalid product type' => ['admin', 'PATCH', '/api/v1/products/{product}', ['productType' => 'XX'], $invalid, 'productType'];
        yield 'product patch: negative price' => ['admin', 'PATCH', '/api/v1/products/{product}', ['price' => -1.0], $invalid, 'price'];
        yield 'product patch: price with three decimals' => ['admin', 'PATCH', '/api/v1/products/{product}', ['price' => 19.999], $invalid, 'price'];
        yield 'product patch: isActive is a string' => ['admin', 'PATCH', '/api/v1/products/{product}', ['isActive' => 'off'], $badInput, 'isActive'];

        // --- client product prices ---------------------------------------------------
        $priceBase = ['client' => '/api/v1/clients/{client}', 'product' => '/api/v1/products/{product}', 'price' => 50.0];
        yield 'client price: zero price' => ['admin', 'POST', '/api/v1/client_product_prices', ['price' => 0] + $priceBase, $invalid, 'price'];
        yield 'client price: negative price' => ['admin', 'POST', '/api/v1/client_product_prices', ['price' => -10.0] + $priceBase, $invalid, 'price'];
        yield 'client price: price with three decimals' => ['admin', 'POST', '/api/v1/client_product_prices', ['price' => 50.125] + $priceBase, $invalid, 'price'];
        yield 'client price: price is a string' => ['admin', 'POST', '/api/v1/client_product_prices', ['price' => 'free'] + $priceBase, $badInput, 'price'];
        yield 'client price: client missing' => ['admin', 'POST', '/api/v1/client_product_prices', array_diff_key($priceBase, ['client' => 1]), $badInput, 'client'];
        yield 'client price: product missing' => ['admin', 'POST', '/api/v1/client_product_prices', array_diff_key($priceBase, ['product' => 1]), $badInput, 'product'];
        yield 'client price: unknown product' => ['admin', 'POST', '/api/v1/client_product_prices', ['product' => '/api/v1/products/{missing}'] + $priceBase, $badInput];
        yield 'client price: malformed date' => ['admin', 'POST', '/api/v1/client_product_prices', $priceBase + ['validFrom' => 'soon'], $badInput, 'validFrom'];
        yield 'client price: discount above 100' => ['admin', 'POST', '/api/v1/client_product_prices', $priceBase + ['discountPercentage' => 250.0], $invalid, 'discountPercentage'];
        yield 'client price endpoint: negative price' => ['admin', 'POST', '/api/v1/client/{client}/products/{product}/price', ['price' => -1], $badInput];
        yield 'client price endpoint: price with three decimals' => ['admin', 'POST', '/api/v1/client/{client}/products/{product}/price', ['price' => 50.125], [400]];
        yield 'client price endpoint: price is a string' => ['admin', 'POST', '/api/v1/client/{client}/products/{product}/price', ['price' => 'free'], $badInput];

        // --- master data -------------------------------------------------------------
        yield 'country: name missing' => ['admin', 'POST', '/api/v1/countries', ['code' => 'ZQ', 'taxType' => '/api/v1/tax_types/{taxType}'], $invalid, 'name'];
        yield 'country: code missing' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'taxType' => '/api/v1/tax_types/{taxType}'], $invalid, 'code'];
        yield 'country: code too long' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'code' => 'ZQQ', 'taxType' => '/api/v1/tax_types/{taxType}'], $invalid, 'code'];
        yield 'country: code too short' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'code' => 'Z', 'taxType' => '/api/v1/tax_types/{taxType}'], $invalid, 'code'];
        yield 'country: tax type missing' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'code' => 'ZQ'], $invalid, 'taxType'];
        yield 'country: unknown tax type' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'code' => 'ZQ', 'taxType' => '/api/v1/tax_types/{missing}'], $badInput];
        yield 'country: DHL zone is a string' => ['admin', 'POST', '/api/v1/countries', ['name' => 'VL {sfx}', 'code' => 'ZQ', 'taxType' => '/api/v1/tax_types/{taxType}', 'dhlZone' => 'far'], $badInput, 'dhlZone'];

        yield 'tax type: name missing' => ['admin', 'POST', '/api/v1/tax_types', ['percent' => '20.00'], $invalid, 'name'];
        yield 'tax type: percent missing' => ['admin', 'POST', '/api/v1/tax_types', ['name' => 'VL {sfx}'], $invalid, 'percent'];
        yield 'tax type: negative percent' => ['admin', 'POST', '/api/v1/tax_types', ['name' => 'VL {sfx}', 'percent' => '-5.00'], $invalid, 'percent'];
        yield 'tax type: non-numeric percent' => ['admin', 'POST', '/api/v1/tax_types', ['name' => 'VL {sfx}', 'percent' => 'a fifth'], $invalid, 'percent'];
        yield 'tax type: percent out of range' => ['admin', 'POST', '/api/v1/tax_types', ['name' => 'VL {sfx}', 'percent' => '123456.00'], $invalid, 'percent'];
        yield 'tax type patch: negative percent' => ['admin', 'PATCH', '/api/v1/tax_types/{taxType}', ['percent' => '-1.00'], $invalid, 'percent'];

        yield 'delivery type: name missing' => ['admin', 'POST', '/api/v1/delivery_types', ['remoteCode' => '{sfx}'], $invalid, 'name'];
        yield 'delivery type: invalid carrier' => ['admin', 'POST', '/api/v1/delivery_types', ['name' => 'VL {sfx}', 'carrierCode' => 'PIGEON'], $invalid, 'carrierCode'];
        yield 'delivery type: remote code too long' => ['admin', 'POST', '/api/v1/delivery_types', ['name' => 'VL {sfx}', 'remoteCode' => $long], $invalid, 'remoteCode'];
        yield 'delivery type: sort order is a string' => ['admin', 'POST', '/api/v1/delivery_types', ['name' => 'VL {sfx}', 'sortOrder' => 'first'], $badInput, 'sortOrder'];
        yield 'delivery type: unknown warehouse' => ['admin', 'POST', '/api/v1/delivery_types', ['name' => 'VL {sfx}', 'warehouse' => '/api/v1/warehouses/{missing}'], $badInput];
        yield 'delivery type patch: invalid carrier' => ['admin', 'PATCH', '/api/v1/delivery_types/{deliveryType}', ['carrierCode' => 'PIGEON'], $invalid, 'carrierCode'];

        $deliveryPriceBase = ['name' => 'VL {sfx}', 'deliveryType' => '/api/v1/delivery_types/{deliveryType}', 'priceBase' => '10.00'];
        yield 'delivery price: delivery type missing' => ['admin', 'POST', '/api/v1/delivery_prices', array_diff_key($deliveryPriceBase, ['deliveryType' => 1]), $invalid, 'deliveryType'];
        yield 'delivery price: price missing' => ['admin', 'POST', '/api/v1/delivery_prices', array_diff_key($deliveryPriceBase, ['priceBase' => 1]), $invalid, 'priceBase'];
        yield 'delivery price: negative price' => ['admin', 'POST', '/api/v1/delivery_prices', ['priceBase' => '-1.00'] + $deliveryPriceBase, $invalid, 'priceBase'];
        yield 'delivery price: non-numeric price' => ['admin', 'POST', '/api/v1/delivery_prices', ['priceBase' => 'gratis'] + $deliveryPriceBase, $invalid, 'priceBase'];
        yield 'delivery price: unknown delivery type' => ['admin', 'POST', '/api/v1/delivery_prices', ['deliveryType' => '/api/v1/delivery_types/{missing}'] + $deliveryPriceBase, $badInput];
        yield 'delivery price: postal code too long' => ['admin', 'POST', '/api/v1/delivery_prices', $deliveryPriceBase + ['postalCodeFrom' => '{d:60}'], $invalid, 'postalCodeFrom'];
        yield 'delivery price: DHL zone is a string' => ['admin', 'POST', '/api/v1/delivery_prices', $deliveryPriceBase + ['dhlZone' => 'near'], $badInput, 'dhlZone'];

        yield 'packaging price: price missing' => ['admin', 'POST', '/api/v1/packaging_prices', ['name' => 'VL {sfx}'], $invalid, 'priceBase'];
        yield 'packaging price: negative price' => ['admin', 'POST', '/api/v1/packaging_prices', ['name' => 'VL {sfx}', 'priceBase' => '-2.50'], $invalid, 'priceBase'];
        yield 'packaging price: non-numeric price' => ['admin', 'POST', '/api/v1/packaging_prices', ['name' => 'VL {sfx}', 'priceBase' => 'a lot'], $invalid, 'priceBase'];
        yield 'packaging price: name too long' => ['admin', 'POST', '/api/v1/packaging_prices', ['name' => 'VL {sfx} ' . $long, 'priceBase' => '1.00'], $invalid, 'name'];

        yield 'fuel surcharge: non-numeric surcharge' => ['admin', 'POST', '/api/v1/fuel_surcharges', ['name' => 'VL {sfx}', 'fuelSurcharge' => 'high'], $invalid, 'fuelSurcharge'];
        yield 'fuel surcharge: negative surcharge' => ['admin', 'POST', '/api/v1/fuel_surcharges', ['name' => 'VL {sfx}', 'fuelSurcharge' => '-3.00'], $invalid, 'fuelSurcharge'];
        yield 'fuel surcharge: malformed date' => ['admin', 'POST', '/api/v1/fuel_surcharges', ['name' => 'VL {sfx}', 'date' => 'last spring'], $badInput, 'date'];
        yield 'fuel surcharge: unknown delivery type' => ['admin', 'POST', '/api/v1/fuel_surcharges', ['name' => 'VL {sfx}', 'deliveryType' => '/api/v1/delivery_types/{missing}'], $badInput];
        yield 'fuel surcharge: name too long' => ['admin', 'POST', '/api/v1/fuel_surcharges', ['name' => 'VL {sfx} ' . $long], $invalid, 'name'];

        yield 'payment type: name missing' => ['admin', 'POST', '/api/v1/payment_types', ['shortDescription' => 'VL {sfx}'], $invalid, 'name'];
        yield 'payment type: name too long' => ['admin', 'POST', '/api/v1/payment_types', ['name' => 'VL {sfx} ' . $long], $invalid, 'name'];
        yield 'payment type: sort order is a string' => ['admin', 'POST', '/api/v1/payment_types', ['name' => 'VL {sfx}', 'sortOrder' => 'last'], $badInput, 'sortOrder'];
        yield 'payment type: non-numeric fee' => ['admin', 'POST', '/api/v1/payment_types', ['name' => 'VL {sfx}', 'paymentFee' => 'some'], $invalid, 'paymentFee'];

        yield 'product group: name missing' => ['admin', 'POST', '/api/v1/product_groups', ['description' => 'VL {sfx}'], $invalid, 'name'];
        yield 'product group: name too long' => ['admin', 'POST', '/api/v1/product_groups', ['name' => 'VL {sfx} ' . $long], $invalid, 'name'];
        yield 'product group: unknown parent' => ['admin', 'POST', '/api/v1/product_groups', ['name' => 'VL {sfx}', 'parent' => '/api/v1/product_groups/{missing}'], $badInput];
        yield 'product group: level is a string' => ['admin', 'POST', '/api/v1/product_groups', ['name' => 'VL {sfx}', 'level' => 'top'], $badInput, 'level'];

        yield 'warehouse: name missing' => ['admin', 'POST', '/api/v1/warehouses', ['code' => '{sfx}'], $invalid, 'name'];
        yield 'warehouse: invalid email' => ['admin', 'POST', '/api/v1/warehouses', ['name' => 'VL {sfx}', 'email' => 'warehouse'], $invalid, 'email'];
        yield 'warehouse: code too long' => ['admin', 'POST', '/api/v1/warehouses', ['name' => 'VL {sfx}', 'code' => $long], $invalid, 'code'];
        yield 'warehouse: malformed opening time' => ['admin', 'POST', '/api/v1/warehouses', ['name' => 'VL {sfx}', 'mondayFrom' => 'early'], $badInput, 'mondayFrom'];
        yield 'warehouse: unknown country' => ['admin', 'POST', '/api/v1/warehouses', ['name' => 'VL {sfx}', 'country' => '/api/v1/countries/{missing}'], $badInput];

        yield 'discount: name missing' => ['admin', 'POST', '/api/v1/discounts', ['adjustmentPercent' => '-10', 'clients' => ['/api/v1/clients/{client}']], $invalid, 'name'];
        yield 'discount: name too long' => ['admin', 'POST', '/api/v1/discounts', ['name' => 'VL {sfx} ' . $long, 'adjustmentPercent' => '-10', 'clients' => ['/api/v1/clients/{client}']], $invalid, 'name'];
        yield 'discount: non-numeric adjustment' => ['admin', 'POST', '/api/v1/discounts', ['name' => 'VL {sfx}', 'adjustmentPercent' => 'half', 'clients' => ['/api/v1/clients/{client}']], $invalid, 'adjustmentPercent'];
        yield 'discount: unknown client' => ['admin', 'POST', '/api/v1/discounts', ['name' => 'VL {sfx}', 'adjustmentPercent' => '-10', 'clients' => ['/api/v1/clients/{missing}']], $badInput];
        yield 'discount: clients is a string' => ['admin', 'POST', '/api/v1/discounts', ['name' => 'VL {sfx}', 'adjustmentPercent' => '-10', 'clients' => 'all'], $badInput];

        yield 'product discount: product id is a string' => ['admin', 'POST', '/api/v1/product_discounts', ['productId' => 'first', 'discountId' => 1], $badInput, 'productId'];
        yield 'product discount: non-numeric rebate' => ['admin', 'POST', '/api/v1/product_discounts', ['productId' => '{product:int}', 'rebate' => 'big', 'appliedTo' => 'VL {sfx}'], $invalid, 'rebate'];
        yield 'product discount: fixed price with three decimals' => ['admin', 'POST', '/api/v1/product_discounts', ['productId' => '{product:int}', 'discountPriceBase' => '7.125', 'appliedTo' => 'VL {sfx}'], $invalid, 'discountPriceBase'];
        yield 'product link: ids are strings' => ['admin', 'POST', '/api/v1/product_product_links', ['parentProductId' => 'a', 'childProductId' => 'b', 'relationType' => 'alternative'], $badInput];

        yield 'documentation: title missing' => ['admin', 'POST', '/api/v1/documentations', ['content' => 'VL {sfx}'], $invalid, 'title'];
        yield 'documentation: content missing' => ['admin', 'POST', '/api/v1/documentations', ['title' => 'VL {sfx}'], $invalid, 'content'];
        yield 'documentation: title too long' => ['admin', 'POST', '/api/v1/documentations', ['title' => 'VL {sfx} ' . $long, 'content' => 'Text'], $invalid, 'title'];
        yield 'documentation: category too long' => ['admin', 'POST', '/api/v1/documentations', ['title' => 'VL {sfx}', 'content' => 'Text', 'category' => $long], $invalid, 'category'];
        yield 'documentation: sort order is a string' => ['admin', 'POST', '/api/v1/documentations', ['title' => 'VL {sfx}', 'content' => 'Text', 'sortOrder' => 'top'], $badInput, 'sortOrder'];

        yield 'import manual: file type too long' => ['admin', 'POST', '/api/v1/import_manuals', ['filename' => 'VL {sfx}', 'fileType' => 'spreadsheet'], $invalid, 'fileType'];
        yield 'import manual: rows imported is a string' => ['admin', 'POST', '/api/v1/import_manuals', ['filename' => 'VL {sfx}', 'rowsImported' => 'none'], $badInput, 'rowsImported'];
        yield 'import manual: unknown type' => ['admin', 'POST', '/api/v1/import_manuals', ['filename' => 'VL {sfx}', 'type' => '/api/v1/import_manual_types/{missing}'], $badInput];
        yield 'import manual type: name too long' => ['admin', 'POST', '/api/v1/import_manual_types', ['name' => 'VL {sfx} ' . $long], $invalid, 'name'];
        yield 'import manual type: duration is a string' => ['admin', 'POST', '/api/v1/import_manual_types', ['name' => 'VL {sfx}', 'estimatedDuration' => 'long'], $badInput, 'estimatedDuration'];
        yield 'import manual status: name too long' => ['admin', 'POST', '/api/v1/import_manual_statuses', ['name' => 'VL {sfx} ' . $long], $invalid, 'name'];
    }

    /** Collection POST endpoints that take a JSON-LD body. */
    public static function jsonWriteEndpoints(): iterable
    {
        $endpoints = [
            'customer' => ['addresses', 'orders'],
            'clientAdmin' => ['user_invitations'],
            'admin' => [
                'clients', 'users', 'products', 'client_product_prices', 'countries', 'tax_types', 'delivery_types',
                'delivery_prices', 'packaging_prices', 'fuel_surcharges', 'payment_types', 'product_groups',
                'warehouses', 'discounts', 'product_discounts', 'product_product_links', 'documentations',
                'tracking_events', 'import_manuals', 'import_manual_types', 'import_manual_statuses',
            ],
        ];
        foreach ($endpoints as $as => $resources) {
            foreach ($resources as $resource) {
                yield $resource => [$as, '/api/v1/' . $resource];
            }
        }
    }

    #[DataProvider('jsonWriteEndpoints')]
    public function testMalformedBodiesAreBadRequests(string $as, string $url): void
    {
        $bodies = [
            'truncated JSON' => '{"name": "VL ' . $this->suffix . '"',
            'not JSON' => 'name=VL&code=' . $this->suffix,
            'JSON string' => '"VL ' . $this->suffix . '"',
            'JSON number' => '42',
            'empty body' => '',
            'invalid UTF-8' => "{\"name\": \"VL \xB1\x31 " . $this->suffix . '"}',
        ];

        foreach ($bodies as $label => $body) {
            $response = $this->raw('POST', $url, $this->users[$as], $body, 'application/ld+json');
            self::assertContains($response['status'], [400, 422], sprintf('%s with %s answered %d: %s', $url, $label, $response['status'], substr((string) json_encode($response['body']), 0, 400)));
        }
    }

    #[DataProvider('jsonWriteEndpoints')]
    public function testUnsupportedMediaTypesAreRefused(string $as, string $url): void
    {
        $body = (string) json_encode(['name' => 'VL ' . $this->suffix]);

        foreach (['application/json', 'text/plain', 'application/xml', 'application/x-www-form-urlencoded'] as $contentType) {
            $response = $this->raw('POST', $url, $this->users[$as], $body, $contentType);
            self::assertSame(415, $response['status'], sprintf('%s with Content-Type %s: %s', $url, $contentType, substr((string) json_encode($response['body']), 0, 400)));
        }

        $response = $this->raw('GET', $url, $this->users[$as], null, null, 'application/json');
        self::assertSame(406, $response['status'], $url . ' with Accept application/json');

        $response = $this->raw('GET', $url, $this->users[$as], null, null, 'application/xml');
        self::assertSame(406, $response['status'], $url . ' with Accept application/xml');
    }

    public function testPatchNeedsTheMergePatchContentType(): void
    {
        $url = '/api/v1/clients/' . $this->ids['client'];
        $body = (string) json_encode(['description' => 'VL ' . $this->suffix]);

        foreach (['application/ld+json', 'application/json', 'text/plain'] as $contentType) {
            $response = $this->raw('PATCH', $url, $this->users['admin'], $body, $contentType);
            self::assertSame(415, $response['status'], 'PATCH with Content-Type ' . $contentType);
        }

        $response = $this->raw('PATCH', $url, $this->users['admin'], '{"description": ', 'application/merge-patch+json');
        self::assertSame(400, $response['status'], 'PATCH with truncated JSON');

        $this->em->clear();
        self::assertNull($this->em->find(Client::class, $this->ids['client'])->getDescription());
    }

    public function testAnIdMustBePlainDigitsEvenWhenItStartsWithAnExistingId(): void
    {
        $id = (string) $this->ids['client'];
        $response = $this->raw('GET', '/api/v1/clients/' . $id, $this->users['admin'], null, null);
        self::assertSame(200, $response['status'], 'the client itself is readable');

        // A cast to int would read every one of these as the existing client.
        foreach ([$id . '.5', $id . 'abc', $id . '%27%20OR%20%271%27=%271', $id . '%20', '+' . $id, '0x' . $id] as $almost) {
            $response = $this->raw('GET', '/api/v1/clients/' . $almost, $this->users['admin'], null, null);
            self::assertSame(404, $response['status'], 'GET /api/v1/clients/' . $almost);

            $response = $this->raw('PATCH', '/api/v1/clients/' . $almost, $this->users['admin'], '{"description":"x"}', 'application/merge-patch+json');
            self::assertSame(404, $response['status'], 'PATCH /api/v1/clients/' . $almost);
        }

        $this->em->clear();
        self::assertNull($this->em->find(Client::class, $this->ids['client'])->getDescription(), 'nothing was written');
    }

    public function testUnknownItemsAndNonNumericIdsAreNotFound(): void
    {
        foreach (['clients', 'users', 'products', 'orders', 'addresses', 'countries', 'discounts', 'order_items', 'tracking_events'] as $resource) {
            foreach ([(string) $this->ids['missing'], 'abc', '1%27%20OR%20%271%27=%271', '-1', '99999999999999999999', '1.5'] as $id) {
                $response = $this->raw('GET', '/api/v1/' . $resource . '/' . $id, $this->users['admin'], null, null);
                self::assertContains($response['status'], [400, 404], sprintf('GET /api/v1/%s/%s answered %d', $resource, $id, $response['status']));
            }
        }

        $response = $this->raw('GET', '/api/v1/support_tickets/not-a-uuid', $this->users['admin'], null, null);
        self::assertContains($response['status'], [400, 404]);
    }

    public function testRejectedPayloadsStoreNothing(): void
    {
        $email = 'stored-' . $this->suffix . '@example.test';
        $response = $this->request('POST', '/api/v1/users', $this->users['admin'], [
            'email' => $email,
            'plainPassword' => 'Correct-Horse-9',
            'firstName' => 'S',
            'lastName' => 'Tored',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/' . $this->ids['client'],
        ]);
        self::assertSame(422, $response['status']);
        self::assertSame('ConstraintViolation', $response['body']['@type'] ?? null);
        self::assertNotEmpty($response['body']['violations'][0]['message'] ?? null);
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $email]));

        $response = $this->request('POST', '/api/v1/clients', $this->users['admin'], ['name' => 'VL Stored ' . $this->suffix, 'code' => 'X']);
        self::assertSame(422, $response['status']);
        self::assertNull($this->em->getRepository(Client::class)->findOneBy(['name' => 'VL Stored ' . $this->suffix]));
    }

    // --- valid payloads that must be accepted ---------------------------------------

    public function testAdminRecordsATrackingEvent(): void
    {
        $response = $this->request('POST', '/api/v1/tracking_events', $this->users['admin'], [
            'orderRef' => '/api/v1/orders/' . $this->ids['order'],
            'status' => 'in_transit',
            'source' => 'manual',
            'occurredAt' => '2026-01-05T10:00:00+00:00',
            'description' => 'VL ' . $this->suffix,
        ]);

        self::assertSame(201, $response['status'], (string) json_encode($response['body']));
        self::assertSame('in_transit', $response['body']['status'] ?? null);
    }

    public function testClientAddressEndpointCreatesANewAddress(): void
    {
        $response = $this->request('POST', '/api/v1/clients/' . $this->ids['client'] . '/addresses', $this->users['admin'], [
            'street' => 'VL Second Street ' . $this->suffix,
            'city' => 'Linz',
            'postalCode' => '4020',
            'isDelivery' => true,
            'isBilling' => false,
        ]);
        self::assertSame(201, $response['status'], (string) json_encode($response['body']));

        $this->em->clear();
        $existing = $this->em->find(Address::class, $this->ids['address']);

        self::assertNotSame($this->ids['address'], $response['body']['id'] ?? null, 'a new address is created');
        self::assertSame('Weissenbach', $existing->getCity(), 'the existing address is untouched');
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM address WHERE client_id = :c', ['c' => $this->ids['client']]));
    }

    /**
     * A company imported without an abas customer number keeps it empty (NULL): the admin
     * can still edit it, and an empty code is stored as NULL, not '' (unique).
     */
    public function testACompanyWithoutAnAbasNumberCanStillBeEdited(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE client SET code = NULL WHERE id = :id', ['id' => $this->ids['client']]);
        $url = '/api/v1/clients/' . $this->ids['client'];

        $response = $this->request('PATCH', $url, $this->users['admin'], ['name' => 'VL Renamed ' . $this->suffix]);
        self::assertSame(200, $response['status'], (string) json_encode($response['body']));
        self::assertNull($response['body']['code']);

        $response = $this->request('PATCH', $url, $this->users['admin'], ['code' => ' ']);
        self::assertSame(200, $response['status'], (string) json_encode($response['body']));
        self::assertNull($this->em->getConnection()->fetchOne('SELECT code FROM client WHERE id = :id', ['id' => $this->ids['client']]));
    }

    // --- helpers ----------------------------------------------------------------

    /** Replaces the placeholders of a provider value with the fixtures of this test. */
    private function fill(mixed $value): mixed
    {
        if (is_array($value)) {
            $filled = [];
            foreach ($value as $key => $item) {
                $filled[$key] = $this->fill($item);
            }

            return $filled;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^\{(\w+):int\}$/', $value, $m)) {
            return (int) $this->ids[$m[1]];
        }

        $value = str_replace('{sfx}', $this->suffix, $value);
        $value = (string) preg_replace_callback('/\{x:(\d+)\}/', static fn (array $m) => str_repeat('x', (int) $m[1]), $value);
        $value = (string) preg_replace_callback('/\{d:(\d+)\}/', static fn (array $m) => str_repeat('7', (int) $m[1]), $value);

        return (string) preg_replace_callback('/\{(\w+)\}/', fn (array $m) => (string) ($this->ids[$m[1]] ?? $m[0]), $value);
    }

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

        return $user;
    }

    /** @return array{status:int, body:array<mixed>} */
    private function request(string $method, string $url, User $as, mixed $json): array
    {
        $contentType = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';

        return $this->raw($method, $url, $as, json_encode($json, JSON_THROW_ON_ERROR), $contentType);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function raw(string $method, string $url, User $as, ?string $body, ?string $contentType, string $accept = 'application/ld+json'): array
    {
        $this->client->getCookieJar()->clear();
        $this->em->clear();
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => $accept,
        ];
        if ($contentType !== null) {
            $server['CONTENT_TYPE'] = $contentType;
        }

        try {
            $this->client->request($method, $url, [], [], $server, $body);
        } catch (\Throwable $e) {
            // An error the kernel does not turn into a response is a 500 for the caller.
            return ['status' => 500, 'body' => ['detail' => $e::class . ': ' . $e->getMessage()]];
        }
        $response = $this->client->getResponse();
        $decoded = json_decode($response->getContent() ?: 'null', true);
        $decoded = is_array($decoded) ? $decoded : [];
        $this->remember($response->getStatusCode(), $decoded);

        return ['status' => $response->getStatusCode(), 'body' => $decoded];
    }

    /** Records a row an accepted write created, so tearDown removes it. */
    private function remember(int $status, array $body): void
    {
        if ($status !== 201 || !isset($body['id'], $body['@type']) || !is_string($body['@type'])) {
            return;
        }
        $class = 'App\\Entity\\' . $body['@type'];
        if (class_exists($class)) {
            $this->created[] = [$class, $body['id']];
        }
    }

    /** @param class-string $class */
    private function deleteRow(string $class, int|string $id): void
    {
        if ($class === Order::class) {
            $this->purge('DELETE FROM order_item WHERE order_ref_id = :id', ['id' => $id]);
            $this->purge('DELETE FROM order_log WHERE order_id = :id', ['id' => $id]);
            $this->purge('DELETE FROM `order` WHERE id = :id', ['id' => $id]);

            return;
        }

        if ($class === UserInvitation::class) {
            // The queued invitation mail names the invitation id only.
            $this->purge(
                'DELETE FROM messenger_messages WHERE body LIKE :id',
                ['id' => '%UserInvitedMessage%invitationId_";i:' . (int) $id . ';%']
            );
        }

        $entity = $this->em->find($class, $id);
        if ($entity !== null) {
            $this->em->remove($entity);
            $this->em->flush();
        }
        $this->em->clear();
    }

    /** Cleanup statement, retried when another test process holds a conflicting lock. */
    private function purge(string $sql, array $params = []): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->em->getConnection()->executeStatement($sql, $params);

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 5) {
                    throw $e;
                }
                usleep(100000 * $attempt);
            }
        }
    }
}
