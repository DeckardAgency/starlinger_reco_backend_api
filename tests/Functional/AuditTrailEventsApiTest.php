<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\RefreshToken;
use App\Entity\User;
use App\Entity\UserInvitation;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Audit records of the events SecurityAuditApiTest does not reach: password reset
 * (requested in all its outcomes, completed), invitation accepted, a successful
 * token refresh and rate-limit hits. Captured by the in-memory `audit_test` handler.
 *
 * The reset e-mails are queued on the shared transport; tearDown deletes exactly the
 * queued mails addressed to the fixtures of this test. Rate-limit buckets filled on
 * purpose are reset.
 */
final class AuditTrailEventsApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private TestHandler $audit;
    /** @var LogRecord[] audit records of every request of the current test */
    private array $seen = [];
    private string $suffix;
    private int $queueFloor;
    /** @var list<array{string, string}> limiter service id and key of every bucket filled on purpose */
    private array $filledBuckets = [];

    private Client $company;
    private User $admin;
    private User $customer;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->audit = self::getContainer()->get('monolog.handler.audit_test');
        $this->suffix = 'aud' . bin2hex(random_bytes(4));
        $this->queueFloor = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM messenger_messages');
        $this->filledBuckets = [];

        $this->company = (new Client())->setName('Audit Events ' . $this->suffix)->setCode('AUE-' . $this->suffix);
        $this->em->persist($this->company);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->em->flush();
        $this->audit->clear();
        $this->seen = [];
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->filledBuckets as [$limiter, $key]) {
                /** @var RateLimiterFactory $factory */
                $factory = self::getContainer()->get($limiter);
                $factory->create($key)->reset();
            }

            if (isset($this->em) && $this->em->isOpen()) {
                $this->em->clear();
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix . '@example.test';

                $mine = $this->ownQueuedMailIds();
                if ($mine !== []) {
                    $conn->executeStatement('DELETE FROM messenger_messages WHERE id IN (' . implode(',', $mine) . ')');
                }

                $conn->executeStatement('DELETE FROM refresh_tokens WHERE username LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user_invitation WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE t FROM password_reset_token t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM client WHERE code = :c', ['c' => 'AUE-' . $this->suffix]);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- password reset -------------------------------------------------------------

    public function testSelfServiceResetRequestIsAuditedWithItsOutcome(): void
    {
        $email = $this->customer->getEmail();

        $this->json('POST', '/api/auth/forgot-password', null, ['email' => $email]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->json('POST', '/api/auth/forgot-password', null, ['email' => $email]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $records = $this->records('password.reset.requested');
        self::assertCount(2, $records);
        self::assertSame(['link_sent', 'link_sent'], array_map(static fn (LogRecord $r) => $r->context['outcome'], $records));
        self::assertSame([0, 1], array_map(static fn (LogRecord $r) => $r->context['earlier_links_still_valid'], $records));
        foreach ($records as $record) {
            self::assertSame('self', $record->context['initiated_by']);
            self::assertSame($email, $record->context['identifier']);
            self::assertSame($this->customer->getId(), $record->context['target_user_id']);
            self::assertSame('anonymous', $record->context['actor']);
            self::assertNotEmpty($record->context['ip']);
        }
        self::assertNotSame($records[0]->context['token_id'], $records[1]->context['token_id'], 'a second request sends a new link');

        $this->assertNoResetTokenInTheLog();
    }

    public function testResetRequestForUnknownAndInactiveAccountsIsAuditedButAnsweredAlike(): void
    {
        $inactive = $this->makeUser('inactive', ['ROLE_CLIENT'], $this->company);
        $inactive->setIsActive(false);
        $this->em->flush();
        $unknown = 'nobody-' . $this->suffix . '@example.test';

        $this->json('POST', '/api/auth/forgot-password', null, ['email' => $unknown]);
        $unknownBody = $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->json('POST', '/api/auth/forgot-password', null, ['email' => $inactive->getEmail()]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame($unknownBody, $this->client->getResponse()->getContent(), 'no account-state oracle in the response');

        $records = $this->records('password.reset.requested');
        self::assertCount(2, $records);

        self::assertSame('unknown_account', $records[0]->context['outcome']);
        self::assertSame($unknown, $records[0]->context['identifier']);
        self::assertNull($records[0]->context['target_user_id']);

        self::assertSame('account_inactive', $records[1]->context['outcome']);
        self::assertSame($inactive->getId(), $records[1]->context['target_user_id']);
        self::assertSame(Level::Warning, $records[1]->level);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM password_reset_token WHERE user_id = :id',
            ['id' => $inactive->getId()]
        ), 'no token for an inactive account');
    }

    public function testAdminInitiatedResetAndItsCompletionAreAudited(): void
    {
        $this->json('POST', '/api/admin/users/' . $this->customer->getId() . '/request-password-reset', $this->admin, []);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');

        $requested = $this->records('password.reset.requested');
        self::assertCount(1, $requested);
        self::assertSame('admin', $requested[0]->context['initiated_by']);
        self::assertSame($this->customer->getEmail(), $requested[0]->context['target_email']);
        self::assertSame($this->customer->getId(), $requested[0]->context['target_user_id']);
        self::assertSame(['id' => $this->admin->getId(), 'email' => $this->admin->getEmail()], $requested[0]->context['actor']);
        self::assertArrayHasKey('expires_at', $requested[0]->context);

        $token = $this->resetTokenOf($this->customer);
        $this->json('POST', '/api/auth/reset-password', null, ['token' => $token, 'newPassword' => 'Brand-New-Pass-7']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');

        $completed = $this->records('password.reset.completed');
        self::assertCount(1, $completed);
        self::assertSame($this->customer->getEmail(), $completed[0]->context['target_email']);
        self::assertSame($this->customer->getId(), $completed[0]->context['target_user_id']);
        self::assertSame($requested[0]->context['token_id'], $completed[0]->context['token_id']);
        self::assertSame('anonymous', $completed[0]->context['actor']);

        $this->assertNoResetTokenInTheLog();
        self::assertStringNotContainsString('Brand-New-Pass-7', $this->dump());
        self::assertStringNotContainsString('$2y$', $this->dump());
        self::assertStringNotContainsString('$argon', $this->dump());
    }

    public function testFailedResetWritesNoCompletionRecord(): void
    {
        $this->json('POST', '/api/auth/forgot-password', null, ['email' => $this->customer->getEmail()]);
        $token = $this->resetTokenOf($this->customer);

        $this->json('POST', '/api/auth/reset-password', null, ['token' => $token, 'newPassword' => 'weak']);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        $this->json('POST', '/api/auth/reset-password', null, ['token' => str_repeat('0', 128), 'newPassword' => 'Brand-New-Pass-7']);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        self::assertSame([], $this->records('password.reset.completed'));
        self::assertSame([], $this->records('password.changed'));
    }

    // --- invitation -----------------------------------------------------------------

    public function testAcceptedInvitationIsAuditedWithoutItsTokenOrPassword(): void
    {
        $email = 'invitee-' . $this->suffix . '@example.test';
        $invitation = (new UserInvitation())->setEmail($email)->setFirstName('In')->setLastName('Vitee');
        $invitation->generateToken();
        $invitation->setDefaultExpiration(7);
        $invitation->setRoles(['ROLE_CLIENT']);
        $invitation->setClient($this->company);
        $invitation->setCreatedBy($this->admin);
        $this->em->persist($invitation);
        $this->em->flush();
        $token = (string) $invitation->getPlainToken();
        $invitationId = $invitation->getId();

        $this->json('POST', '/api/user_invitations/complete', null, ['token' => $token, 'password' => 'weak']);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->records('invitation.accepted'), 'a rejected completion is not an acceptance');

        $this->json('POST', '/api/user_invitations/complete', null, ['token' => $token, 'password' => 'Chosen-Pass-42']);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');

        $accepted = $this->records('invitation.accepted');
        self::assertCount(1, $accepted);
        $userId = (int) $this->em->getConnection()->fetchOne('SELECT id FROM user WHERE email = :e', ['e' => $email]);
        self::assertGreaterThan(0, $userId);
        self::assertSame($invitationId, $accepted[0]->context['invitation_id']);
        self::assertSame($email, $accepted[0]->context['target_email']);
        self::assertSame($userId, $accepted[0]->context['target_user_id']);
        self::assertSame('anonymous', $accepted[0]->context['actor']);

        $dump = $this->dump();
        self::assertStringNotContainsString($token, $dump);
        self::assertStringNotContainsString(substr($token, 0, 10), $dump);
        self::assertStringNotContainsString('Chosen-Pass-42', $dump);
    }

    // --- token refresh --------------------------------------------------------------

    public function testSuccessfulRefreshIsAuditedAsRefreshNotAsLogin(): void
    {
        $value = bin2hex(random_bytes(32));
        $token = new RefreshToken();
        $token->setRefreshToken($value);
        $token->setUsername($this->customer->getEmail());
        $token->setValid(new \DateTime('+1 day'));
        $this->em->persist($token);
        $this->em->flush();

        $this->json('POST', '/api/token/refresh', null, ['refresh_token' => $value], ['CONTENT_TYPE' => 'application/json']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [200, 204], $this->client->getResponse()->getContent() ?: '');

        $records = $this->records('token.refresh.success');
        self::assertCount(1, $records);
        self::assertSame($this->customer->getId(), $records[0]->context['target_user_id']);
        self::assertSame(['id' => $this->customer->getId(), 'email' => $this->customer->getEmail()], $records[0]->context['actor']);
        self::assertSame([], $this->records('login.success'));
        self::assertStringNotContainsString($value, $this->dump(), 'the refresh token must never reach the log');
    }

    // --- rate limits ----------------------------------------------------------------

    public function testForgotPasswordRateLimitHitIsAudited(): void
    {
        $ip = sprintf('198.51.100.%d', random_int(1, 254));
        $this->filledBuckets[] = ['limiter.sensitive_operations', 'forgot_' . $ip];
        $this->filledBuckets[] = ['limiter.api', 'api_ip_' . $ip];
        $payload = ['email' => 'nobody-' . $this->suffix . '@example.test'];

        for ($i = 1; $i <= 3; ++$i) {
            $this->json('POST', '/api/auth/forgot-password', null, $payload, ['REMOTE_ADDR' => $ip]);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'request ' . $i);
        }
        self::assertSame([], $this->records('rate_limit.exceeded'));

        $this->json('POST', '/api/auth/forgot-password', null, $payload, ['REMOTE_ADDR' => $ip]);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));

        $hits = $this->records('rate_limit.exceeded');
        self::assertCount(1, $hits);
        self::assertSame('forgot_password_ip', $hits[0]->context['limiter']);
        self::assertSame($ip, $hits[0]->context['ip']);
        self::assertSame('anonymous', $hits[0]->context['actor']);
        self::assertSame(Level::Warning, $hits[0]->level);
        self::assertCount(3, $this->records('password.reset.requested'), 'the blocked request never reaches the service');
    }

    public function testLoginIdentifierRateLimitHitIsAuditedWithTheIdentifier(): void
    {
        $identifier = 'stuffed-' . $this->suffix . '@example.test';
        $this->filledBuckets[] = ['limiter.login_username', 'login_' . $identifier];
        $payload = ['username' => $identifier, 'password' => 'Wrong-Password-1'];

        // Ten attempts per identifier are allowed, each from another address.
        for ($i = 1; $i <= 10; ++$i) {
            $this->json('POST', '/api/login_check', null, $payload, ['CONTENT_TYPE' => 'application/json']);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'attempt ' . $i);
        }

        $this->json('POST', '/api/login_check', null, $payload, ['CONTENT_TYPE' => 'application/json']);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());

        $hits = $this->records('rate_limit.exceeded');
        self::assertCount(1, $hits);
        self::assertSame('login_identifier', $hits[0]->context['limiter']);
        self::assertSame($identifier, $hits[0]->context['identifier']);
        self::assertCount(10, $this->records('login.failure'), 'the blocked attempt is not checked against the credentials');
        self::assertStringNotContainsString('Wrong-Password-1', $this->dump());
    }

    // --- helpers --------------------------------------------------------------------

    private function assertNoResetTokenInTheLog(): void
    {
        $tokens = $this->em->getConnection()->fetchFirstColumn(
            'SELECT t.token FROM password_reset_token t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :s',
            ['s' => '%-' . $this->suffix . '@example.test']
        );
        self::assertNotEmpty($tokens);
        // The tokens themselves (only in the links of the queued mails) and their stored hashes.
        foreach ($this->em->getConnection()->fetchFirstColumn(
            "SELECT body FROM messenger_messages WHERE body LIKE '%reset-password?token=%'"
        ) as $body) {
            if (preg_match_all('/token=([0-9a-f]{128})/', (string) $body, $links)) {
                array_push($tokens, ...$links[1]);
            }
        }
        foreach ($tokens as $token) {
            self::assertStringNotContainsString((string) $token, $this->dump(), 'the reset token must not be logged');
            self::assertStringNotContainsString(substr((string) $token, 0, 12), $this->dump(), 'not even a prefix of it');
        }
    }

    /** The token of the newest reset link queued for the user (only its hash is stored). */
    private function resetTokenOf(User $user): string
    {
        $bodies = $this->em->getConnection()->fetchFirstColumn(
            "SELECT body FROM messenger_messages WHERE body LIKE '%reset-password?token=%' ORDER BY id DESC"
        );
        foreach ($bodies as $body) {
            $message = (new PhpSerializer())->decode(['body' => $body])->getMessage();
            $mail = $message instanceof SendEmailMessage ? $message->getMessage() : null;
            if ($mail instanceof TemplatedEmail && $mail->getTo()[0]->getAddress() === $user->getEmail()
                && preg_match('/token=([0-9a-f]{128})/', (string) ($mail->getContext()['resetUrl'] ?? ''), $match)) {
                return $match[1];
            }
        }
        self::fail('No reset link was queued for ' . $user->getEmail());
    }

    /** @return int[] ids of queued e-mails addressed to the fixtures of this test */
    private function ownQueuedMailIds(): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, body FROM messenger_messages WHERE id > :floor',
            ['floor' => $this->queueFloor]
        );
        $serializer = new PhpSerializer();
        $marker = '-' . $this->suffix . '@example.test';
        $ids = [];
        foreach ($rows as $row) {
            try {
                $message = $serializer->decode(['body' => $row['body']])->getMessage();
            } catch (\Throwable) {
                continue;
            }
            if (!$message instanceof SendEmailMessage || !$message->getMessage() instanceof Email) {
                continue;
            }
            foreach ($message->getMessage()->getTo() as $to) {
                if (str_ends_with($to->getAddress(), $marker)) {
                    $ids[] = (int) $row['id'];
                    break;
                }
            }
        }

        return $ids;
    }

    /** @return LogRecord[] audit records of one event, in order */
    private function records(string $event): array
    {
        return array_values(array_filter(
            $this->seen,
            static fn (LogRecord $record): bool => $record->message === $event
        ));
    }

    /** Everything the audit channel received, as one searchable string. */
    private function dump(): string
    {
        return json_encode(array_map(
            static fn (LogRecord $record): array => ['message' => $record->message, 'context' => $record->context],
            $this->seen
        ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setRoles($roles);
        $user->setClient($client);
        $user->setPassword('not-used-in-tests');
        $this->em->persist($user);

        return $user;
    }

    private function json(string $method, string $url, ?User $as, ?array $json = null, array $server = []): void
    {
        $this->client->getCookieJar()->clear();
        $this->em->clear();
        $server += [
            'HTTP_ACCEPT' => 'application/ld+json',
            'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)),
        ];
        if ($as !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        }
        if ($json !== null) {
            $server += ['CONTENT_TYPE' => $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json'];
        }

        $this->client->request($method, $url, [], [], $server, $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);

        // The kernel resets Monolog handlers at the start of every request, so the
        // in-memory handler only ever holds the last request's records: collect them.
        array_push($this->seen, ...$this->audit->getRecords());
    }
}
