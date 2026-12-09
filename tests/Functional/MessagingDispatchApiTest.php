<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserInvitation;
use App\Message\OrderCreatedMessage;
use App\Message\OrderStatusChangedMessage;
use App\Message\UserInvitedMessage;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;

/**
 * What the API puts on the `async` Messenger transport: order created, order status
 * changed, invitation, and the directly sent e-mails (password reset, welcome mail).
 *
 * The transport is the shared `messenger_messages` table. The tests read the rows
 * queued after their own start, pick the ones that belong to their fixtures, and
 * tearDown deletes exactly those rows. Nothing is consumed or purged.
 */
final class MessagingDispatchApiTest extends WebTestCase
{
    use OrderPlacementFixtures;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private int $queueFloor;

    private Client $company;
    private User $customer;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = 'msg' . bin2hex(random_bytes(4));
        $this->queueFloor = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM messenger_messages');

        $this->company = (new Client())->setName('Queue Co ' . $this->suffix)->setCode('MSG-' . $this->suffix);
        $this->em->persist($this->company);
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->product = (new Product())
            ->setName('Queue Product ' . $this->suffix)
            ->setSlug('queue-product-' . $this->suffix)
            ->setPartNo('QP-' . $this->suffix)
            ->setPrice(25.0);
        $this->em->persist($this->product);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->removePlacementFixtures($this->em);
                $this->em->clear();
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix . '@example.test';

                $mine = array_keys($this->ownQueueRows());
                if ($mine !== []) {
                    $conn->executeStatement('DELETE FROM messenger_messages WHERE id IN (' . implode(',', array_map('intval', $mine)) . ')');
                }

                $orders = 'SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s';
                $conn->executeStatement('DELETE FROM order_log WHERE order_id IN (SELECT id FROM (' . $orders . ') x)', ['s' => $like]);
                $conn->executeStatement('DELETE FROM order_item WHERE order_ref_id IN (SELECT id FROM (' . $orders . ') x)', ['s' => $like]);
                $conn->executeStatement('DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user_invitation WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE t FROM password_reset_token t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM product WHERE slug = :s', ['s' => 'queue-product-' . $this->suffix]);
                $conn->executeStatement('DELETE FROM client WHERE code = :c', ['c' => 'MSG-' . $this->suffix]);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- orders ---------------------------------------------------------------------

    public function testSubmittedOrderQueuesOneOrderCreatedMessage(): void
    {
        $orderId = $this->submitOrder();

        $created = $this->queuedFor(OrderCreatedMessage::class, $orderId);
        self::assertCount(1, $created);
        self::assertSame('create', $created[0]->getMetadata()['operation'] ?? null);
        self::assertSame($this->customer->getEmail(), $created[0]->getMetadata()['modifiedBy']['email'] ?? null);

        self::assertSame([], $this->queuedFor(OrderStatusChangedMessage::class, $orderId), 'a new order is announced once, as created');
    }

    public function testDraftQueuesNothingUntilItIsSubmitted(): void
    {
        $orderId = $this->createDraft();

        self::assertSame([], $this->queuedFor(OrderCreatedMessage::class, $orderId));
        self::assertSame([], $this->queuedFor(OrderStatusChangedMessage::class, $orderId));

        $edit = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->customer, ['notes' => 'still a draft']);
        self::assertSame(200, $edit['status'], json_encode($edit['body']));
        self::assertSame([], $this->queuedFor(OrderCreatedMessage::class, $orderId));

        $submit = $this->request('POST', '/api/v1/orders/' . $orderId . '/submit', $this->customer, []);
        self::assertContains($submit['status'], [200, 201], json_encode($submit['body']));

