<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Session flows over HTTP: login by e-mail and by username, failures that reveal
 * nothing, lockout and its expiry, the login rate limiters, token refresh, logout
 * and the /api/me profile for each role.
 *
 * Logins verify a real password hash, which makes this class slower than the ones
 * that mint a JWT directly.
 */
final class AuthFlowsApiTest extends WebTestCase
{
    use AuthFlowFixtures;

    protected function setUp(): void
    {
        $this->bootFixtures('afl');
    }

    protected function tearDown(): void
    {
        try {
            $this->removeFixtures();
        } finally {
            parent::tearDown();
        }
    }

    // --- login ------------------------------------------------------------------

    public function testLoginByEmailIssuesHttpOnlyCookiesAndNoTokenInTheBody(): void
    {
        $user = $this->makeUser('login', ['ROLE_CLIENT'], $this->makeClient('A'));

        $response = $this->login($user->getEmail(), self::PASSWORD);

        self::assertSame(204, $response['status']);
        self::assertSame([], $response['body'], 'the token must not travel in the response body');

        self::assertArrayHasKey('BEARER', $response['cookies']);
        $bearer = $response['cookies']['BEARER'];
        self::assertTrue($bearer->isHttpOnly());
        self::assertSame('/', $bearer->getPath());
        self::assertSame('lax', $bearer->getSameSite());
        self::assertCount(3, explode('.', (string) $bearer->getValue()), 'the cookie carries a JWT');
        self::assertGreaterThan(time(), $bearer->getExpiresTime());
        self::assertLessThanOrEqual(time() + 15 * 60 + 5, $bearer->getExpiresTime(), 'an access cookie lives 15 minutes');

        self::assertArrayHasKey('refresh_token', $response['cookies']);
        $refresh = $response['cookies']['refresh_token'];
        self::assertTrue($refresh->isHttpOnly());
        self::assertSame('/api/token/refresh', $refresh->getPath(), 'the refresh cookie is only sent to the refresh endpoint');
        self::assertSame(1, $this->countRefreshTokens($user));

        // The cookie alone authenticates the next request.
        $me = $this->call('GET', '/api/me', null, ['BEARER' => (string) $bearer->getValue()]);
        self::assertSame(200, $me['status']);
        self::assertSame($user->getEmail(), $me['body']['email']);
    }

    public function testLoginByUsernameResolvesTheSameAccount(): void
    {
        $user = $this->makeUser('named', ['ROLE_CLIENT'], $this->makeClient('A'));
        $user->setUsername('named-' . $this->suffix);
        $this->em->flush();

        $response = $this->login('named-' . $this->suffix, self::PASSWORD);

        self::assertSame(204, $response['status']);
        $me = $this->call('GET', '/api/me', null, ['BEARER' => (string) $response['cookies']['BEARER']->getValue()]);
        self::assertSame($user->getEmail(), $me['body']['email']);
        self::assertSame('named-' . $this->suffix, $me['body']['username']);
    }

    public function testWrongPasswordAndUnknownAccountAnswerIdentically(): void
    {
        $user = $this->makeUser('known', ['ROLE_CLIENT'], $this->makeClient('A'));
        $user->setUsername('known-' . $this->suffix);
        $this->em->flush();

        $wrongByEmail = $this->login($user->getEmail(), 'Wrong-Password-1');
        $wrongByUsername = $this->login('known-' . $this->suffix, 'Wrong-Password-1');
        $unknown = $this->login($this->email('nobody'), 'Wrong-Password-1');

        foreach ([$wrongByEmail, $wrongByUsername, $unknown] as $response) {
            self::assertSame(401, $response['status']);
            self::assertSame(['code' => 401, 'message' => 'Invalid credentials.'], $response['body']);
            self::assertSame([], $response['cookies'], 'a failed login sets no cookie');
        }
        self::assertSame(0, $this->countRefreshTokens($user));
    }

