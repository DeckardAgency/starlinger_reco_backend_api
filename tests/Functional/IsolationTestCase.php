<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\MediaItem;
use App\Entity\Order;
use App\Entity\OrderInfoMessage;
use App\Entity\OrderInfoRequest;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\Product;
use App\Entity\SupportTicket;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Service\MediaUploader;
use App\Entity\UserInvitation;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Shared fixtures for the tenant isolation tests: two unrelated companies (A and B),
 * one user per role in each, a product and a delivery address per company.
 *
 * Every fixture carries the key "<prefix>-<random suffix>" (user e-mails end in
 * "-<key>@example.test", client codes and product slugs end in "-<key>") and is
 * deleted by that key in tearDown. JWTs are minted with the token manager, so the
 * login rate limiter is never involved and the API limiter counts per fixture user.
 */
abstract class IsolationTestCase extends WebTestCase
{
    use OrderPlacementFixtures;

    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected string $key;

    protected Client $clientA;
    protected Client $clientB;
    protected User $admin;
    protected User $userA;
    protected User $adminA;
    protected User $financeA;
    protected User $userB;
    protected User $adminB;
    protected Product $product;
    protected Address $addressA;
    protected Address $addressB;

    /** Short lower-case tag, unique per test class. */
    abstract protected static function prefix(): string;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->key = static::prefix() . '-' . bin2hex(random_bytes(4));

        $this->clientA = $this->makeClient('A');
        $this->clientB = $this->makeClient('B');

        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->userA = $this->makeUser('user-a', ['ROLE_CLIENT'], $this->clientA);
        $this->adminA = $this->makeUser('cadmin-a', ['ROLE_CLIENT_ADMIN'], $this->clientA);
        $this->financeA = $this->makeUser('finance-a', ['ROLE_FINANCE'], $this->clientA);
        $this->userB = $this->makeUser('user-b', ['ROLE_CLIENT'], $this->clientB);
        $this->adminB = $this->makeUser('cadmin-b', ['ROLE_CLIENT_ADMIN'], $this->clientB);

        $this->product = (new Product())
            ->setName('Isolation Product ' . $this->key)
            ->setSlug('product-' . $this->key)
            ->setPartNo('PN-' . $this->key)
            ->setPrice(100.0);
        $this->em->persist($this->product);

        $this->addressA = $this->makeAddress($this->clientA, 'A Street 1');
        $this->addressB = $this->makeAddress($this->clientB, 'B Street 2');

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                // Plain SQL on the connection: it still works when a failed flush closed the EntityManager.
                $this->removePlacementFixtures($this->em);
                $conn = $this->em->getConnection();
                $users = '%-' . $this->key . '@example.test';
                $codes = '%-' . $this->key;
                $orders = 'JOIN `order` o ON %s = o.id JOIN user u ON o.user_id = u.id WHERE u.email LIKE :u';

                // Queued order notifications name the order id only.
                $orderIds = $conn->fetchFirstColumn(
                    'SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :u',
                    ['u' => $users]
                );
                foreach ($orderIds as $orderId) {
                    $conn->executeStatement(
                        'DELETE FROM messenger_messages WHERE body LIKE :id',
                        ['id' => '%orderId_";i:' . (int) $orderId . ';%']
                    );
                }

                $conn->executeStatement(
                    'DELETE m FROM order_info_message m JOIN order_info_request r ON m.info_request_id = r.id '
                    . sprintf($orders, 'r.order_id'),
                    ['u' => $users]
                );
                $conn->executeStatement('DELETE r FROM order_info_request r ' . sprintf($orders, 'r.order_id'), ['u' => $users]);
                $conn->executeStatement('DELETE t FROM tracking_event t ' . sprintf($orders, 't.order_ref_id'), ['u' => $users]);
                $conn->executeStatement('DELETE l FROM order_log l ' . sprintf($orders, 'l.order_id'), ['u' => $users]);
                $conn->executeStatement('DELETE i FROM order_item i ' . sprintf($orders, 'i.order_ref_id'), ['u' => $users]);
                $conn->executeStatement('DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :u', ['u' => $users]);

