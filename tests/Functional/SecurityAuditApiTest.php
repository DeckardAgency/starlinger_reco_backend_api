<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\User;
use App\Entity\UserInvitation;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Health probe, response security headers and the security audit trail (the `audit`
 * Monolog channel, captured here by the in-memory `audit_test` handler).
 */
final class SecurityAuditApiTest extends WebTestCase
{
    private const PASSWORD = 'Correct-Horse-9';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private TestHandler $audit;
    /** @var LogRecord[] audit records of every request of the current test */
    private array $seen = [];
    private string $suffix;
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
        $this->suffix = bin2hex(random_bytes(4));

        $this->company = (new Client())->setName('Audit ' . $this->suffix)->setCode('AU-' . $this->suffix);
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
            if (isset($this->em) && $this->em->isOpen()) {
                $this->em->clear();
                $like = '%-' . $this->suffix . '@example.test';
                $this->em->createQuery('DELETE App\Entity\RefreshToken r WHERE r.username LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\UserInvitation i WHERE i.email LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\User u WHERE u.email LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\Client c WHERE c.code LIKE :code')
                    ->setParameter('code', 'AU-' . $this->suffix . '%')->execute();
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- health -------------------------------------------------------------------

    public function testHealthEndpointIsPublicAndReportsDatabaseFailedMessagesAndAbasAttention(): void
    {
        // A stale auth cookie must not matter either (the endpoint has no firewall).
        $this->client->request('GET', '/health', [], [], ['HTTP_COOKIE' => 'BEARER=not-a-jwt']);
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode(), $response->getContent() ?: '');
        $body = json_decode($response->getContent() ?: 'null', true);
        self::assertSame(['status', 'db', 'failedMessages', 'erpAttention', 'oldestWaitingMessageSeconds'], array_keys($body), 'nothing but the documented fields');
        // "degraded" when failed messages or orders for abas wait in the shared test data.
        self::assertContains($body['status'], ['ok', 'degraded']);
        self::assertTrue($body['db']);
        self::assertTrue($body['failedMessages'] === null || is_int($body['failedMessages']));
        self::assertIsInt($body['erpAttention']);
    }

    // --- security headers -----------------------------------------------------------

    public function testSecurityHeadersArePresent(): void
    {
        foreach (['/health', '/api/me', '/api/v1/docs'] as $url) {
            $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'text/html,application/json']);
            $headers = $this->client->getResponse()->headers;