    /** @return iterable<string, array{string}> */
    public static function brokenLoginBodies(): iterable
    {
        yield 'no password' => ['{"username":"{address}"}'];
        yield 'no username' => ['{"password":"Correct-Horse-9"}'];
        yield 'empty object' => ['{}'];
        yield 'malformed json' => ['{"username":'];
        yield 'array for username' => ['{"username":["a"],"password":"Correct-Horse-9"}'];
        yield 'number for password' => ['{"username":"{address}","password":12345678}'];
    }

    #[DataProvider('brokenLoginBodies')]
    public function testBrokenLoginBodyIsAClientErrorWithoutCookies(string $raw): void
    {
        // A fixed identifier would fill its per-identifier bucket over repeated runs.
        $raw = str_replace('{address}', $this->email('someone'), $raw);
        $this->willFill('limiter.login_username', 'login_' . $this->email('someone'));

        $response = $this->call('POST', '/api/login_check', null, [], [], $raw);

        self::assertContains($response['status'], [400, 401], $raw);
        self::assertSame([], $response['cookies']);
    }

    // --- lockout ----------------------------------------------------------------

    public function testFiveFailuresLockTheAccountUntilTheLockExpires(): void
    {
        $user = $this->makeUser('lock', ['ROLE_CLIENT'], $this->makeClient('A'));

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::assertSame(401, $this->login($user->getEmail(), 'Wrong-Password-1')['status']);
            $state = $this->reload($user);
            self::assertSame($attempt, $state->getFailedLoginAttempts());
            self::assertFalse($state->isLocked(), 'not locked after ' . $attempt . ' failures');
        }

        $fifth = $this->login($user->getEmail(), 'Wrong-Password-1');
        self::assertSame(401, $fifth['status']);
        self::assertSame('Invalid credentials.', $fifth['body']['message'], 'the response does not announce the lock');

        $locked = $this->reload($user);
        self::assertTrue($locked->isLocked());
        $minutes = ($locked->getLockedUntil()->getTimestamp() - time()) / 60;
        self::assertEqualsWithDelta(30, $minutes, 1, 'the lock lasts thirty minutes');

        $correct = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(401, $correct['status'], 'the correct password does not open a locked account');
        self::assertSame($fifth['body'], $correct['body']);

        // Lock expired: the same credentials work again and the counter starts over.
        $this->reload($user)->setLockedUntil(new \DateTime('-1 minute'));
        $this->em->flush();