                $media = $conn->fetchAllAssociative(
                    'SELECT m.id, m.file_path FROM media_item m JOIN support_ticket t ON t.attachment_id = m.id
                     JOIN user u ON t.user_id = u.id WHERE u.email LIKE :u',
                    ['u' => $users]
                );
                $conn->executeStatement('DELETE t FROM support_ticket t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :u', ['u' => $users]);
                $uploads = (string) self::getContainer()->getParameter('media_directory');
                $storage = self::getContainer()->getParameter('kernel.project_dir') . '/var/storage/';
                foreach ($media as $row) {
                    $conn->executeStatement('DELETE FROM media_item WHERE id = :id', ['id' => $row['id']]);
                    $path = (string) $row['file_path'];
                    $file = str_starts_with($path, MediaUploader::PRIVATE_PREFIX)
                        ? $storage . substr($path, strlen(MediaUploader::PRIVATE_PREFIX))
                        : $uploads . '/' . ltrim($path, '/');
                    if (str_contains((string) $row['file_path'], $this->key) && is_file($file)) {
                        unlink($file);
                    }
                }

                // Queued invitation mails name the invitation id only.
                foreach ($conn->fetchFirstColumn('SELECT id FROM user_invitation WHERE email LIKE :u', ['u' => $users]) as $invitationId) {
                    $conn->executeStatement(
                        'DELETE FROM messenger_messages WHERE body LIKE :id',
                        ['id' => '%UserInvitedMessage%invitationId_";i:' . (int) $invitationId . ';%']
                    );
                }
                $conn->executeStatement('DELETE FROM user_invitation WHERE email LIKE :u', ['u' => $users]);
                $conn->executeStatement(
                    'DELETE p FROM client_product_price p JOIN client c ON p.client_id = c.id WHERE c.code LIKE :c',
                    ['c' => $codes]
                );
                $conn->executeStatement('DELETE a FROM address a JOIN client c ON a.client_id = c.id WHERE c.code LIKE :c', ['c' => $codes]);
                $conn->executeStatement(
                    'DELETE cam FROM client_agent_managed_clients cam
                     JOIN client c ON (cam.agent_client_id = c.id OR cam.managed_client_id = c.id) WHERE c.code LIKE :c',
                    ['c' => $codes]
                );
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :u', ['u' => $users]);
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :c', ['c' => $codes]);
                $conn->executeStatement('DELETE FROM client WHERE code LIKE :c', ['c' => $codes]);
                // Queued notifications of this test (they carry a fixture e-mail or name).
                $conn->executeStatement('DELETE FROM messenger_messages WHERE body LIKE :k', ['k' => '%' . $this->key . '%']);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- requests ---------------------------------------------------------------