            self::assertSame('nosniff', $headers->get('X-Content-Type-Options'), $url);
            self::assertSame('DENY', $headers->get('X-Frame-Options'), $url);
            self::assertSame('no-referrer', $headers->get('Referrer-Policy'), $url);
            self::assertFalse($headers->has('Strict-Transport-Security'), $url . ': no HSTS over plain HTTP');
            self::assertFalse($headers->has('Content-Security-Policy'), $url . ': no CSP (would break the docs page)');
        }

        // The docs page itself still renders.
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/health', [], [], ['HTTPS' => 'on']);
        self::assertSame('max-age=31536000', $this->client->getResponse()->headers->get('Strict-Transport-Security'));
    }

    // --- audit trail ----------------------------------------------------------------

    public function testFailedLoginWritesAnAuditRecord(): void
    {
        $this->json('POST', '/api/login_check', null, [
            'username' => $this->customer->getEmail(),
            'password' => 'Wrong-Password-1',
        ], ['REMOTE_ADDR' => '203.0.113.77', 'CONTENT_TYPE' => 'application/json']);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $records = $this->records('login.failure');
        self::assertCount(1, $records);
        $context = $records[0]->context;
        self::assertSame('login.failure', $context['event']);
        self::assertSame('anonymous', $context['actor']);
        self::assertSame($this->customer->getId(), $context['target_user_id']);
        self::assertSame('203.0.113.77', $context['ip']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $context['timestamp']));
        self::assertSame($this->customer->getEmail(), $context['identifier']);
        self::assertSame('bad_credentials', $context['reason']);
        self::assertSame('audit', $records[0]->channel);

        self::assertStringNotContainsString('Wrong-Password-1', $this->dump(), 'the password must never reach the log');
    }

    public function testLockoutIsAudited(): void
    {
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->json('POST', '/api/login_check', null, [
                'username' => $this->customer->getEmail(),
                'password' => 'Wrong-Password-' . $attempt,
            ], ['CONTENT_TYPE' => 'application/json']);
            self::assertSame(401, $this->client->getResponse()->getStatusCode());
        }

        self::assertCount(5, $this->records('login.failure'));
        $locked = $this->records('account.locked');
        self::assertCount(1, $locked);
        self::assertSame($this->customer->getId(), $locked[0]->context['target_user_id']);
        self::assertSame(5, $locked[0]->context['failed_attempts']);

        // The next attempt, even with the right password, is refused and audited as such.
        $this->json('POST', '/api/login_check', null, [
            'username' => $this->customer->getEmail(),
            'password' => self::PASSWORD,
        ], ['CONTENT_TYPE' => 'application/json']);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('account_locked', $this->records('login.failure')[5]->context['reason']);
    }

    public function testDataExportIsAudited(): void
    {
        $this->json('GET', '/api/users/export/excel', $this->admin);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $exports = $this->records('data.export');
        self::assertCount(1, $exports);
        self::assertSame('users_excel', $exports[0]->context['export']);
        self::assertSame($this->admin->getId(), $exports[0]->context['actor']['id']);

        // A refused export is not an export.
        $this->json('GET', '/api/users/export/excel', $this->customer);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->records('data.export'));
    }

    public function testSuccessfulLoginAndLogoutAreAudited(): void
    {
        $this->json('POST', '/api/login_check', null, [
            'username' => $this->customer->getEmail(),
            'password' => self::PASSWORD,
        ], ['REMOTE_ADDR' => '203.0.113.78', 'CONTENT_TYPE' => 'application/json']);
        self::assertTrue($this->client->getResponse()->isSuccessful(), $this->client->getResponse()->getContent() ?: '');

        $login = $this->records('login.success');
        self::assertCount(1, $login);
        self::assertSame(['id' => $this->customer->getId(), 'email' => $this->customer->getEmail()], $login[0]->context['actor']);

        $this->client->getCookieJar()->clear();
        $this->json('POST', '/api/token/refresh/logout', $this->customer, []);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->records('logout'));

        self::assertStringNotContainsString(self::PASSWORD, $this->dump());
    }

    public function testFailedRefreshIsAudited(): void
    {
        $this->json('POST', '/api/token/refresh', null, ['refresh_token' => 'no-such-refresh-token-value'], ['CONTENT_TYPE' => 'application/json']);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        self::assertCount(1, $this->records('token.refresh.failure'));
        self::assertStringNotContainsString('no-such-refresh-token-value', $this->dump(), 'the token must never reach the log');
    }

    public function testUserLifecycleRoleActiveAndPasswordChangesAreAudited(): void
    {
        $email = 'created-' . $this->suffix . '@example.test';
        $this->json('POST', '/api/v1/users', $this->admin, [
            'email' => $email,
            'plainPassword' => 'Initial-Pass-1',
            'firstName' => 'Cre',
            'lastName' => 'Ated',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/' . $this->company->getId(),
        ]);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');
        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $created = $this->records('user.created');
        self::assertCount(1, $created);
        self::assertSame($id, $created[0]->context['target_user_id']);
        self::assertSame($this->admin->getId(), $created[0]->context['actor']['id']);

        $this->json('PATCH', '/api/v1/users/' . $id, $this->admin, [
            'roles' => ['ROLE_CLIENT_ADMIN'],
            'isActive' => false,
            'plainPassword' => 'Admin-Set-Pass-2',
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');

        $roles = $this->records('user.roles_changed');
        self::assertCount(1, $roles);
        self::assertSame(['ROLE_CLIENT'], $roles[0]->context['old_roles']);
        self::assertSame(['ROLE_CLIENT_ADMIN'], $roles[0]->context['new_roles']);

        $active = $this->records('user.active_changed');
        self::assertCount(1, $active);
        self::assertTrue($active[0]->context['old_is_active']);
        self::assertFalse($active[0]->context['new_is_active']);

        $password = $this->records('password.changed');
        self::assertCount(1, $password);
        self::assertSame('admin_set', $password[0]->context['mode']);
        self::assertSame($id, $password[0]->context['target_user_id']);

        $this->json('DELETE', '/api/v1/users/' . $id, $this->admin);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        $deleted = $this->records('user.deleted');
        self::assertCount(1, $deleted);
        self::assertSame($id, $deleted[0]->context['target_user_id']);

        // Own password change is recorded as such.
        $this->json('PATCH', '/api/v1/users/' . $this->customer->getId(), $this->customer, [
            'plainPassword' => 'Self-Chosen-Pass-3',
            'currentPassword' => self::PASSWORD,
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');
        self::assertSame('self', $this->records('password.changed')[1]->context['mode'] ?? null);

        $dump = $this->dump();
        foreach (['Initial-Pass-1', 'Admin-Set-Pass-2', 'Self-Chosen-Pass-3', self::PASSWORD, '$2y$', '$argon'] as $secret) {
            self::assertStringNotContainsString($secret, $dump, 'no password or hash in the audit log');
        }
    }

    public function testMovingAUserAndChangingItsLoginIdentifiersAreAudited(): void
    {
        $other = (new Client())->setName('Audit other ' . $this->suffix)->setCode('AU-' . $this->suffix . '-O');
        $this->em->persist($other);
        $this->em->flush();
        $oldEmail = $this->customer->getEmail();
        $newEmail = 'moved-' . $this->suffix . '@example.test';

        $this->json('PATCH', '/api/v1/users/' . $this->customer->getId(), $this->admin, [
            'client' => '/api/v1/clients/' . $other->getId(),
            'email' => $newEmail,
            'username' => 'moved-' . $this->suffix,
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $moved = $this->records('user.client_changed');
        self::assertCount(1, $moved);
        self::assertSame($this->admin->getId(), $moved[0]->context['actor']['id']);
        self::assertSame($this->customer->getId(), $moved[0]->context['target_user_id']);
        self::assertSame($this->company->getId(), $moved[0]->context['old_client_id']);
        self::assertSame($other->getId(), $moved[0]->context['new_client_id']);

        $email = $this->records('user.email_changed');
        self::assertCount(1, $email);
        self::assertSame([$oldEmail, $newEmail], [$email[0]->context['old_email'], $email[0]->context['new_email']]);

        $username = $this->records('user.username_changed');
        self::assertCount(1, $username);
        self::assertNull($username[0]->context['old_username']);
        self::assertSame('moved-' . $this->suffix, $username[0]->context['new_username']);
    }

    public function testCompanyRecordsAndAgentLinksAreAudited(): void
    {
        $code = 'AU-' . $this->suffix . '-G';
        $this->json('POST', '/api/v1/clients', $this->admin, ['name' => 'Audit agent ' . $this->suffix, 'code' => $code]);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $agentId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['id'];

        $created = $this->records('client.created');
        self::assertCount(1, $created);
        self::assertSame($this->admin->getId(), $created[0]->context['actor']['id']);
        self::assertSame([$agentId, $code], [$created[0]->context['client_id'], $created[0]->context['client_code']]);

        $managed = '/api/v1/clients/' . $this->company->getId();
        $this->json('PATCH', '/api/v1/clients/' . $agentId, $this->admin, ['isClientAgent' => true, 'managedClients' => [$managed]]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $changed = $this->records('client.changed');
        self::assertCount(1, $changed);
        self::assertSame(['isClientAgent'], $changed[0]->context['fields']);
        self::assertSame(['isClientAgent' => ['old' => false, 'new' => true]], $changed[0]->context['values']);

        $this->json('PATCH', '/api/v1/clients/' . $agentId, $this->admin, ['managedClients' => []]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $links = $this->records('client.managed_clients_changed');
        self::assertCount(2, $links);
        self::assertSame([[$this->company->getId()], []], [$links[0]->context['added_client_ids'], $links[0]->context['removed_client_ids']]);
        self::assertSame([[], [$this->company->getId()]], [$links[1]->context['added_client_ids'], $links[1]->context['removed_client_ids']]);
        self::assertSame($this->admin->getId(), $links[1]->context['actor']['id']);

        $this->json('DELETE', '/api/v1/clients/' . $agentId, $this->admin);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $deleted = $this->records('client.deleted');
        self::assertCount(1, $deleted);
        self::assertSame([$agentId, $code], [$deleted[0]->context['client_id'], $deleted[0]->context['client_code']]);
    }

    public function testRefusedRequestsAreAuditedWithTheAccountAndTheAddress(): void
    {
        // A customer tries to make itself an administrator.
        $this->json('PATCH', '/api/v1/users/' . $this->customer->getId(), $this->customer, ['roles' => ['ROLE_ADMIN']]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $denied = $this->records('access.denied');
        self::assertCount(1, $denied);
        self::assertSame($this->customer->getId(), $denied[0]->context['actor']['id']);
        self::assertSame(403, $denied[0]->context['status']);
        self::assertSame('PATCH', $denied[0]->context['method']);
        self::assertNotEmpty($denied[0]->context['ip']);

        // A cross-site login is refused before the firewall: no account, but the address.
        $this->json('POST', '/api/login_check', null, ['username' => $this->customer->getEmail(), 'password' => self::PASSWORD], ['HTTP_ORIGIN' => 'https://attacker.example']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $csrf = $this->records('access.denied');
        self::assertCount(2, $csrf);
        self::assertSame('anonymous', $csrf[1]->context['actor']);
        self::assertNotEmpty($csrf[1]->context['ip']);

        // A customer walking through order ids leaves a trace with its account.
        $this->json('GET', '/api/v1/orders/2147483000', $this->customer);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $probe = $this->records('access.not_found');
        self::assertCount(1, $probe);
        self::assertSame($this->customer->getId(), $probe[0]->context['actor']['id']);
    }

    public function testInvitationIsAuditedWithoutItsToken(): void
    {
        $email = 'invitee-' . $this->suffix . '@example.test';
        $this->json('POST', '/api/v1/user_invitations', $this->admin, [
            'email' => $email,
            'firstName' => 'In',
            'lastName' => 'Vitee',
            'client' => '/api/v1/clients/' . $this->company->getId(),
        ]);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');

        $invitation = $this->em->getRepository(UserInvitation::class)->findOneBy(['email' => $email]);
        self::assertNotNull($invitation);
        // Only the hash is stored; the token itself travels in the queued mail message.
        $queued = (string) $this->em->getConnection()->fetchOne(
            "SELECT body FROM messenger_messages WHERE body LIKE '%UserInvitedMessage%' ORDER BY id DESC LIMIT 1"
        );
        self::assertSame(1, preg_match('/[0-9a-f]{128}/', $queued, $match), 'the queued message carries the token');
        $token = $match[0];
        self::assertSame(hash('sha256', $token), $invitation->getToken());

        $created = $this->records('invitation.created');
        self::assertCount(1, $created);
        self::assertSame($invitation->getId(), $created[0]->context['invitation_id']);

        self::assertNotEmpty($this->seen);
        self::assertStringNotContainsString($token, $this->dump(), 'the invitation token must not be logged');
        self::assertStringNotContainsString(substr($token, 0, 10), $this->dump(), 'not even a prefix of it');
    }

    // --- helpers --------------------------------------------------------------------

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

    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setRoles($roles);
        $user->setClient($client);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);

        return $user;
    }

    private function json(string $method, string $url, ?User $as, ?array $json = null, array $server = []): void
    {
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
