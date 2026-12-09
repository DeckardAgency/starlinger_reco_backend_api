<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\Support\FixturePassword;
use App\Entity\PasswordResetToken;
use App\Entity\User;
use App\Entity\UserInvitation;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Account recovery and onboarding over HTTP: the self-service and admin password
 * reset (request, token validation, reset) and the invitation flow (create, verify,
 * complete), including what an anonymous caller can learn from the answers.
 */
final class AuthResetInvitationApiTest extends WebTestCase
{
    use AuthFlowFixtures;

    private const GENERIC_RESET_ANSWER = [
        'success' => true,
        'message' => 'If an account with that email exists, you will receive a password reset link shortly.',
    ];

    protected function setUp(): void
    {
        $this->bootFixtures('ari');
    }

    protected function tearDown(): void
    {
        try {
            $this->removeFixtures();
        } finally {
            parent::tearDown();
        }
    }

    // --- password reset: request -------------------------------------------------

    public function testResetRequestAnswersTheSameForKnownUnknownAndInactiveAccounts(): void
    {
        $company = $this->makeClient('A');
        $known = $this->makeUser('known', ['ROLE_CLIENT'], $company);
        $known->setUsername('known-' . $this->suffix);
        $inactive = $this->makeUser('inactive', ['ROLE_CLIENT'], $company);
        $inactive->setIsActive(false);
        $this->em->flush();

        $answers = [];
        $seconds = [];
        foreach ([
            'known e-mail' => $known->getEmail(),
            'unknown e-mail' => $this->email('nobody'),
            'inactive account' => $inactive->getEmail(),
            'not an address' => "x' OR '1'='1",
        ] as $name => $identifier) {
            $started = microtime(true);
            $answers[$name] = $this->forgot($identifier);
            $seconds[$name] = microtime(true) - $started;
        }

        foreach ($answers as $name => $answer) {
            self::assertSame(200, $answer['status'], $name);
            self::assertSame(self::GENERIC_RESET_ANSWER, $answer['body'], $name);
            // Every answer takes at least the floor, so timing does not tell the cases apart.
            self::assertGreaterThanOrEqual(0.39, $seconds[$name], $name);
        }

        self::assertCount(1, $this->resetTokens($known));
        self::assertCount(0, $this->resetTokens($inactive), 'no link is issued for a deactivated account');
        self::assertCount(1, $this->queuedMailsTo($known->getEmail()));
        self::assertCount(0, $this->queuedMailsTo($inactive->getEmail()));
        self::assertCount(0, $this->queuedMailsTo($this->email('nobody')));
    }

    public function testResetRequestByUsernameMailsTheAccountAddress(): void
    {
        $user = $this->makeUser('alias', ['ROLE_CLIENT'], $this->makeClient('A'));
        $user->setUsername('alias-' . $this->suffix);
        $this->em->flush();

        $answer = $this->forgot('  alias-' . $this->suffix . ' ');

        self::assertSame(self::GENERIC_RESET_ANSWER, $answer['body']);
        $tokens = $this->resetTokens($user);
        self::assertCount(1, $tokens);

        $mails = $this->queuedMailsTo($user->getEmail());
        self::assertCount(1, $mails);
        self::assertSame('Password Reset Request - Starlinger RECO', $mails[0]->getSubject());
    }

    public function testRepeatedResetRequestSendsANewLinkAndKeepsTheEarlierOne(): void
    {
        $user = $this->makeUser('twice', ['ROLE_CLIENT'], $this->makeClient('A'));

        $this->forgot($user->getEmail());
        $this->forgot($user->getEmail());

        // Whichever mail the user opens works: both links stay valid.
        [$first, $second] = $this->linkTokensMailedTo($user->getEmail());
        self::assertNotSame($first, $second);
        self::assertSame(['pending', 'pending'], array_column($this->resetTokens($user), 'status'));
        foreach ([$first, $second] as $token) {
            self::assertTrue($this->call('POST', '/api/auth/validate-reset-token', ['token' => $token])['body']['valid']);
        }

        // Using one ends the other.
        self::assertSame(200, $this->reset($second, 'Brand-New-Pass-7')['status']);
        self::assertFalse($this->call('POST', '/api/auth/validate-reset-token', ['token' => $first])['body']['valid']);
    }