        $created = $this->queuedFor(OrderCreatedMessage::class, $orderId);
        self::assertCount(1, $created);
        self::assertSame('draft_submission', $created[0]->getMetadata()['operation'] ?? null);
        self::assertSame($this->customer->getEmail(), $created[0]->getMetadata()['modifiedBy']['email'] ?? null);
        self::assertSame([], $this->queuedFor(OrderStatusChangedMessage::class, $orderId), 'the submission is not announced a second time as a status change');
    }

    public function testDraftSubmittedThroughPatchIsAnnouncedLikeAnyOtherSubmission(): void
    {
        $orderId = $this->createDraft();

        $submit = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->customer, ['isDraft' => false]);
        self::assertSame(200, $submit['status'], json_encode($submit['body']));
        self::assertSame('new', $submit['body']['status'] ?? null);

        $created = $this->queuedFor(OrderCreatedMessage::class, $orderId);

        self::assertCount(1, $created);
        self::assertSame([], $this->queuedFor(OrderStatusChangedMessage::class, $orderId));
    }

    public function testStatusChangeQueuesOneMessageWithOldAndNewStatusAndTheActor(): void
    {
        $orderId = $this->submitOrder();

        $patch = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['status' => 'in_process']);
        self::assertSame(200, $patch['status'], json_encode($patch['body']));

        $changes = $this->queuedFor(OrderStatusChangedMessage::class, $orderId);
        self::assertCount(1, $changes);
        self::assertSame('new', $changes[0]->getOldStatus());
        self::assertSame('in_process', $changes[0]->getNewStatus());
        self::assertSame($this->admin->getEmail(), $changes[0]->getModifiedBy()['email'] ?? null);
        self::assertSame('Test Admin', $changes[0]->getModifiedByFullName());

        // A second transition queues a second message; an edit without a status change none.
        $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['notes' => 'no status change']);
        self::assertCount(1, $this->queuedFor(OrderStatusChangedMessage::class, $orderId));

        $cancel = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['status' => 'canceled', 'cancellationReason' => 'test']);
        self::assertSame(200, $cancel['status'], json_encode($cancel['body']));
        $changes = $this->queuedFor(OrderStatusChangedMessage::class, $orderId);
        self::assertCount(2, $changes);
        self::assertSame(['in_process', 'canceled'], [$changes[1]->getOldStatus(), $changes[1]->getNewStatus()]);
    }

    public function testRejectedStatusChangeQueuesNothing(): void
    {
        $orderId = $this->submitOrder();

        $patch = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->customer, ['status' => 'paid']);
        self::assertSame(403, $patch['status']);

        self::assertSame([], $this->queuedFor(OrderStatusChangedMessage::class, $orderId));
    }

    // --- invitation -----------------------------------------------------------------

    public function testInvitationQueuesOneUserInvitedMessage(): void
    {
        $email = 'invitee-' . $this->suffix . '@example.test';
        $response = $this->request('POST', '/api/v1/user_invitations', $this->admin, [
            'email' => $email,
            'firstName' => 'In',
            'lastName' => 'Vitee',
            'client' => '/api/v1/clients/' . $this->company->getId(),
        ]);
        self::assertSame(201, $response['status'], json_encode($response['body']));

        $invitation = $this->em->getRepository(UserInvitation::class)->findOneBy(['email' => $email]);
        self::assertNotNull($invitation);

        $ids = array_map(
            static fn (UserInvitedMessage $m): int => $m->getInvitationId(),
            $this->queued(UserInvitedMessage::class)
        );
        self::assertSame([$invitation->getId()], array_values(array_intersect($ids, [$invitation->getId()])));

        // A rejected invitation (duplicate) queues nothing more.
        $again = $this->request('POST', '/api/v1/user_invitations', $this->admin, [
            'email' => $email,
            'firstName' => 'In',
            'lastName' => 'Vitee',
            'client' => '/api/v1/clients/' . $this->company->getId(),
        ]);
        self::assertSame(400, $again['status'], json_encode($again['body']));
        self::assertCount(1, $this->ownQueueRows());
    }

    // --- directly sent e-mails ------------------------------------------------------

    public function testForgotPasswordQueuesTheResetMailForAKnownAccountOnly(): void
    {
        $known = $this->request('POST', '/api/auth/forgot-password', null, ['email' => $this->customer->getEmail()]);
        self::assertSame(200, $known['status'], json_encode($known['body']));

        $mails = $this->queuedMailsTo($this->customer->getEmail());
        self::assertCount(1, $mails);
        self::assertSame('Password Reset Request - Starlinger RECO', $mails[0]->getSubject());

        $stored = (string) $this->em->getConnection()->fetchOne(
            'SELECT token FROM password_reset_token WHERE user_id = :id',
            ['id' => $this->customer->getId()]
        );
        self::assertNotSame('', $stored);
        // The body is rendered by the worker: the queued mail carries template and context.
        self::assertInstanceOf(TemplatedEmail::class, $mails[0]);
        self::assertSame('emails/user/password_reset.html.twig', $mails[0]->getHtmlTemplate());
        // The link carries the token, the table only its SHA-256.
        self::assertSame(1, preg_match('#/reset-password\?token=([0-9a-f]{128})$#', (string) ($mails[0]->getContext()['resetUrl'] ?? ''), $link));
        self::assertSame(hash('sha256', $link[1]), $stored);

        $unknownAddress = 'nobody-' . $this->suffix . '@example.test';
        $unknown = $this->request('POST', '/api/auth/forgot-password', null, ['email' => $unknownAddress]);
        self::assertSame(200, $unknown['status']);
        self::assertSame($known['body'], $unknown['body'], 'same answer for known and unknown accounts');
        self::assertSame([], $this->queuedMailsTo($unknownAddress));
    }

    public function testAdminCreatedUserGetsAWelcomeMail(): void
    {
        $email = 'welcome-' . $this->suffix . '@example.test';
        $response = $this->request('POST', '/api/v1/users', $this->admin, [
            'email' => $email,
            'plainPassword' => 'Initial-Pass-1',
            'firstName' => 'Wel',
            'lastName' => 'Come',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/' . $this->company->getId(),
        ]);
        self::assertSame(201, $response['status'], json_encode($response['body']));

        $mails = $this->queuedMailsTo($email);
        self::assertCount(1, $mails);
        self::assertSame('Your Starlinger RECO account has been created', $mails[0]->getSubject());
        self::assertStringContainsString('/login', (string) $mails[0]->getHtmlBody());
        self::assertStringNotContainsString('Initial-Pass-1', (string) $mails[0]->getHtmlBody(), 'the password is never mailed');
    }

    // --- helpers --------------------------------------------------------------------

    private function createDraft(): int
    {
        $r = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => true,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 1]],
        ] + $this->placement($this->em, $this->company));
        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame('draft', $r['body']['status'] ?? null);

        return (int) $r['body']['id'];
    }

    private function submitOrder(): int
    {
        $r = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 2]],
        ] + $this->placement($this->em, $this->company));
        self::assertSame(201, $r['status'], json_encode($r['body']));

        return (int) $r['body']['id'];
    }

    /**
     * Messages queued since this test started, by row id.
     *
     * @return array<int, object>
     */
    private function queuedSinceStart(): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, body FROM messenger_messages WHERE id > :floor ORDER BY id',
            ['floor' => $this->queueFloor]
        );
        $serializer = new PhpSerializer();
        $messages = [];
        foreach ($rows as $row) {
            try {
                $messages[(int) $row['id']] = $serializer->decode(['body' => $row['body']])->getMessage();
            } catch (\Throwable) {
                // Not decodable here: someone else's row.
            }
        }

        return $messages;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter($this->queuedSinceStart(), static fn (object $m): bool => $m instanceof $class));
    }

    /**
     * @template T of OrderCreatedMessage|OrderStatusChangedMessage
     * @param class-string<T> $class
     * @return list<T>
     */
    private function queuedFor(string $class, int $orderId): array
    {
        return array_values(array_filter($this->queued($class), static fn (object $m): bool => $m->getOrderId() === $orderId));
    }

    /** @return list<Email> */
    private function queuedMailsTo(string $address): array
    {
        $mails = [];
        foreach ($this->queued(SendEmailMessage::class) as $message) {
            $email = $message->getMessage();
            if ($email instanceof Email && in_array($address, array_map(static fn ($a) => $a->getAddress(), $email->getTo()), true)) {
                $mails[] = $email;
            }
        }

        return $mails;
    }

    /**
     * Queue rows that belong to the fixtures of this test: messages about its orders
     * and invitations, and e-mails to its addresses.
     *
     * @return array<int, object>
     */
    private function ownQueueRows(): array
    {
        $conn = $this->em->getConnection();
        $like = '%-' . $this->suffix . '@example.test';
        $orderIds = array_map('intval', $conn->fetchFirstColumn('SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]));
        $invitationIds = array_map('intval', $conn->fetchFirstColumn('SELECT id FROM user_invitation WHERE email LIKE :s', ['s' => $like]));
        $marker = '-' . $this->suffix . '@example.test';

        return array_filter($this->queuedSinceStart(), static function (object $m) use ($orderIds, $invitationIds, $marker): bool {
            if ($m instanceof OrderCreatedMessage || $m instanceof OrderStatusChangedMessage) {
                return in_array($m->getOrderId(), $orderIds, true);
            }
            if ($m instanceof UserInvitedMessage) {
                return in_array($m->getInvitationId(), $invitationIds, true);
            }
            if ($m instanceof SendEmailMessage && $m->getMessage() instanceof Email) {
                foreach ($m->getMessage()->getTo() as $to) {
                    if (str_ends_with($to->getAddress(), $marker)) {
                        return true;
                    }
                }
            }

            return false;
        });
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

        return $user;
    }

    /** @return array{status:int, body:array<mixed>} */
    private function request(string $method, string $url, ?User $as, ?array $json = null): array
    {
        $this->em->clear();
        $server = [
            'HTTP_ACCEPT' => 'application/ld+json',
            'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)),
        ];
        if ($as !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        }
        if ($json !== null) {
            $server['CONTENT_TYPE'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
        }

        $this->client->request($method, $url, [], [], $server, $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
