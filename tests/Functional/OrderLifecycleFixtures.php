<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\Country;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\PaymentType;
use App\Entity\Product;
use App\Entity\TaxType;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Shared fixtures of the order lifecycle and order money tests.
 *
 * Same pattern as the other functional tests: one kernel per test, JWTs minted
 * with the token manager, every fixture carries the per-test suffix and is
 * deleted again in tearDown (also when the test fails). The using class calls
 * bootFixtures() in setUp and removeFixtures() in tearDown.
 */
trait OrderLifecycleFixtures
{
    use OrderPlacementFixtures;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private int $firstMessageId = 0;
    /** @var string[] two-character codes of the countries this test created */
    private array $countryCodes = [];

    private function bootFixtures(string $key): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = $key . bin2hex(random_bytes(4));
        $this->firstMessageId = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM messenger_messages');
    }

    private function removeFixtures(): void
    {
        if (!isset($this->em) || !$this->em->isOpen()) {
            return;
        }

        $this->removePlacementFixtures($this->em);

        $conn = $this->em->getConnection();
        $like = '%-' . $this->suffix;

        // Resolve this test's rows with plain reads, then delete by primary key in
        // FK-safe order: no table scans under lock while other test processes write.
        $ids = static fn (string $sql): array => array_map('intval', $conn->fetchFirstColumn($sql, ['s' => $like]));
        $userIds = $ids('SELECT id FROM user WHERE email LIKE :s');
        $clientIds = $ids('SELECT id FROM client WHERE code LIKE :s');
        $productIds = $ids('SELECT id FROM product WHERE slug LIKE :s');
        $discountIds = $ids('SELECT id FROM discount WHERE name LIKE :s');
        $deliveryTypeIds = $ids('SELECT id FROM delivery_type WHERE name LIKE :s');
        $orderIds = $userIds === [] ? [] : array_map('intval', $conn->fetchFirstColumn(
            'SELECT id FROM `order` WHERE user_id IN (' . implode(',', $userIds) . ')'
        ));

        // Queued notifications of this test's orders.
        $messageIds = [];
        foreach ($orderIds as $orderId) {
            $messageIds = array_merge($messageIds, $conn->fetchFirstColumn(
                "SELECT id FROM messenger_messages WHERE id > :first AND body LIKE '%Order%Message%' AND body LIKE :needle",
                ['first' => $this->firstMessageId, 'needle' => '%;i:' . $orderId . ';%']
            ));
        }

        $this->deleteByIds('messenger_messages', 'id', array_map('intval', $messageIds));
        $this->deleteByIds('order_log', 'order_id', $orderIds);
        $this->deleteByIds('order_item', 'order_ref_id', $orderIds);
        $this->deleteByIds('`order`', 'id', $orderIds);
        $this->deleteByIds('client_product_price', 'client_id', $clientIds);
        $this->deleteByIds('product_discount', 'discount_id', $discountIds);
        $this->deleteByIds('discount_client', 'discount_id', $discountIds);
        $this->deleteByIds('discount', 'id', $discountIds);
        $this->deleteByIds('user', 'id', $userIds);
        $this->deleteByIds('product', 'id', $productIds);
        $this->deleteByIds('address', 'client_id', $clientIds);
        $this->deleteByIds('client_agent_managed_clients', 'agent_client_id', $clientIds);
        $this->deleteByIds('client_agent_managed_clients', 'managed_client_id', $clientIds);
        $this->deleteByIds('client', 'id', $clientIds);
        $this->deleteByIds('delivery_price', 'delivery_type_id', $deliveryTypeIds);
        $this->deleteByIds('fuel_surcharge', 'delivery_type_id', $deliveryTypeIds);
        $this->deleteByIds('delivery_type', 'id', $deliveryTypeIds);
        $this->deleteByIds('payment_type', 'id', $ids('SELECT id FROM payment_type WHERE name LIKE :s'));
        $this->deleteByIds('packaging_price', 'id', $ids('SELECT id FROM packaging_price WHERE name LIKE :s'));
        $this->deleteByIds('country', 'id', $ids('SELECT id FROM country WHERE name LIKE :s'));
        $this->deleteByIds('tax_type', 'id', $ids('SELECT id FROM tax_type WHERE name LIKE :s'));
    }

    /** @param int[] $ids */
    private function deleteByIds(string $table, string $column, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $sql = sprintf('DELETE FROM %s WHERE %s IN (%s)', $table, $column, implode(',', $ids));
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->em->getConnection()->executeStatement($sql);

                return;
            } catch (\Doctrine\DBAL\Exception\RetryableException $e) {
                // Lock conflict with a parallel test process: try again.
                if ($attempt === 5) {
                    throw $e;
                }
                usleep(50_000 * $attempt);
            }
        }
    }

    private function makeClient(string $tag, ?string $purchaseLimit = null, string $amountSpent = '0.00'): Client
    {
        $client = (new Client())
            ->setName('Order Test ' . $tag . ' -' . $this->suffix)
            ->setCode($tag . '-' . $this->suffix)
            ->setPurchaseLimit($purchaseLimit)
            ->setAmountSpent($amountSpent);
        $this->em->persist($client);

        return $client;
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix)
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setPassword('not-used');
        $user->setRoles($roles);
        if ($client !== null) {
            $user->setClient($client);
        }
        $this->em->persist($user);

        return $user;
    }

    private function makeProduct(string $tag, float $price): Product
    {
        $product = (new Product())
            ->setName('Order Product ' . $tag . ' -' . $this->suffix)
            ->setSlug('order-product-' . strtolower($tag) . '-' . $this->suffix)
            ->setPartNo('OP-' . $tag . '-' . $this->suffix)
            ->setPrice($price);
        $this->em->persist($product);

        return $product;
    }

    private function makeCountry(string $tag, ?string $taxPercent, ?int $dhlZone = null): Country
    {
        $taxType = null;
        if ($taxPercent !== null) {
            $taxType = (new TaxType())->setName('Tax ' . $tag . ' -' . $this->suffix)->setPercent($taxPercent);
            $this->em->persist($taxType);
        }

        $country = (new Country())
            ->setName('Country ' . $tag . ' -' . $this->suffix)
            ->setCode($this->freeCountryCode())
            ->setDhlZone($dhlZone)
            ->setTaxType($taxType);
        $this->em->persist($country);

        return $country;
    }

    /** A two-character code no country uses yet (the column is unique). */
    private function freeCountryCode(): string
    {
        $alphabet = '0123456789';
        $letters = 'QXZ';
        for ($attempt = 0; $attempt < 200; ++$attempt) {
            $code = $letters[random_int(0, 2)] . $alphabet[random_int(0, 9)];
            if (random_int(0, 1) === 1) {
                $code = strrev($code);
            }
            if (in_array($code, $this->countryCodes, true)) {
                continue;
            }
            $taken = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM country WHERE code = :c', ['c' => $code]);
            if ($taken === 0) {
                $this->countryCodes[] = $code;

                return $code;
            }
        }

        self::fail('No free country code found for the test fixtures.');
    }

    private function makeAddress(Client $client, string $street, ?Country $country, bool $isDelivery = true, bool $isBilling = false): Address
    {
        $address = (new Address())
            ->setClient($client)
            ->setStreet($street)
            ->setCity('Testtown')
            ->setPostalCode('1000')
            ->setCountry($country)
            ->setIsDelivery($isDelivery)
            ->setIsBilling($isBilling);
        $client->getAddresses()->add($address);
        $this->em->persist($address);

        return $address;
    }

    /** An order written straight to the database in the given status. */
    private function makeOrder(User $owner, Product $product, string $status, int $quantity = 1, bool $paid = false, ?Client $onBehalfOf = null): Order
    {
        // Everything a draft needs to be placed: the company's delivery address and types.
        $company = $onBehalfOf ?? $owner->getClient();
        $placement = $company !== null ? $this->placement($this->em, $company) : null;

        // Requests clear the EntityManager, so re-attach by id.
        $order = (new Order())
            ->setUser($this->attached($owner))
            ->setStatus($status)
            // Shipping is refused for an order without a shipping address.
            ->setShippingAddress('Lifecycle Street 1, 1010 Vienna')
            ->setOnBehalfOfClient($onBehalfOf !== null ? $this->attached($onBehalfOf) : null);
        if ($placement !== null) {
            $order->setShippingAddressId($placement['shippingAddressId'])
                ->setDeliveryType($this->em->getReference(DeliveryType::class, (int) basename($placement['deliveryType'])))
                ->setPaymentType($this->em->getReference(PaymentType::class, (int) basename($placement['paymentType'])));
        }
        if ($paid) {
            $order->setPaidAt(new \DateTime('-1 hour'));
        }
        $item = (new OrderItem())
            ->setProduct($this->attached($product))
            ->setQuantity($quantity)
            ->setUnitPrice($product->getPrice())
            ->setOriginalUnitPrice($product->getPrice());
        $order->addItem($item);
        $order->calculateTotalAmount();
        $this->em->persist($order);
        $this->em->persist($item);

        return $order;
    }

    /**
     * The managed instance of a fixture (requests clear the EntityManager).
     *
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function attached(object $entity): object
    {
        if ($this->em->contains($entity) || $entity->getId() === null) {
            return $entity;
        }

        return $this->em->getReference($entity::class, $entity->getId());
    }

    private function amountSpent(Client $client): float
    {
        return (float) $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(amount_spent, 0) FROM client WHERE id = :id',
            ['id' => $client->getId()]
        );
    }

    private function setAmountSpent(Client $client, float $amount): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE client SET amount_spent = :a WHERE id = :id',
            ['a' => $amount, 'id' => $client->getId()]
        );
    }

    /** @return array<string, mixed>|false */
    private function orderRow(int $orderId): array|false
    {
        return $this->em->getConnection()->fetchAssociative('SELECT * FROM `order` WHERE id = :id', ['id' => $orderId]);
    }

    private function orderCountOf(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM `order` WHERE user_id = :id', ['id' => $user->getId()]);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function request(string $method, string $url, ?User $as, ?array $json = null, ?string $rawBody = null): array
    {
        // Entities a previous request left in the shared EntityManager must not leak.
        $this->em->clear();

        $server = ['HTTP_ACCEPT' => 'application/ld+json'];
        if ($as !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        } else {
            $server['REMOTE_ADDR'] = sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));
        }
        $content = $rawBody;
        if ($json !== null) {
            $content = json_encode($json, JSON_THROW_ON_ERROR);
        }
        if ($content !== null) {
            $server['CONTENT_TYPE'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
        }
        $this->client->request($method, $url, [], [], $server, $content);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    private function iri(Product|Client|User $entity): string
    {
        return match (true) {
            $entity instanceof Product => '/api/v1/products/' . $entity->getId(),
            $entity instanceof Client => '/api/v1/clients/' . $entity->getId(),
            default => '/api/v1/users/' . $entity->getId(),
        };
    }
}
