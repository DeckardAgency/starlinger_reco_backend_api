<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Client;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base for tests that need real rows in the shared test database.
 *
 * Every fixture key ends with "-<TAG>-<suffix>": TAG is unique per test class, the
 * suffix is random per test. tearDown deletes by exactly that marker, in
 * foreign-key order, whether the test passed or not.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    /** Short marker, unique per test class. */
    protected const TAG = '';

    protected EntityManagerInterface $em;
    protected string $suffix;

    protected function setUp(): void
    {
        self::assertNotSame('', static::TAG, 'each test class declares its own TAG');
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                $conn = $this->em->getConnection();
                $key = '%-' . $this->marker();
                $email = $key . '@example.test';
                $ordersOfFixtureUsers = 'JOIN `order` o ON %s = o.id JOIN user u ON o.user_id = u.id WHERE u.email LIKE :e';
                $statements = [
                    'DELETE te FROM tracking_event te ' . sprintf($ordersOfFixtureUsers, 'te.order_ref_id'),
                    'DELETE ol FROM order_log ol ' . sprintf($ordersOfFixtureUsers, 'ol.order_id'),
                    'DELETE oi FROM order_item oi ' . sprintf($ordersOfFixtureUsers, 'oi.order_ref_id'),
                    'DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :e',
                    'DELETE t FROM password_reset_token t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :e',
                    'DELETE FROM user_invitation WHERE email LIKE :e',
                    'DELETE cpp FROM client_product_price cpp JOIN client c ON cpp.client_id = c.id WHERE c.code LIKE :m',
                    'DELETE a FROM address a JOIN client c ON a.client_id = c.id WHERE c.code LIKE :m',
                    'DELETE dp FROM delivery_price dp JOIN delivery_type dt ON dp.delivery_type_id = dt.id WHERE dt.name LIKE :m',
                    'DELETE FROM fuel_surcharge WHERE name LIKE :m',
                    'DELETE FROM packaging_price WHERE name LIKE :m',
                    'DELETE FROM payment_type WHERE name LIKE :m',
                    'DELETE FROM delivery_type WHERE name LIKE :m',
                    'DELETE FROM user WHERE email LIKE :e',
                    'DELETE FROM product WHERE slug LIKE :m',
                    'DELETE FROM client WHERE code LIKE :m',
                ];
                foreach ($statements as $sql) {
                    $conn->executeStatement($sql, str_contains($sql, ':e') ? ['e' => $email] : ['m' => $key]);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function marker(): string
    {
        return static::TAG . '-' . $this->suffix;
    }

    protected function makeClient(string $tag): Client
    {
        $client = (new Client())->setName('Client ' . $tag . '-' . $this->marker())->setCode($tag . '-' . $this->marker());
        $this->em->persist($client);
        $this->em->flush();

        return $client;
    }

    /** @param string[] $roles */
    protected function makeUser(string $tag, ?Client $client = null, array $roles = ['ROLE_CLIENT']): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->marker() . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setRoles($roles);
        $user->setPassword('not-used-in-tests');
        $user->setClient($client);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function makeProduct(string $tag, string $name, string $partNo, float $price = 10.0): Product
    {
        $product = (new Product())
            ->setName($name)
            ->setSlug($tag . '-' . $this->marker())
            ->setPartNo($partNo)
            ->setPrice($price);
        $this->em->persist($product);
        $this->em->flush();

        return $product;
    }

    protected function makeOrder(User $user, string $status = Order::STATUS_NEW): Order
    {
        $order = (new Order())->setUser($user);
        $order->setStatus($status);
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    protected function makeDeliveryType(string $tag): DeliveryType
    {
        $type = (new DeliveryType())->setName('Delivery ' . $tag . '-' . $this->marker());
        $this->em->persist($type);
        $this->em->flush();

        return $type;
    }
}