        self::assertSame(204, $this->login($user->getEmail(), self::PASSWORD)['status']);
        self::assertSame(0, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testSuccessfulLoginClearsEarlierFailures(): void
    {
        $user = $this->makeUser('clear', ['ROLE_CLIENT'], $this->makeClient('A'));
        $user->setFailedLoginAttempts(3);
        $this->em->flush();

        self::assertSame(204, $this->login($user->getEmail(), self::PASSWORD)['status']);

        self::assertSame(0, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testLoginRecordsTheLastLoginAndARefreshDoesNot(): void
    {
        $user = $this->makeUser('seen', ['ROLE_CLIENT'], $this->makeClient('A'));
        $stored = $this->reload($user);
        self::assertNull($stored->getLastLoginAt());
        $updatedAt = $stored->getUpdatedAt();
        $before = time() - 1; // the column keeps whole seconds

        $login = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(204, $login['status']);

        $stored = $this->reload($user);
        self::assertNotNull($stored->getLastLoginAt());
        self::assertGreaterThanOrEqual($before, $stored->getLastLoginAt()->getTimestamp());
        self::assertEquals($updatedAt, $stored->getUpdatedAt(), 'a login is no change of the account');

        // A refresh keeps an open session going; it is not a login.
        $this->em->getConnection()->executeStatement(
            'UPDATE `user` SET last_login_at = :at WHERE id = :id',
            ['at' => '2026-01-02 03:04:05', 'id' => $user->getId()]
        );
        $refreshed = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => (string) $login['cookies']['refresh_token']->getValue()]);
        self::assertContains($refreshed['status'], [200, 204]);
        self::assertSame('2026-01-02 03:04:05', $this->reload($user)->getLastLoginAt()?->format('Y-m-d H:i:s'));
    }

    public function testOnlyAdministratorsSeeTheLastLogin(): void
    {
        $user = $this->makeUser('seen', ['ROLE_CLIENT_ADMIN'], $this->makeClient('A'));
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->em->getConnection()->executeStatement(
            'UPDATE `user` SET last_login_at = :at WHERE id = :id',
            ['at' => '2026-01-02 03:04:05', 'id' => $user->getId()]
        );

        $asAdmin = $this->asUser($admin, 'GET', '/api/v1/users/' . $user->getId());
        self::assertSame(200, $asAdmin['status']);
        self::assertStringStartsWith('2026-01-02T03:04:05', (string) $asAdmin['body']['lastLoginAt']);

        $asSelf = $this->asUser($user, 'GET', '/api/v1/users/' . $user->getId());
        self::assertSame(200, $asSelf['status']);
        self::assertArrayNotHasKey('lastLoginAt', $asSelf['body']);
    }

    public function testFailuresOlderThanFifteenMinutesNoLongerCount(): void
    {
        $user = $this->makeUser('stale', ['ROLE_CLIENT'], $this->makeClient('A'));
        $this->em->getConnection()->executeStatement(
            'UPDATE user SET failed_login_attempts = 4, last_failed_login_at = :at WHERE id = :id',
            ['at' => (new \DateTime('-20 minutes'))->format('Y-m-d H:i:s'), 'id' => $user->getId()]
        );

        self::assertSame(401, $this->login($user->getEmail(), 'Wrong-Password-1')['status']);

        $state = $this->reload($user);
        self::assertSame(1, $state->getFailedLoginAttempts(), 'the old failures are forgotten, this one counts');
        self::assertFalse($state->isLocked());
    }

    // --- rate limiting ----------------------------------------------------------

    public function testSixthLoginFromOneAddressWithinAMinuteIsThrottled(): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $this->willFill('limiter.login', $ip);
        for ($i = 1; $i <= 6; ++$i) {
            $this->willFill('limiter.login_username', 'login_' . $this->email('ghost' . $i));
        }

        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame(401, $this->login($this->email('ghost' . $i), 'Wrong-Password-1', $ip)['status'], 'attempt ' . $i);
        }

        $throttled = $this->login($this->email('ghost6'), 'Wrong-Password-1', $ip);
        self::assertSame(429, $throttled['status']);
        self::assertTrue($throttled['headers']->has('Retry-After'));
        self::assertGreaterThan(0, (int) $throttled['headers']->get('Retry-After'));
        self::assertLessThanOrEqual(120, (int) $throttled['headers']->get('Retry-After'));
        self::assertSame([], $throttled['cookies']);