    /**
     * @param array<string,mixed>|null $json
     * @return array{status:int, body:array<mixed>, raw:string}
     */
    protected function request(string $method, string $url, ?User $as, ?array $json = null, ?string $contentType = null): array
    {
        $server = ['HTTP_ACCEPT' => 'application/ld+json'];
        if ($as !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        } else {
            $server['REMOTE_ADDR'] = sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));
        }
        $content = null;
        if ($json !== null) {
            $server['CONTENT_TYPE'] = $contentType ?? ($method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json');
            $content = json_encode($json, JSON_THROW_ON_ERROR);
        } else {
            // No body, no content type, like a browser's call (the test client would add a form type).
            $server['CONTENT_TYPE'] = $contentType ?? '';
        }

        // Entities a previous request left in the shared EntityManager must not leak into this one.
        $this->em->clear();
        $this->client->request($method, $url, [], [], $server, $content);
        $response = $this->client->getResponse();
        $raw = $this->client->getInternalResponse()->getContent();
        $body = json_decode($raw ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : [], 'raw' => $raw];
    }

    /** @return array{status:int, body:array<mixed>, raw:string} */
    protected function get(string $url, ?User $as): array
    {
        return $this->request('GET', $url, $as);
    }

    /**
     * Ids of a collection response.
     *
     * @param array{status:int, body:array<mixed>} $response
     * @return array<int|string> integer ids as integers, UUIDs as strings
     */
    protected function ids(array $response): array
    {
        return array_map(static fn (array $m): int|string => $m['id'] ?? 0, $response['body']['member'] ?? []);
    }

    protected function iri(string $resource, object $entity): string
    {
        return '/api/v1/' . $resource . '/' . $entity->getId();
    }

    /** @return mixed a single column straight from the database */
    protected function dbValue(string $sql, array $params = []): mixed
    {
        return $this->em->getConnection()->fetchOne($sql, $params);
    }

    // --- fixtures ---------------------------------------------------------------

    protected function makeClient(string $tag): Client
    {
        $client = (new Client())
            ->setName('Isolation ' . $tag . ' ' . $this->key)
            ->setCode($tag . '-' . $this->key);
        $this->em->persist($client);

        return $client;
    }

    /** @param string[] $roles */
    protected function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->key . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setPassword('not-used-in-tests');
        $user->setRoles($roles);
        $user->setClient($client);
        $this->em->persist($user);

        return $user;
    }

    protected function makeAddress(Client $client, string $street): Address
    {
        $address = (new Address())
            ->setClient($client)
            ->setStreet($street . ' ' . $this->key)
            ->setCity('Testtown')
            ->setPostalCode('1000')
            ->setIsDelivery(true)
            ->setIsBilling(false);
        $this->em->persist($address);

        return $address;
    }

    protected function makeOrder(User $owner, bool $draft = false, ?Client $onBehalfOf = null): Order
    {
        $order = (new Order())
            ->setUser($owner)
            ->setOnBehalfOfClient($onBehalfOf)
            ->setIsDraft($draft)
            ->setStatus($draft ? Order::STATUS_DRAFT : Order::STATUS_NEW)
            ->setShippingAddress('Somewhere 1, Testtown')
            ->setCreatedAt(new \DateTime())
            ->setUpdatedAt(new \DateTime());
        $item = (new OrderItem())->setProduct($this->product)->setQuantity(2)->setUnitPrice(100.0);
        $item->setOnBehalfOfClient($onBehalfOf);
        $order->addItem($item);
        $this->em->persist($order);

        return $order;
    }

    protected function makeLog(Order $order, User $by): OrderLog
    {
        $log = (new OrderLog())
            ->setOrder($order)
            ->setPreviousStatus(Order::STATUS_DRAFT)
            ->setNewStatus(Order::STATUS_NEW)
            ->setComment('log ' . $this->key)
            ->setChangedBy($by);
        $this->em->persist($log);

        return $log;
    }

    protected function makeInfoRequest(Order $order): OrderInfoRequest
    {
        $request = (new OrderInfoRequest())
            ->setOrder($order)
            ->setOrderItem($order->getItems()->first())
            ->setCreatedBy($this->admin);
        $message = (new OrderInfoMessage())
            ->setSender($this->admin)
            ->setSenderType(OrderInfoMessage::SENDER_TYPE_ADMIN)
            ->setMessageText('question ' . $this->key);
        $request->addMessage($message);
        $this->em->persist($request);
        $this->em->persist($message);

        return $request;
    }

    protected function makeTrackingEvent(Order $order): TrackingEvent
    {
        $event = (new TrackingEvent())
            ->setOrderRef($order)
            ->setStatus('in_transit')
            ->setDescription('event ' . $this->key)
            ->setOccurredAt(new \DateTime('-1 hour'))
            ->setSource(TrackingEvent::SOURCE_MANUAL);
        $this->em->persist($event);

        return $event;
    }

    protected function makeTicket(User $owner, bool $withAttachment = false): SupportTicket
    {
        $ticket = (new SupportTicket())
            ->setSubject('Ticket ' . $this->key)
            ->setMessage('A long enough message for ' . $this->key)
            ->setUser($owner);
        if ($withAttachment) {
            // A real file in private storage, where the ticket processor puts attachments.
            $name = 'attachment-' . $this->key . '-' . bin2hex(random_bytes(3)) . '.pdf';
            $directory = self::getContainer()->getParameter('kernel.project_dir') . '/var/storage/ticket-attachments';
            (new \Symfony\Component\Filesystem\Filesystem())->dumpFile($directory . '/' . $name, '%PDF-1.4 ' . $this->key);
            $media = (new MediaItem())
                ->setFilename($name)
                ->setMimeType('application/pdf')
                ->setFilePath(MediaUploader::PRIVATE_PREFIX . 'ticket-attachments/' . $name)
                ->setFileSize(10);
            $this->em->persist($media);
            $ticket->setAttachment($media);
        }
        $this->em->persist($ticket);

        return $ticket;
    }

    protected function makeClientPrice(Client $client, float $price): ClientProductPrice
    {
        $row = (new ClientProductPrice())
            ->setClient($client)
            ->setProduct($this->product)
            ->setPrice($price);
        $this->em->persist($row);

        return $row;
    }

    protected function makeInvitation(Client $client, string $tag): UserInvitation
    {
        $invitation = new UserInvitation();
        $invitation->setEmail($tag . '-' . $this->key . '@example.test');
        $invitation->setFirstName('Invited');
        $invitation->setLastName('Person');
        $invitation->setClient($client);
        $invitation->setRoles(['ROLE_USER', 'ROLE_CLIENT']);
        $invitation->setCreatedBy($this->admin);
        $this->em->persist($invitation);

        return $invitation;
    }
}