    public function testOnlyTheHashOfAResetTokenIsStored(): void
    {
        $user = $this->makeUser('hashed', ['ROLE_CLIENT'], $this->makeClient('A'));
        $this->forgot($user->getEmail());

        [$token] = $this->linkTokensMailedTo($user->getEmail());
        $stored = $this->resetTokens($user)[0]['token'];
        self::assertSame(hash('sha256', $token), $stored);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM password_reset_token WHERE token = :t',
            ['t' => $token]
        ), 'the token the link carries is nowhere in the table');
    }

    /** @return iterable<string, array{string}> */
    public static function resetRequestsWithoutAnIdentifier(): iterable
    {
        yield 'empty object' => ['{}'];
        yield 'empty string' => ['{"email":""}'];
        yield 'null' => ['{"email":null}'];
        yield 'malformed json' => ['{"email":'];
    }

    #[DataProvider('resetRequestsWithoutAnIdentifier')]
    public function testResetRequestWithoutAnIdentifierIsABadRequest(string $raw): void
    {
        $answer = $this->call('POST', '/api/auth/forgot-password', null, [], [], $raw);

        self::assertSame(400, $answer['status']);
        self::assertSame(['error' => 'Email or username is required'], $answer['body']);
    }

    public function testResetRequestWithANonStringIdentifierIsNotAServerError(): void
    {
        $status = $this->statusOf('/api/auth/forgot-password', ['email' => ['a@example.test']]);

        self::assertContains($status, [200, 400]);
    }

    public function testResetEndpointsIgnoreAStaleSessionCookie(): void
    {
        $user = $this->makeUser('cookie', ['ROLE_CLIENT'], $this->makeClient('A'));
        $stale = ['BEARER' => 'stale.access.cookie'];

        $requested = $this->call('POST', '/api/auth/forgot-password', ['email' => $user->getEmail()], $stale, ['HTTP_ORIGIN' => self::ALLOWED_ORIGIN]);
        self::assertSame(200, $requested['status']);

        [$token] = $this->linkTokensMailedTo($user->getEmail());
        $validated = $this->call('POST', '/api/auth/validate-reset-token', ['token' => $token], $stale);
        self::assertSame(200, $validated['status']);
        self::assertTrue($validated['body']['valid']);
    }

    // --- password reset: token validation -----------------------------------------

    public function testValidTokenIsConfirmedWithAMaskedAddress(): void
    {
        $user = $this->makeUser('masked', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeResetToken($user);

        $answer = $this->call('POST', '/api/auth/validate-reset-token', ['token' => $token]);

        self::assertSame(200, $answer['status']);
        self::assertSame(['valid', 'email', 'expiresAt'], array_keys($answer['body']));
        self::assertTrue($answer['body']['valid']);
        self::assertNotSame($user->getEmail(), $answer['body']['email'], 'the full address is not disclosed');
        self::assertStringContainsString('*', $answer['body']['email']);
        self::assertStringEndsWith('@example.test', $answer['body']['email']);
        self::assertEqualsWithDelta(time() + 3600, strtotime($answer['body']['expiresAt']), 60, 'a link lives one hour');
    }

    public function testUnknownExpiredUsedAndRevokedTokensAreAllJustInvalid(): void
    {
        $user = $this->makeUser('dead', ['ROLE_CLIENT'], $this->makeClient('A'));
        $tokens = [
            'unknown' => bin2hex(random_bytes(64)),
            'expired' => $this->makeResetToken($user, expiresAt: '-1 minute'),
            'used' => $this->makeResetToken($user, status: PasswordResetToken::STATUS_USED),
            'revoked' => $this->makeResetToken($user, status: PasswordResetToken::STATUS_REVOKED),
        ];

        foreach ($tokens as $name => $token) {
            $answer = $this->call('POST', '/api/auth/validate-reset-token', ['token' => $token]);
            self::assertSame(200, $answer['status'], $name);
            self::assertSame(['valid' => false, 'error' => 'Invalid or expired token'], $answer['body'], $name);
        }
    }

    // --- password reset: reset ----------------------------------------------------

    public function testResetChangesThePasswordConsumesTheTokenAndRevokesSessions(): void
    {
        $user = $this->makeUser('reset', ['ROLE_CLIENT'], $this->makeClient('A'));
        $this->makeRefreshToken($user);
        $this->makeRefreshToken($user);
        $token = $this->makeResetToken($user);

        $answer = $this->reset($token, 'Brand-New-Pass-7');

        self::assertSame(200, $answer['status']);
        self::assertSame(['success' => true, 'message' => 'Password has been reset successfully'], $answer['body']);
        self::assertSame([], $answer['cookies'], 'a reset does not log the caller in');
        self::assertSame(0, $this->countRefreshTokens($user), 'every refresh token of the account is revoked');

        $row = $this->resetTokens($user)[0];
        self::assertSame('used', $row['status']);
        self::assertNotNull($row['used_at']);

        self::assertSame(401, $this->login($user->getEmail(), self::PASSWORD)['status'], 'the old password is dead');
        self::assertSame(204, $this->login($user->getEmail(), 'Brand-New-Pass-7')['status']);

        // The link is single use.
        $again = $this->reset($token, 'Another-Pass-8');
        self::assertSame(400, $again['status']);
        self::assertSame(['error' => 'Invalid or expired password reset token.'], $again['body']);
        self::assertTrue($this->passwordIs($user, 'Brand-New-Pass-7'));
        self::assertSame(['valid' => false, 'error' => 'Invalid or expired token'], $this->call('POST', '/api/auth/validate-reset-token', ['token' => $token])['body']);
    }

    /** @return iterable<string, array{string, string}> password and a fragment of the expected explanation */
    public static function weakPasswords(): iterable
    {
        yield 'too short' => ['Short1a', '8'];
        yield 'no uppercase' => [FixturePassword::DEV_DEFAULT, 'uppercase'];
        yield 'no lowercase' => ['RECOUSER123!', 'lowercase'];
        yield 'no digit' => ['No-Digits-Here', 'number'];
        yield 'too long' => [str_repeat('Aa1', 34), '100'];
        yield 'blank' => ['', 'blank'];
    }

    #[DataProvider('weakPasswords')]
    public function testWeakPasswordIsRejectedAndLeavesTheTokenUsable(string $password, string $expectedFragment): void
    {
        $user = $this->makeUser('weak', ['ROLE_CLIENT'], $this->makeClient('A'));
        $this->makeRefreshToken($user);
        $token = $this->makeResetToken($user);

        $answer = $this->reset($token, $password);

        self::assertSame(400, $answer['status']);
        self::assertSame('Password validation failed', $answer['body']['error']);
        self::assertNotEmpty($answer['body']['details']);
        self::assertStringContainsStringIgnoringCase($expectedFragment, implode(' ', $answer['body']['details']));
        self::assertSame('pending', $this->resetTokens($user)[0]['status'], 'a rejected password does not burn the link');
        self::assertSame(self::$passwordHash, $this->reload($user)->getPassword());
        self::assertSame(1, $this->countRefreshTokens($user));
    }

    public function testResetWithDeadTokensFailsWithoutSayingWhy(): void
    {
        $user = $this->makeUser('probe', ['ROLE_CLIENT'], $this->makeClient('A'));
        $tokens = [
            'unknown' => bin2hex(random_bytes(64)),
            'expired' => $this->makeResetToken($user, expiresAt: '-1 minute'),
            'used' => $this->makeResetToken($user, status: PasswordResetToken::STATUS_USED),
            'revoked' => $this->makeResetToken($user, status: PasswordResetToken::STATUS_REVOKED),
        ];

        foreach ($tokens as $name => $token) {
            $answer = $this->reset($token, 'Brand-New-Pass-7');
            self::assertSame(400, $answer['status'], $name);
            self::assertSame(['error' => 'Invalid or expired password reset token.'], $answer['body'], $name);
        }
        self::assertSame(self::$passwordHash, $this->reload($user)->getPassword());
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteResetBodies(): iterable
    {
        yield 'no token' => ['{"newPassword":"Brand-New-Pass-7"}'];
        yield 'no password' => ['{"token":"abc"}'];
        yield 'empty object' => ['{}'];
        yield 'malformed json' => ['{"token":'];
    }

    #[DataProvider('incompleteResetBodies')]
    public function testIncompleteResetBodyIsABadRequest(string $raw): void
    {
        $answer = $this->call('POST', '/api/auth/reset-password', null, [], [], $raw);

        self::assertSame(400, $answer['status']);
        self::assertSame(['error' => 'Token and newPassword are required'], $answer['body']);
    }

    public function testResetWithNonStringFieldsIsNotAServerError(): void
    {
        $user = $this->makeUser('typed', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeResetToken($user);

        $statuses = [
            'array token' => $this->statusOf('/api/auth/reset-password', ['token' => [$token], 'newPassword' => 'Brand-New-Pass-7']),
            'array password' => $this->statusOf('/api/auth/reset-password', ['token' => $token, 'newPassword' => ['Brand-New-Pass-7']]),
        ];

        self::assertSame(self::$passwordHash, $this->reload($user)->getPassword());
        foreach ($statuses as $name => $status) {
            self::assertSame(400, $status, $name);
        }
    }

    // --- password reset: started by an admin ---------------------------------------

    public function testAdminStartsAResetAndIsToldWhenItCompletes(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $target = $this->makeUser('target', ['ROLE_CLIENT'], $this->makeClient('A'));
        $url = '/api/admin/users/' . $target->getId() . '/request-password-reset';

        $first = $this->asUser($admin, 'POST', $url, []);
        self::assertSame(200, $first['status']);
        self::assertSame(['success', 'message', 'expiresAt'], array_keys($first['body']));
        self::assertStringNotContainsString($this->resetTokens($target)[0]['token'], json_encode($first['body'], JSON_THROW_ON_ERROR), 'the token goes to the mailbox only');
        self::assertCount(1, $this->queuedMailsTo($target->getEmail()));

        // A second request by an admin replaces the first link.
        [$firstToken] = $this->linkTokensMailedTo($target->getEmail());
        self::assertSame(200, $this->asUser($admin, 'POST', $url, [])['status']);
        $rows = $this->resetTokens($target);
        self::assertCount(2, $rows);
        self::assertSame(['pending', 'revoked'], array_column($rows, 'status'), 'newest first');
        self::assertFalse($this->call('POST', '/api/auth/validate-reset-token', ['token' => $firstToken])['body']['valid']);

        $secondToken = $this->linkTokensMailedTo($target->getEmail())[1];
        self::assertSame(200, $this->reset($secondToken, 'Brand-New-Pass-7')['status']);
        $notices = $this->queuedMailsTo($admin->getEmail());
        self::assertCount(1, $notices);
        self::assertSame('Password Reset Completed - Starlinger RECO', $notices[0]->getSubject());

        $history = $this->asUser($admin, 'GET', '/api/admin/users/' . $target->getId() . '/password-reset-history');
        self::assertSame(200, $history['status']);
        self::assertSame(2, $history['body']['totalResets']);
        self::assertSame($target->getEmail(), $history['body']['user']['email']);
        self::assertSame($admin->getEmail(), $history['body']['history'][0]['createdBy']['email']);
        self::assertEqualsCanonicalizing(['used', 'revoked'], array_column($history['body']['history'], 'status'));
        $raw = json_encode($history['body'], JSON_THROW_ON_ERROR);
        foreach ($rows as $row) {
            self::assertStringNotContainsString($row['token'], $raw, 'the history never shows a token');
        }
    }

    public function testAdminResetIsLimitedToThreePerHourAndUser(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $target = $this->makeUser('target', ['ROLE_CLIENT'], $this->makeClient('A'));
        $url = '/api/admin/users/' . $target->getId() . '/request-password-reset';

        for ($i = 1; $i <= 3; ++$i) {
            self::assertSame(200, $this->asUser($admin, 'POST', $url, [])['status'], 'request ' . $i);
        }

        $fourth = $this->asUser($admin, 'POST', $url, []);
        self::assertSame(400, $fourth['status']);
        self::assertSame(['error' => 'Unable to initiate a password reset for this user.'], $fourth['body']);
        self::assertCount(3, $this->resetTokens($target));
        self::assertCount(3, $this->queuedMailsTo($target->getEmail()));
    }

    public function testAdminResetRefusesInactiveAndUnknownUsers(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $inactive = $this->makeUser('inactive', ['ROLE_CLIENT'], $this->makeClient('A'));
        $inactive->setIsActive(false);
        $this->em->flush();
        $maxId = (int) $this->em->getConnection()->fetchOne('SELECT MAX(id) FROM user');

        $refused = $this->asUser($admin, 'POST', '/api/admin/users/' . $inactive->getId() . '/request-password-reset', []);
        self::assertSame(400, $refused['status']);
        self::assertCount(0, $this->resetTokens($inactive));

        self::assertSame(404, $this->asUser($admin, 'POST', '/api/admin/users/' . ($maxId + 100000) . '/request-password-reset', [])['status']);
        self::assertSame(404, $this->asUser($admin, 'GET', '/api/admin/users/' . ($maxId + 100000) . '/password-reset-history')['status']);
    }

    /** @return iterable<string, array{string[]}> */
    public static function nonAdminRoles(): iterable
    {
        yield 'customer' => [['ROLE_CLIENT']];
        yield 'client admin' => [['ROLE_CLIENT_ADMIN']];
    }

    /** @param string[] $roles */
    #[DataProvider('nonAdminRoles')]
    public function testOnlyAdminsUseTheAdminResetEndpoints(array $roles): void
    {
        $company = $this->makeClient('A');
        $caller = $this->makeUser('caller', $roles, $company);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $company);
        $base = '/api/admin/users/' . $colleague->getId();

        self::assertSame(403, $this->asUser($caller, 'POST', $base . '/request-password-reset', [])['status']);
        self::assertSame(403, $this->asUser($caller, 'GET', $base . '/password-reset-history')['status']);
        self::assertSame(401, $this->call('POST', $base . '/request-password-reset', [])['status']);
        self::assertCount(0, $this->resetTokens($colleague));
    }

    // --- invitations: create ------------------------------------------------------

    public function testAdminInvitesAUserAndTheTokenStaysOutOfTheResponse(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $company = $this->makeClient('A');

        $created = $this->invite($admin, 'new', ['ROLE_CLIENT_ADMIN'], $company->getId());

        self::assertSame(201, $created['status'], json_encode($created['body']));
        self::assertSame($this->email('new'), $created['body']['email']);
        self::assertSame('pending', $created['body']['status']);
        self::assertContains('ROLE_CLIENT_ADMIN', $created['body']['roles']);
        self::assertArrayNotHasKey('token', $created['body']);

        $invitation = $this->invitation('new');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $invitation->getToken(), 'only the SHA-256 is stored');
        self::assertStringNotContainsString((string) $invitation->getToken(), json_encode($created['body'], JSON_THROW_ON_ERROR));
        self::assertSame($company->getId(), $invitation->getClient()?->getId());
        self::assertSame($admin->getId(), $invitation->getCreatedBy()?->getId());
        self::assertEqualsWithDelta(time() + 7 * 86400, $invitation->getExpiresAt()->getTimestamp(), 120, 'an invitation lives seven days');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('new')]), 'no account before acceptance');
    }

    public function testClientAdminInvitesIntoTheOwnCompanyOnly(): void
    {
        $companyA = $this->makeClient('A');
        $companyB = $this->makeClient('B');
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $companyA);

        // Naming another company is refused like a missing id: its IRI does not resolve for a customer.
        $foreign = $this->invite($clientAdmin, 'colleague', ['ROLE_CLIENT'], $companyB->getId());
        self::assertSame(400, $foreign['status'], json_encode($foreign['body']));
        self::assertNull($this->invitation('colleague'));

        // Without a company in the body the invitation lands in the inviter's company.
        $created = $this->invite($clientAdmin, 'colleague', ['ROLE_CLIENT'], null);
        self::assertSame(201, $created['status'], json_encode($created['body']));
        self::assertSame($companyA->getId(), $this->invitation('colleague')->getClient()?->getId());
    }

    /** @return iterable<string, array{string[]}> */
    public static function rolesAClientAdminMayNotGrant(): iterable
    {
        yield 'admin' => [['ROLE_ADMIN']];
        yield 'admin next to a customer role' => [['ROLE_CLIENT', 'ROLE_ADMIN']];
        yield 'client agent' => [['ROLE_USER_CLIENT_AGENT']];
        yield 'finance' => [['ROLE_FINANCE']];
        yield 'client agent next to a customer role' => [['ROLE_CLIENT', 'ROLE_USER_CLIENT_AGENT']];
    }

    public function testRoleThatDoesNotExistIsRejectedForEveryInviter(): void
    {
        $company = $this->makeClient('A');
        $inviters = [
            'client admin' => $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $company),
            'admin' => $this->makeUser('admin', ['ROLE_ADMIN'], null),
        ];

        foreach ($inviters as $label => $inviter) {
            $answer = $this->invite($inviter, 'climber', ['ROLE_CLIENT', 'ROLE_SUPER_ADMIN'], $company->getId());

            self::assertSame(422, $answer['status'], $label . ': ' . json_encode($answer['body']));
            self::assertSame(['roles'], array_column($answer['body']['violations'] ?? [], 'propertyPath'), $label);
            self::assertNull($this->invitation('climber'), $label);
        }
    }

    /** @param string[] $roles */
    #[DataProvider('rolesAClientAdminMayNotGrant')]
    public function testClientAdminCannotGrantRolesAboveTheirOwn(array $roles): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->makeClient('A'));

        $answer = $this->invite($clientAdmin, 'climber', $roles, null);

        self::assertSame(400, $answer['status'], json_encode($answer['body']));
        self::assertStringContainsString('not allowed to grant', json_encode($answer['body'], JSON_THROW_ON_ERROR));
        self::assertNull($this->invitation('climber'));
    }

    /** @return iterable<string, array{string[]}> */
    public static function rolesThatMayNotInvite(): iterable
    {
        yield 'customer' => [['ROLE_CLIENT']];
        yield 'client agent' => [['ROLE_CLIENT', 'ROLE_USER_CLIENT_AGENT']];
    }

    public function testAFinanceAccountIsCreatedWithoutAPasswordAndNeverInvited(): void
    {
        $company = $this->makeClient('A');
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);

        // An invitation would ask for a password the account can never use.
        $invited = $this->invite($admin, 'finance', ['ROLE_FINANCE'], $company->getId());
        self::assertSame(400, $invited['status'], json_encode($invited['body']));
        self::assertStringContainsString('cannot log in', (string) $invited['body']['detail']);
        self::assertNull($this->invitation('finance'));

        // Created directly, it needs no password; one nobody knows is stored.
        $created = $this->asUser($admin, 'POST', '/api/v1/users', [
            'email' => $this->email('finance'),
            'firstName' => 'Fin',
            'lastName' => 'Ance',
            'roles' => ['ROLE_FINANCE'],
            'client' => '/api/v1/clients/' . $company->getId(),
        ]);
        self::assertSame(201, $created['status'], json_encode($created['body']));
        $this->em->clear();
        $finance = $this->em->getRepository(User::class)->findOneBy(['email' => $this->email('finance')]);
        self::assertNotNull($finance?->getPassword());
        self::assertSame(401, $this->login($this->email('finance'), self::PASSWORD)['status']);

        // Every account that logs in still needs one.
        $customer = $this->asUser($admin, 'POST', '/api/v1/users', [
            'email' => $this->email('customer'),
            'firstName' => 'Cus',
            'lastName' => 'Tomer',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/' . $company->getId(),
        ]);
        self::assertSame(422, $customer['status'], json_encode($customer['body']));
        self::assertSame('plainPassword', $customer['body']['violations'][0]['propertyPath'] ?? null);
    }

    /** @param string[] $roles */
    #[DataProvider('rolesThatMayNotInvite')]
    public function testOnlyClientAdminsAndAdminsInvite(array $roles): void
    {
        $caller = $this->makeUser('caller', $roles, $this->makeClient('A'));

        self::assertSame(403, $this->invite($caller, 'guest', ['ROLE_CLIENT'], null)['status']);
        self::assertNull($this->invitation('guest'));
    }

    public function testAnonymousCallerCannotInvite(): void
    {
        $answer = $this->call('POST', '/api/v1/user_invitations', [
            'email' => $this->email('guest'),
            'firstName' => 'Guest',
            'lastName' => 'Person',
        ], [], ['CONTENT_TYPE' => 'application/ld+json']);

        self::assertSame(401, $answer['status']);
        self::assertNull($this->invitation('guest'));
    }

    public function testInvitingAnExistingAccountOrTwiceIsRefused(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $company = $this->makeClient('A');
        $this->makeUser('member', ['ROLE_CLIENT'], $company);

        $existing = $this->invite($admin, 'member', ['ROLE_CLIENT'], $company->getId());
        self::assertSame(400, $existing['status']);
        self::assertNull($this->invitation('member'));

        self::assertSame(201, $this->invite($admin, 'once', ['ROLE_CLIENT'], $company->getId())['status']);
        $twice = $this->invite($admin, 'once', ['ROLE_CLIENT'], $company->getId());
        self::assertSame(400, $twice['status']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM user_invitation WHERE email = :e',
            ['e' => $this->email('once')]
        ));
    }

    public function testCompanyAtItsUserLimitCannotInvite(): void
    {
        $company = $this->makeClient('A');
        $company->setMaxActiveUsers(1);
        $this->em->flush();
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $company);

        $answer = $this->invite($clientAdmin, 'overflow', ['ROLE_CLIENT'], null);

        self::assertSame(400, $answer['status'], json_encode($answer['body']));
        self::assertStringContainsString('maximum number of active users', json_encode($answer['body'], JSON_THROW_ON_ERROR));
        self::assertNull($this->invitation('overflow'));
    }

    public function testInvitationCannotBeCompletedOnceTheCompanyIsFull(): void
    {
        $company = $this->makeClient('A');
        $company->setMaxActiveUsers(1);
        $this->em->flush();
        // Invited while there was room; the seat was taken before the invitee answered.
        $token = $this->makeInvitation('late', UserInvitation::STATUS_PENDING, '+7 days', ['ROLE_USER', 'ROLE_CLIENT'], $company->getId());
        $this->makeUser('seated', ['ROLE_CLIENT'], $company);

        $answer = $this->complete($token, 'Brand-New-Pass-7');

        self::assertSame(409, $answer['status'], json_encode($answer['body']));
        self::assertStringContainsString('maximum number of active users', (string) ($answer['body']['error'] ?? ''));
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('late')]));
        self::assertSame(UserInvitation::STATUS_PENDING, $this->invitation('late')->getStatus());
    }

    public function testNewUserForACompanyAtItsUserLimitIsRefused(): void
    {
        $company = $this->makeClient('A');
        $company->setMaxActiveUsers(1);
        $this->em->flush();
        $this->makeUser('seated', ['ROLE_CLIENT'], $company);
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);

        $payload = [
            'email' => $this->email('extra'),
            'plainPassword' => 'Brand-New-Pass-7',
            'firstName' => 'Extra',
            'lastName' => 'Person',
            'roles' => ['ROLE_CLIENT'],
            'client' => '/api/v1/clients/' . $company->getId(),
        ];
        $answer = $this->asUser($admin, 'POST', '/api/v1/users', $payload);

        self::assertSame(422, $answer['status'], json_encode($answer['body']));
        self::assertStringContainsString('maximum limit of 1 active users', (string) json_encode($answer['body']));
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('extra')]));

        // An inactive account takes no seat.
        $inactive = $this->asUser($admin, 'POST', '/api/v1/users', ['isActive' => false] + $payload);
        self::assertSame(201, $inactive['status'], json_encode($inactive['body']));
    }

    // --- invitations: verify ------------------------------------------------------

    public function testPendingInvitationIsVerifiedWithoutLeakingMoreThanTheName(): void
    {
        $token = $this->makeInvitation('fresh');

        // A stale session cookie in the invitee's browser must not get in the way.
        $answer = $this->call('POST', '/api/user_invitations/verify', ['token' => $token], ['BEARER' => 'stale.access.cookie']);

        self::assertSame(200, $answer['status']);
        self::assertSame([
            'valid' => true,
            'email' => $this->email('fresh'),
            'firstName' => 'Invited',
            'lastName' => 'Person',
        ], $answer['body']);
    }

    public function testUnknownExpiredCompletedAndRevokedInvitationsLookTheSame(): void
    {
        $tokens = [
            'unknown' => bin2hex(random_bytes(64)),
            'expired' => $this->makeInvitation('expired', expiresAt: '-1 minute'),
            'completed' => $this->makeInvitation('completed', status: UserInvitation::STATUS_COMPLETED),
            'revoked' => $this->makeInvitation('revoked', status: UserInvitation::STATUS_REVOKED),
            'marked expired' => $this->makeInvitation('swept', status: UserInvitation::STATUS_EXPIRED),
        ];

        foreach ($tokens as $name => $token) {
            $verify = $this->call('POST', '/api/user_invitations/verify', ['token' => $token]);
            self::assertSame(404, $verify['status'], $name);
            self::assertSame(['valid' => false, 'error' => 'This invitation link is invalid or has expired.'], $verify['body'], $name);

            $complete = $this->complete($token, 'Brand-New-Pass-7');
            self::assertSame(400, $complete['status'], $name);
            self::assertSame(['error' => 'This invitation link is invalid or has expired.'], $complete['body'], $name);
        }

        foreach (['expired', 'completed', 'revoked', 'swept'] as $tag) {
            self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email($tag)]), $tag);
        }
    }

    // --- invitations: complete ----------------------------------------------------

    public function testInvitationIntoASwitchedOffCompanyCannotBeCompleted(): void
    {
        $company = $this->makeClient('A');
        $token = $this->makeInvitation('late', roles: ['ROLE_USER', 'ROLE_CLIENT'], clientId: $company->getId());
        $this->em->getConnection()->executeStatement(
            'UPDATE client SET is_active = 0, is_archived = 1 WHERE id = :id',
            ['id' => $company->getId()]
        );

        $answer = $this->complete($token, 'Brand-New-Pass-7');

        self::assertSame(403, $answer['status'], json_encode($answer['body']));
        $this->em->clear();
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('late')]));
        self::assertSame(UserInvitation::STATUS_PENDING, $this->invitation('late')->getStatus(), 'it can be completed once the company is back');
    }

    public function testCompletingAnInvitationCreatesTheAccountOnce(): void
    {
        $company = $this->makeClient('A');
        $token = $this->makeInvitation('joiner', roles: ['ROLE_USER', 'ROLE_CLIENT_ADMIN'], clientId: $company->getId());

        $answer = $this->complete($token, 'Brand-New-Pass-7');

        self::assertSame(201, $answer['status'], json_encode($answer['body']));
        self::assertSame(['success' => true], $answer['body']);
        self::assertSame([], $answer['cookies'], 'acceptance does not log the invitee in');

        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $this->email('joiner')]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('Invited', $user->getFirstName());
        self::assertSame('Person', $user->getLastName());
        self::assertContains('ROLE_CLIENT_ADMIN', $user->getRoles());
        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame($company->getId(), $user->getClient()?->getId());
        self::assertTrue($user->getIsActive());
        self::assertNotSame('Brand-New-Pass-7', $user->getPassword(), 'the password is stored hashed');

        $invitation = $this->invitation('joiner');
        self::assertSame(UserInvitation::STATUS_COMPLETED, $invitation->getStatus());
        self::assertNotNull($invitation->getCompletedAt());

        self::assertSame(204, $this->login($this->email('joiner'), 'Brand-New-Pass-7')['status']);

        // The link is single use.
        $again = $this->complete($token, 'Another-Pass-8');
        self::assertSame(400, $again['status']);
        self::assertSame(404, $this->call('POST', '/api/user_invitations/verify', ['token' => $token])['status']);
        self::assertTrue($this->passwordIs($user, 'Brand-New-Pass-7'));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM user WHERE email = :e', ['e' => $this->email('joiner')]));
    }

    #[DataProvider('weakPasswords')]
    public function testWeakPasswordDoesNotCompleteAnInvitation(string $password, string $expectedFragment): void
    {
        $token = $this->makeInvitation('picky');

        $answer = $this->complete($token, $password);

        self::assertSame(400, $answer['status']);
        self::assertSame('Password validation failed', $answer['body']['error']);
        self::assertStringContainsStringIgnoringCase($expectedFragment, implode(' ', $answer['body']['details']));
        self::assertSame(UserInvitation::STATUS_PENDING, $this->invitation('picky')->getStatus(), 'the invitation can still be completed');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('picky')]));
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteCompletionBodies(): iterable
    {
        yield 'no token' => ['{"password":"Brand-New-Pass-7"}'];
        yield 'no password' => ['{"token":"abc"}'];
        yield 'empty object' => ['{}'];
        yield 'malformed json' => ['{"token":'];
    }

    #[DataProvider('incompleteCompletionBodies')]
    public function testIncompleteCompletionBodyIsABadRequest(string $raw): void
    {
        $answer = $this->call('POST', '/api/user_invitations/complete', null, [], [], $raw);

        self::assertSame(400, $answer['status']);
        self::assertSame(['error' => 'Token and password are required.'], $answer['body']);
    }

    public function testCompletionWithNonStringFieldsIsNotAServerError(): void
    {
        $token = $this->makeInvitation('typed');

        $statuses = [
            'array token' => $this->statusOf('/api/user_invitations/complete', ['token' => [$token], 'password' => 'Brand-New-Pass-7']),
            'array password' => $this->statusOf('/api/user_invitations/complete', ['token' => $token, 'password' => ['Brand-New-Pass-7']]),
        ];

        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('typed')]));
        self::assertSame(UserInvitation::STATUS_PENDING, $this->invitation('typed')->getStatus());
        foreach ($statuses as $name => $status) {
            self::assertSame(400, $status, $name);
        }
    }

    public function testCompletionForAnAddressThatGotAnAccountMeanwhileIsAConflict(): void
    {
        $company = $this->makeClient('A');
        $token = $this->makeInvitation('raced', clientId: $company->getId());
        $existing = $this->makeUser('raced', ['ROLE_CLIENT'], $company);

        $answer = $this->complete($token, 'Brand-New-Pass-7');

        self::assertSame(409, $answer['status']);
        self::assertSame(UserInvitation::STATUS_COMPLETED, $this->invitation('raced')->getStatus(), 'the link is closed');
        self::assertSame(self::$passwordHash, $this->reload($existing)->getPassword(), 'the existing account keeps its password');
    }

    public function testRevokedInvitationCanNoLongerBeUsed(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $token = $this->makeInvitation('withdrawn');
        $id = $this->invitation('withdrawn')->getId();

        self::assertSame(204, $this->asUser($admin, 'DELETE', '/api/v1/user_invitations/' . $id)['status']);

        self::assertSame(404, $this->call('POST', '/api/user_invitations/verify', ['token' => $token])['status']);
        self::assertSame(400, $this->complete($token, 'Brand-New-Pass-7')['status']);
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->email('withdrawn')]));
    }

    // --- helpers ----------------------------------------------------------------

    /** @return array{status:int, body:array<mixed>, cookies:array<string, \Symfony\Component\HttpFoundation\Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag} */
    private function forgot(string $identifier): array
    {
        return $this->call('POST', '/api/auth/forgot-password', ['email' => $identifier]);
    }

    /** @return array{status:int, body:array<mixed>, cookies:array<string, \Symfony\Component\HttpFoundation\Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag} */
    private function reset(string $token, string $password): array
    {
        return $this->call('POST', '/api/auth/reset-password', ['token' => $token, 'newPassword' => $password]);
    }

    /** @return array{status:int, body:array<mixed>, cookies:array<string, \Symfony\Component\HttpFoundation\Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag} */
    private function complete(string $token, string $password): array
    {
        return $this->call('POST', '/api/user_invitations/complete', ['token' => $token, 'password' => $password]);
    }

    /**
     * Status of an anonymous POST. An uncaught error or a PHP warning raised while
     * handling the request counts as 500, which is what a production client gets.
     *
     * @param array<string, mixed> $json
     */
    private function statusOf(string $url, array $json): int
    {
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        }, E_WARNING | E_NOTICE);
        try {
            $status = $this->call('POST', $url, $json)['status'];
        } catch (\Throwable) {
            $status = 500;
        } finally {
            restore_error_handler();
        }

        return $warned ? 500 : $status;
    }

    /**
     * @param string[] $roles
     *
     * @return array{status:int, body:array<mixed>, cookies:array<string, \Symfony\Component\HttpFoundation\Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag}
     */
    private function invite(User $as, string $tag, array $roles, ?int $clientId): array
    {
        $payload = [
            'email' => $this->email($tag),
            'firstName' => 'Invited',
            'lastName' => 'Person',
            'roles' => $roles,
        ];
        if ($clientId !== null) {
            $payload['client'] = '/api/v1/clients/' . $clientId;
        }

        return $this->asUser($as, 'POST', '/api/v1/user_invitations', $payload);
    }

    private function invitation(string $tag): ?UserInvitation
    {
        $this->em->clear();

        return $this->em->getRepository(UserInvitation::class)->findOneBy(['email' => $this->email($tag)]);
    }

    /**
     * Stores an invitation directly and returns its token.
     *
     * @param string[] $roles
     */
    private function makeInvitation(
        string $tag,
        string $status = UserInvitation::STATUS_PENDING,
        string $expiresAt = '+7 days',
        array $roles = ['ROLE_USER', 'ROLE_CLIENT'],
        ?int $clientId = null,
    ): string {
        $inviter = $this->em->getRepository(User::class)->findOneBy(['email' => $this->email('inviter')])
            ?? $this->makeUser('inviter', ['ROLE_ADMIN'], null);

        $invitation = new UserInvitation();
        $invitation->setEmail($this->email($tag));
        $invitation->setFirstName('Invited');
        $invitation->setLastName('Person');
        $invitation->setRoles($roles);
        $invitation->setCreatedBy($inviter);
        $invitation->generateToken();
        $invitation->setExpiresAt(new \DateTime($expiresAt));
        $invitation->setStatus($status);
        if ($clientId !== null) {
            $invitation->setClient($this->em->find(\App\Entity\Client::class, $clientId));
        }
        $this->em->persist($invitation);
        $this->em->flush();

        return (string) $invitation->getPlainToken();
    }

    /** Stores a reset token directly and returns its value. */
    private function makeResetToken(User $user, string $status = PasswordResetToken::STATUS_PENDING, string $expiresAt = '+1 hour'): string
    {
        $managed = $this->em->find(User::class, $user->getId());
        $token = new PasswordResetToken();
        $token->setUser($managed);
        $token->setCreatedBy($managed);
        $token->setExpiresAt(new \DateTime($expiresAt));
        $token->setStatus($status);
        $this->em->persist($token);
        $this->em->flush();

        return (string) $token->getPlainToken();
    }

    /** @return list<array<string, mixed>> reset tokens of a user, newest first */
    private function resetTokens(User $user): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT token, status, used_at, expires_at FROM password_reset_token WHERE user_id = :id ORDER BY id DESC',
            ['id' => $user->getId()]
        );
    }

    private function passwordIs(User $user, string $plain): bool
    {
        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->reload($user), $plain);
    }

    /**
     * The tokens of the reset links mailed to an address, oldest first. Only their hash
     * is stored, so the mail is where a test, like the user, finds them.
     *
     * @return list<string>
     */
    private function linkTokensMailedTo(string $address): array
    {
        $tokens = [];
        foreach ($this->queuedMailsTo($address) as $mail) {
            // A queued templated mail is rendered when it is sent: the link is in its context.
            $text = $mail instanceof TemplatedEmail ? (string) ($mail->getContext()['resetUrl'] ?? '') : (string) $mail->getHtmlBody();
            if (preg_match('/[?&]token=([0-9a-f]{128})/', $text, $match)) {
                $tokens[] = $match[1];
            }
        }

        return $tokens;
    }
}