        // Another address is not affected.
        self::assertSame(401, $this->login($this->email('ghost6'), 'Wrong-Password-1')['status']);
    }

    public function testThrottledAddressIsRefusedEvenWithValidCredentials(): void
    {
        $user = $this->makeUser('behind', ['ROLE_CLIENT'], $this->makeClient('A'));
        $ip = '198.51.100.' . random_int(1, 254);
        $this->willFill('limiter.login', $ip);
        for ($i = 1; $i <= 5; ++$i) {
            $this->willFill('limiter.login_username', 'login_' . $this->email('noise' . $i));
            $this->login($this->email('noise' . $i), 'Wrong-Password-1', $ip);
        }

        self::assertSame(429, $this->login($user->getEmail(), self::PASSWORD, $ip)['status']);
        self::assertSame(0, $this->countRefreshTokens($user), 'no session is created behind the limiter');
        self::assertSame(0, $this->reload($user)->getFailedLoginAttempts(), 'a throttled request is not a failed login');
    }

    public function testEleventhLoginForOneIdentifierIsThrottledAcrossAddresses(): void
    {
        $identifier = $this->email('stuffed');
        $this->willFill('limiter.login_username', 'login_' . $identifier);

        for ($i = 1; $i <= 10; ++$i) {
            self::assertSame(401, $this->login($identifier, 'Wrong-Password-1')['status'], 'attempt ' . $i);
        }

        // The identifier is compared case-insensitively, so changing case opens no new bucket.
        $throttled = $this->login(strtoupper($identifier), 'Wrong-Password-1');
        self::assertSame(429, $throttled['status']);
        self::assertGreaterThan(0, (int) $throttled['headers']->get('Retry-After'));
    }

    public function testAnEncodedLoginPathIsThrottledLikeThePlainOne(): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $this->willFill('limiter.login', $ip);
        for ($i = 1; $i <= 6; ++$i) {
            $this->willFill('limiter.login_username', 'login_' . $this->email('encoded' . $i));
        }

        foreach (['/api/login_check', '/api/login%5Fcheck', '/%61pi/login_check', '/api/login_check', '/%61pi/login%5Fcheck'] as $i => $path) {
            $answer = $this->call('POST', $path, ['username' => $this->email('encoded' . ($i + 1)), 'password' => 'Wrong-Password-1'], [], ['REMOTE_ADDR' => $ip]);
            self::assertSame(401, $answer['status'], $path . ' is a login');
        }

        $throttled = $this->call('POST', '/%61pi/login_check', ['username' => $this->email('encoded6'), 'password' => 'Wrong-Password-1'], [], ['REMOTE_ADDR' => $ip]);
        self::assertSame(429, $throttled['status']);
    }

    public function testFourthResetRequestFromOneAddressIsThrottled(): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $this->willFill('limiter.sensitive_operations', 'forgot_' . $ip);
        $this->willFill('limiter.sensitive_operations', 'reset_' . $ip);
        $server = ['REMOTE_ADDR' => $ip];

        for ($i = 1; $i <= 3; ++$i) {
            $ok = $this->call('POST', '/api/auth/forgot-password', ['email' => $this->email('absent' . $i)], [], $server);
            self::assertSame(200, $ok['status'], 'request ' . $i);
        }
        self::assertSame(429, $this->call('POST', '/api/auth/forgot-password', ['email' => $this->email('absent4')], [], $server)['status']);

        // Token probing has its own bucket per address.
        for ($i = 1; $i <= 3; ++$i) {
            $probe = $this->call('POST', '/api/auth/reset-password', ['token' => 'probe-' . $i, 'newPassword' => 'Brand-New-Pass-7'], [], $server);
            self::assertSame(400, $probe['status'], 'probe ' . $i);
        }
        $throttled = $this->call('POST', '/api/auth/reset-password', ['token' => 'probe-4', 'newPassword' => 'Brand-New-Pass-7'], [], $server);
        self::assertSame(429, $throttled['status']);
        self::assertGreaterThan(0, (int) $throttled['headers']->get('Retry-After'));
    }

    // --- token refresh ----------------------------------------------------------

    public function testRefreshRotatesTheSingleUseToken(): void
    {
        $user = $this->makeUser('refresh', ['ROLE_CLIENT'], $this->makeClient('A'));
        $login = $this->login($user->getEmail(), self::PASSWORD);
        $oldRefresh = (string) $login['cookies']['refresh_token']->getValue();

        // The browser still sends its expired access cookie along; that must not matter.
        $refreshed = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $oldRefresh, 'BEARER' => 'stale.access.cookie']);

        self::assertContains($refreshed['status'], [200, 204]);
        self::assertArrayNotHasKey('refresh_token', $refreshed['body'], 'the refresh token travels in its cookie only');
        self::assertArrayHasKey('refresh_token', $refreshed['cookies']);
        self::assertTrue($refreshed['cookies']['refresh_token']->isHttpOnly());
        self::assertSame('/api/token/refresh', $refreshed['cookies']['refresh_token']->getPath());
        $newRefresh = (string) $refreshed['cookies']['refresh_token']->getValue();
        self::assertNotSame($oldRefresh, $newRefresh);
        self::assertSame(1, $this->countRefreshTokens($user), 'the used token is replaced, not kept');

        // Single use: the first token is dead, the rotated one works.
        $reused = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $oldRefresh]);
        self::assertSame(401, $reused['status']);
        self::assertArrayNotHasKey('BEARER', $reused['cookies']);
        self::assertArrayNotHasKey('token', $reused['body']);

        self::assertContains($this->call('POST', '/api/token/refresh', null, ['refresh_token' => $newRefresh])['status'], [200, 204]);
    }

    public function testRefreshRenewsTheAccessCookieAndKeepsTheTokenOutOfTheBody(): void
    {
        $user = $this->makeUser('renew', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);

        $refreshed = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $token]);
        // Like the login: both tokens travel in cookies, the body is empty.
        self::assertSame(204, $refreshed['status']);
        self::assertSame([], $refreshed['body']);
        self::assertArrayHasKey('refresh_token', $refreshed['cookies']);

        self::assertArrayHasKey('BEARER', $refreshed['cookies']);
        $bearer = $refreshed['cookies']['BEARER'];
        self::assertTrue($bearer->isHttpOnly());
        self::assertSame('/', $bearer->getPath());
        self::assertArrayNotHasKey('token', $refreshed['body']);
        self::assertSame(200, $this->call('GET', '/api/me', null, ['BEARER' => (string) $bearer->getValue()])['status']);
    }

    public function testRefreshTokenIsAlsoAcceptedInTheBody(): void
    {
        $user = $this->makeUser('body', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);

        $response = $this->call('POST', '/api/token/refresh', ['refresh_token' => $token]);

        self::assertContains($response['status'], [200, 204]);
        self::assertArrayHasKey('refresh_token', $response['cookies']);
        self::assertNotSame($token, (string) $response['cookies']['refresh_token']->getValue());
    }

    public function testRefreshTakesTheTokenOnlyFromTheCookieOrAJsonBodyAndOnlyByPost(): void
    {
        $user = $this->makeUser('qs', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);

        // A foreign page could send a visitor here by navigation: GET is no refresh.
        $get = $this->call('GET', '/api/token/refresh?refresh_token=' . $token);
        self::assertSame(405, $get['status']);
        self::assertSame([], $get['cookies']);

        // Neither the query string nor a form field is read.
        $query = $this->call('POST', '/api/token/refresh?refresh_token=' . $token);
        self::assertSame(401, $query['status']);
        $form = $this->call('POST', '/api/token/refresh', null, [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'refresh_token=' . $token);
        self::assertSame(415, $form['status'], 'a form body is refused before anything reads it');
        self::assertSame([], $form['cookies']);

        // Control: the token is still unused and works from the cookie.
        self::assertContains($this->call('POST', '/api/token/refresh', null, ['refresh_token' => $token])['status'], [200, 204]);
    }

    public function testLoginAndRefreshFromAForeignOriginAreRefusedWithoutACookie(): void
    {
        $user = $this->makeUser('origin', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);
        $foreign = ['HTTP_ORIGIN' => 'https://attacker.example'];

        $refresh = $this->call('POST', '/api/token/refresh', ['refresh_token' => $token], [], $foreign);
        self::assertSame(403, $refresh['status']);
        self::assertSame([], $refresh['cookies']);

        $login = $this->call('POST', '/api/login_check', ['username' => $user->getEmail(), 'password' => self::PASSWORD], [], $foreign);
        self::assertSame(403, $login['status']);
        self::assertSame([], $login['cookies']);

        // Control: the trusted origin works.
        $trusted = ['HTTP_ORIGIN' => 'http://localhost:4200'];
        self::assertContains($this->call('POST', '/api/token/refresh', ['refresh_token' => $token], [], $trusted)['status'], [200, 204]);
        self::assertContains($this->call('POST', '/api/login_check', ['username' => $user->getEmail(), 'password' => self::PASSWORD], [], $trusted)['status'], [200, 204]);
    }

    public function testExpiredUnknownAndMissingRefreshTokensAreRefused(): void
    {
        $user = $this->makeUser('expired', ['ROLE_CLIENT'], $this->makeClient('A'));
        $expired = $this->makeRefreshToken($user, '-1 minute');

        $cases = [
            'expired' => ['refresh_token' => $expired],
            'unknown' => ['refresh_token' => bin2hex(random_bytes(32))],
        ];
        foreach ($cases as $name => $cookies) {
            $response = $this->call('POST', '/api/token/refresh', null, $cookies);
            self::assertSame(401, $response['status'], $name);
            self::assertArrayNotHasKey('BEARER', $response['cookies'], $name);
        }

        // Without any token the refresh is refused like any other failed refresh.
        $missing = $this->call('POST', '/api/token/refresh');
        self::assertSame(401, $missing['status']);
        self::assertArrayNotHasKey('BEARER', $missing['cookies']);
        self::assertSame(1, $this->countRefreshTokens($user), 'a refused refresh consumes nothing');
    }

    public function testRefreshForADeactivatedUserIsRefused(): void
    {
        $user = $this->makeUser('gone', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);
        $user->setIsActive(false);
        $this->em->flush();

        $response = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $token]);

        self::assertSame(401, $response['status']);
        self::assertArrayNotHasKey('BEARER', $response['cookies']);
    }

    public function testRefreshForADeletedUserIsRefused(): void
    {
        $user = $this->makeUser('deleted', ['ROLE_CLIENT'], $this->makeClient('A'));
        $token = $this->makeRefreshToken($user);
        $this->em->getConnection()->executeStatement('DELETE FROM user WHERE id = :id', ['id' => $user->getId()]);

        $response = $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $token]);

        self::assertSame(401, $response['status']);
        self::assertArrayNotHasKey('BEARER', $response['cookies']);
    }

    // --- logout -----------------------------------------------------------------

    private const LOGOUT = '/api/token/refresh/logout';

    public function testLogoutEndsTheCookieSessionAndKillsTheRefreshToken(): void
    {
        $user = $this->makeUser('logout', ['ROLE_CLIENT'], $this->makeClient('A'));
        $login = $this->login($user->getEmail(), self::PASSWORD);
        $bearer = (string) $login['cookies']['BEARER']->getValue();
        $refresh = (string) $login['cookies']['refresh_token']->getValue();

        $logout = $this->call('POST', self::LOGOUT, [], ['BEARER' => $bearer], ['HTTP_ORIGIN' => self::ALLOWED_ORIGIN]);

        self::assertSame(200, $logout['status']);
        self::assertTrue($logout['cookies']['BEARER']->isCleared());
        self::assertSame('', (string) $logout['cookies']['BEARER']->getValue());
        self::assertTrue($logout['cookies']['refresh_token']->isCleared());
        self::assertSame(0, $this->countRefreshTokens($user));

        self::assertSame(401, $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $refresh])['status']);
    }

    public function testLogoutFromAForeignOriginIsRejectedAndKeepsTheSession(): void
    {
        $user = $this->makeUser('csrf', ['ROLE_CLIENT'], $this->makeClient('A'));
        $this->makeRefreshToken($user);
        $bearer = $this->bearer($user);

        $forged = $this->call('POST', self::LOGOUT, [], ['BEARER' => $bearer], ['HTTP_ORIGIN' => 'https://attacker.example']);

        self::assertSame(403, $forged['status']);
        self::assertSame(1, $this->countRefreshTokens($user), 'a cross-site request cannot log the user out');
    }

    public function testLogoutAfterTheAccessTokenExpiredStillEndsTheSession(): void
    {
        $user = $this->makeUser('late', ['ROLE_CLIENT'], $this->makeClient('A'));
        $login = $this->login($user->getEmail(), self::PASSWORD);
        $refresh = (string) $login['cookies']['refresh_token']->getValue();
        $otherDevice = $this->makeRefreshToken($user);

        // The browser still sends its stale access cookie; the refresh cookie identifies the session.
        $logout = $this->call('POST', self::LOGOUT, [], ['BEARER' => 'expired.or.forged', 'refresh_token' => $refresh]);

        self::assertSame(200, $logout['status'], json_encode($logout['body']));
        self::assertTrue($logout['cookies']['BEARER']->isCleared());
        self::assertTrue($logout['cookies']['refresh_token']->isCleared());
        self::assertSame(0, $this->countRefreshTokens($user), 'every refresh session of the user ends');
        self::assertSame(401, $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $refresh])['status']);
        self::assertSame(401, $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $otherDevice])['status']);
    }

    public function testLogoutWithoutASessionOnlyClearsTheCookies(): void
    {
        $logout = $this->call('POST', self::LOGOUT, []);

        self::assertSame(200, $logout['status']);
        self::assertTrue($logout['cookies']['BEARER']->isCleared());
        self::assertTrue($logout['cookies']['refresh_token']->isCleared());
    }

    // --- /api/me ----------------------------------------------------------------

    /** @return iterable<string, array{string[], bool, bool}> roles, has a client, client is an agent company */
    public static function profiles(): iterable
    {
        yield 'customer' => [['ROLE_CLIENT'], true, false];
        yield 'client admin' => [['ROLE_CLIENT_ADMIN'], true, false];
        yield 'client agent' => [['ROLE_CLIENT', 'ROLE_USER_CLIENT_AGENT'], true, true];
        yield 'admin' => [['ROLE_ADMIN'], false, false];
    }

    /** @param string[] $roles */
    #[DataProvider('profiles')]
    public function testProfileShapeForEachRole(array $roles, bool $hasClient, bool $isAgent): void
    {
        $company = null;
        if ($hasClient) {
            $company = $this->makeClient('A');
            $company->setPurchaseLimit('1500.00')->setAmountSpent('250.50')->setIsClientAgent($isAgent);
            if ($isAgent) {
                $company->addManagedClient($this->makeClient('M'));
            }
            $this->em->flush();
        }
        $user = $this->makeUser('me', $roles, $company);

        $me = $this->asUser($user, 'GET', '/api/me');

        self::assertSame(200, $me['status']);
        self::assertSame(['id', 'email', 'username', 'firstName', 'lastName', 'roles', 'client'], array_keys($me['body']));
        self::assertSame($user->getId(), $me['body']['id']);
        self::assertSame($user->getEmail(), $me['body']['email']);
        self::assertNull($me['body']['username']);
        self::assertSame('Test', $me['body']['firstName']);
        self::assertEqualsCanonicalizing([...$roles, 'ROLE_USER'], $me['body']['roles']);

        if (!$hasClient) {
            self::assertNull($me['body']['client']);

            return;
        }

        self::assertSame(
            ['id', 'name', 'code', 'isActive', 'isArchived', 'hasActiveDeliveryAddress', 'isClientAgent', 'vatExempt', 'purchaseLimit', 'amountSpent', 'maxActiveUsers', 'activeUsersCount'],
            array_keys($me['body']['client'])
        );
        self::assertSame($company->getId(), $me['body']['client']['id']);
        self::assertSame('AF-A-' . $this->suffix, $me['body']['client']['code']);
        self::assertTrue($me['body']['client']['isActive']);
        self::assertFalse($me['body']['client']['isArchived']);
        self::assertFalse($me['body']['client']['hasActiveDeliveryAddress']);
        self::assertSame($isAgent, $me['body']['client']['isClientAgent']);
        self::assertFalse($me['body']['client']['vatExempt']);
        self::assertEquals(1500.0, $me['body']['client']['purchaseLimit']);
        self::assertEquals(250.5, $me['body']['client']['amountSpent']);
        self::assertNull($me['body']['client']['maxActiveUsers'], 'no limit set');
        self::assertSame(1, $me['body']['client']['activeUsersCount']);
    }

    /** @return iterable<string, array{string[]}> */
    public static function rolesThatMayNotLogIn(): iterable
    {
        yield 'finance only' => [['ROLE_FINANCE']];
        yield 'no role' => [[]];
    }

    /**
     * Finance receives its company's order e-mails and nothing else; an account
     * without a role can do nothing. Neither logs in, refreshes or keeps a session,
     * and the refusal reads like a wrong password.
     *
     * @param string[] $roles
     */
    #[DataProvider('rolesThatMayNotLogIn')]
    public function testAccountsWithoutALoginRoleNeitherLogInNorKeepASession(array $roles): void
    {
        $user = $this->makeUser('nologin', $roles, $this->makeClient('A'));

        $login = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(401, $login['status']);
        self::assertSame(['code' => 401, 'message' => 'Invalid credentials.'], $login['body']);
        self::assertArrayNotHasKey('BEARER', $login['cookies']);
        self::assertNull($this->reload($user)->getLastLoginAt());

        // A token or refresh token from before the role change no longer works.
        self::assertSame(401, $this->asUser($user, 'GET', '/api/me')['status']);
        self::assertSame(401, $this->asUser($user, 'GET', '/api/v1/orders')['status']);
        self::assertSame(401, $this->call('POST', '/api/token/refresh', null, ['refresh_token' => $this->makeRefreshToken($user)])['status']);

        // With a shop role next to it, finance logs in.
        $both = $this->makeUser('both', ['ROLE_FINANCE', 'ROLE_CLIENT'], $this->makeClient('B'));
        self::assertSame(204, $this->login($both->getEmail(), self::PASSWORD)['status']);
    }

    public function testProfileCarriesTheUserLimitAndTheSeatsTaken(): void
    {
        $company = $this->makeClient('A');
        $company->setMaxActiveUsers(3);
        $this->em->flush();
        $user = $this->makeUser('me', ['ROLE_CLIENT_ADMIN'], $company);
        $this->makeUser('colleague', ['ROLE_CLIENT'], $company);
        $this->makeUser('former', ['ROLE_CLIENT'], $company)->setIsActive(false);
        $this->makeUser('stranger', ['ROLE_CLIENT'], $this->makeClient('B'));
        $this->em->flush();

        $me = $this->asUser($user, 'GET', '/api/me');

        self::assertSame(200, $me['status']);
        self::assertSame(3, $me['body']['client']['maxActiveUsers']);
        self::assertSame(2, $me['body']['client']['activeUsersCount'], 'active users of the own company only');
    }

    public function testProfileNeedsAValidSession(): void
    {
        self::assertSame(401, $this->call('GET', '/api/me')['status']);
        self::assertSame(401, $this->call('GET', '/api/me', null, ['BEARER' => 'not.a.jwt'])['status']);
        self::assertSame(401, $this->call('GET', '/api/me', null, [], ['HTTP_AUTHORIZATION' => 'Bearer not.a.jwt'])['status']);
    }

    public function testTokenOfADeletedUserNoLongerAuthenticates(): void
    {
        $user = $this->makeUser('vanished', ['ROLE_CLIENT'], $this->makeClient('A'));
        $bearer = $this->bearer($user);
        self::assertSame(200, $this->call('GET', '/api/me', null, ['BEARER' => $bearer])['status']);

        $this->em->getConnection()->executeStatement('DELETE FROM user WHERE id = :id', ['id' => $user->getId()]);

        self::assertSame(401, $this->call('GET', '/api/me', null, ['BEARER' => $bearer])['status']);
    }

    public function testProfileNeverCarriesCredentialMaterial(): void
    {
        $user = $this->makeUser('secret', ['ROLE_CLIENT'], $this->makeClient('A'));

        $raw = json_encode($this->asUser($user, 'GET', '/api/me')['body'], JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString((string) $user->getPassword(), $raw);
        foreach (['password', 'failedLoginAttempts', 'lockedUntil', 'token'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $raw);
        }
        self::assertInstanceOf(User::class, $user);
    }
}
