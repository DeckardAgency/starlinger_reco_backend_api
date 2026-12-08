<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\Support\FixturePassword;
use App\Entity\Client;
use App\Entity\RefreshToken;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Authentication enforcement:
 *  - locked / deactivated accounts are rejected on login, on the JWT firewall and on refresh;
 *  - lockout counting also covers logins by username;
 *  - one password policy on the API (create + update);
 *  - changing your own password needs the current one, and any password change
 *    revokes the user's refresh tokens;
 *  - a non-admin cannot change their own client / isActive / email.
 *
 * Fixtures carry a unique per-run suffix and are deleted in tearDown. Every request
 * uses its own client IP so the per-IP login rate limiter never trips.
 */
final class AuthHardeningApiTest extends WebTestCase
{
    private const PASSWORD = 'Correct-Horse-9';

    private static ?string $passwordHash = null;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private Client $companyA;
    private Client $companyB;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->companyA = (new Client())->setName('Auth A ' . $this->suffix)->setCode('AH-A-' . $this->suffix);
        $this->companyB = (new Client())->setName('Auth B ' . $this->suffix)->setCode('AH-B-' . $this->suffix);
        $this->em->persist($this->companyA);
        $this->em->persist($this->companyB);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->em->clear();
                $like = '%-' . $this->suffix . '@example.test';
                $this->em->createQuery('DELETE App\Entity\RefreshToken r WHERE r.username LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\User u WHERE u.email LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\Client c WHERE c.code IN (:codes)')
                    ->setParameter('codes', ['AH-A-' . $this->suffix, 'AH-B-' . $this->suffix])->execute();
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- locked / inactive accounts -------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function switchedOffCompanyStates(): iterable
    {
        yield 'inactive' => ['is_active = 0, is_archived = 0'];
        yield 'archived' => ['is_active = 0, is_archived = 1'];
        yield 'archived but still flagged active' => ['is_active = 1, is_archived = 1'];
    }

    #[DataProvider('switchedOffCompanyStates')]
    public function testUsersOfASwitchedOffCompanyCannotLogInUseAJwtOrRefresh(string $state): void
    {
        $user = $this->makeUser('member', ['ROLE_CLIENT'], $this->companyA);
        $admin = $this->makeUser('staff', ['ROLE_ADMIN'], $this->companyA);
        $refresh = $this->makeRefreshToken($user);
        self::assertContains($this->login($user->getEmail(), self::PASSWORD)['status'], [200, 204], 'control');

        $company = ['id' => $this->companyA->getId()];
        $this->em->getConnection()->executeStatement('UPDATE client SET ' . $state . ' WHERE id = :id', $company);

        $login = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(401, $login['status']);
        self::assertSame('Invalid credentials.', $login['body']['message'] ?? null, 'must not reveal the company state');
        self::assertSame(401, $this->request('GET', '/api/me', $user)['status'], 'existing JWT must stop working');
        self::assertSame(401, $this->refresh($refresh)['status'], 'refresh must be refused');

        // Starlinger administrators are not locked out by a company flag.
        self::assertSame(200, $this->request('GET', '/api/me', $admin)['status']);

        // Control: the same refresh token works once the company is switched on again.
        $this->em->getConnection()->executeStatement('UPDATE client SET is_active = 1, is_archived = 0 WHERE id = :id', $company);
        self::assertContains($this->refresh($refresh)['status'], [200, 204]);
    }

    public function testLockedUserCannotLogInWithTheCorrectPasswordAndStaysLocked(): void
    {
        $user = $this->makeUser('locked', ['ROLE_CLIENT'], $this->companyA);
        $user->setFailedLoginAttempts(5)->setLockedUntil(new \DateTime('+10 minutes'));
        $this->em->flush();

        $response = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(401, $response['status']);
        self::assertSame('Invalid credentials.', $response['body']['message'] ?? null, 'must not reveal the lock');

        $reloaded = $this->reload($user);
        self::assertTrue($reloaded->isLocked(), 'a correct password must not lift the lock');
        self::assertSame(5, $reloaded->getFailedLoginAttempts());

        // Once the lock has expired the same credentials work again.
        $reloaded->setLockedUntil(new \DateTime('-1 minute'));
        $this->em->flush();
        self::assertContains($this->login($user->getEmail(), self::PASSWORD)['status'], [200, 204]);
    }

    public function testLockoutDoesNotEndAnExistingSession(): void
    {
        $user = $this->makeUser('locked-jwt', ['ROLE_CLIENT'], $this->companyA);
        self::assertSame(200, $this->request('GET', '/api/me', $user)['status']);

        $this->reload($user)->setLockedUntil(new \DateTime('+10 minutes'));
        $this->em->flush();

        // The lock blocks new logins only. Otherwise five wrong passwords from a
        // stranger would log the real user out.
        self::assertSame(200, $this->request('GET', '/api/me', $user)['status']);
        self::assertSame(401, $this->login($user->getEmail(), self::PASSWORD)['status']);
    }

    public function testFailedLoginByUsernameCountsTowardsTheLockout(): void
    {
        $user = $this->makeUser('byname', ['ROLE_CLIENT'], $this->companyA);
        $user->setUsername('byname-' . $this->suffix);
        $this->em->flush();

        self::assertSame(401, $this->login('byname-' . $this->suffix, 'Wrong-Password-1')['status']);

        self::assertSame(1, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testInactiveUserCannotLogInUseAJwtOrRefresh(): void
    {
        $user = $this->makeUser('inactive', ['ROLE_CLIENT'], $this->companyA);
        $refresh = $this->makeRefreshToken($user);

        // Control: while active, all three work.
        self::assertContains($this->login($user->getEmail(), self::PASSWORD)['status'], [200, 204]);
        self::assertSame(200, $this->request('GET', '/api/me', $user)['status']);

        $this->reload($user)->setIsActive(false);
        $this->em->flush();

        $login = $this->login($user->getEmail(), self::PASSWORD);
        self::assertSame(401, $login['status']);
        self::assertSame('Invalid credentials.', $login['body']['message'] ?? null, 'must not reveal the inactive state');

        self::assertSame(401, $this->request('GET', '/api/me', $user)['status'], 'existing JWT must stop working');

        self::assertSame(401, $this->refresh($refresh)['status'], 'refresh must be refused');

        // Deactivation deleted the refresh token: switching the account on again does
        // not bring it back for whoever still holds it (a lost device). A new login works.
        $this->reload($user)->setIsActive(true);
        $this->em->flush();
        self::assertSame(401, $this->refresh($refresh)['status']);
        self::assertSame(0, $this->countRefreshTokens($user));
        self::assertContains($this->login($user->getEmail(), self::PASSWORD)['status'], [200, 204]);
    }

    public function testAnEMailChangeOrADeletionEndsTheRefreshSessions(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $renamed = $this->makeUser('renamed', ['ROLE_CLIENT'], $this->companyA);
        $deleted = $this->makeUser('deleted', ['ROLE_CLIENT'], $this->companyA);
        $renamedToken = $this->makeRefreshToken($renamed);
        $deletedToken = $this->makeRefreshToken($deleted);
        $oldEmail = $renamed->getEmail();
        $deletedEmail = $deleted->getEmail();

        $patch = $this->request('PATCH', '/api/v1/users/' . $renamed->getId(), $admin, ['email' => 'renamed-new-' . $this->suffix . '@example.test']);
        self::assertSame(200, $patch['status'], json_encode($patch['body']));
        self::assertSame(401, $this->refresh($renamedToken)['status']);

        self::assertSame(204, $this->request('DELETE', '/api/v1/users/' . $deleted->getId(), $admin)['status']);

        // A new account on the address of the deleted one (created on it, so no e-mail
        // change revokes anything) is not reachable with the old token.
        $this->makeUser('deleted', ['ROLE_CLIENT'], $this->companyA);
        self::assertSame(401, $this->refresh($deletedToken)['status']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM refresh_tokens WHERE username IN (:a, :b)',
            ['a' => $oldEmail, 'b' => $deletedEmail]
        ));
    }

    public function testAUsernameCannotBeAnotherAccountsEMailAndTheOtherWayRound(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->companyA);
        $other = $this->makeUser('other', ['ROLE_CLIENT'], $this->companyA);
        $other->setUsername('other-alias-' . $this->suffix);
        $this->em->flush();

        $asUsername = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $admin, ['username' => strtoupper($other->getEmail())]);
        self::assertSame(422, $asUsername['status'], json_encode($asUsername['body']));
        self::assertSame(['username'], array_column($asUsername['body']['violations'] ?? [], 'propertyPath'));

        $asEmail = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $admin, ['email' => 'other-alias-' . $this->suffix]);
        self::assertSame(422, $asEmail['status'], json_encode($asEmail['body']));
        self::assertContains('email', array_column($asEmail['body']['violations'] ?? [], 'propertyPath'));

        // A username equal to the account's own e-mail is fine.
        $own = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $admin, ['username' => $colleague->getEmail()]);
        self::assertSame(200, $own['status'], json_encode($own['body']));
    }

    // --- password policy --------------------------------------------------------

    public function testWeakPasswordIsRejectedOnApiCreate(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);

        foreach ([FixturePassword::DEV_DEFAULT, 'Short1', 'NODIGITSHERE', 'nouppercase1'] as $weak) {
            $response = $this->request('POST', '/api/v1/users', $admin, [
                'email' => 'weak-' . $this->suffix . '@example.test',
                'plainPassword' => $weak,
                'firstName' => 'Weak',
                'lastName' => 'Password',
                'roles' => ['ROLE_CLIENT'],
                'client' => '/api/v1/clients/' . $this->companyA->getId(),
            ]);

            self::assertSame(422, $response['status'], $weak);
            self::assertContains('plainPassword', array_column($response['body']['violations'] ?? [], 'propertyPath'), $weak);
        }

        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'weak-' . $this->suffix . '@example.test']));
    }

    public function testWeakPasswordIsRejectedOnApiUpdate(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $target = $this->makeUser('target', ['ROLE_CLIENT'], $this->companyA);
        $hashBefore = $target->getPassword();

        $response = $this->request('PATCH', '/api/v1/users/' . $target->getId(), $admin, ['plainPassword' => FixturePassword::DEV_DEFAULT]);

        self::assertSame(422, $response['status']);
        self::assertContains('plainPassword', array_column($response['body']['violations'] ?? [], 'propertyPath'));
        self::assertStringContainsString('uppercase', json_encode($response['body']));
        self::assertSame($hashBefore, $this->reload($target)->getPassword());
    }

    // --- password change --------------------------------------------------------

    public function testOwnPasswordChangeRequiresTheCurrentPassword(): void
    {
        $user = $this->makeUser('self', ['ROLE_CLIENT'], $this->companyA);
        $this->makeRefreshToken($user);
        $url = '/api/v1/users/' . $user->getId();
        $hashBefore = $user->getPassword();

        $missing = $this->request('PATCH', $url, $user, ['plainPassword' => 'Brand-New-Pass-7']);
        self::assertSame(422, $missing['status'], json_encode($missing['body']));
        self::assertSame(['currentPassword'], array_column($missing['body']['violations'] ?? [], 'propertyPath'));

        $wrong = $this->request('PATCH', $url, $user, ['plainPassword' => 'Brand-New-Pass-7', 'currentPassword' => 'Not-The-Password-1']);
        self::assertSame(422, $wrong['status'], json_encode($wrong['body']));
        self::assertSame(['currentPassword'], array_column($wrong['body']['violations'] ?? [], 'propertyPath'));
        self::assertSame('The current password is incorrect.', $wrong['body']['violations'][0]['message'] ?? null);

        self::assertSame($hashBefore, $this->reload($user)->getPassword(), 'rejected changes must not touch the password');
        self::assertSame(1, $this->countRefreshTokens($user));

        $ok = $this->request('PATCH', $url, $user, ['plainPassword' => 'Brand-New-Pass-7', 'currentPassword' => self::PASSWORD]);
        self::assertSame(200, $ok['status'], json_encode($ok['body']));
        self::assertArrayNotHasKey('currentPassword', $ok['body']);
        self::assertArrayNotHasKey('plainPassword', $ok['body']);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->reload($user), 'Brand-New-Pass-7'));
        self::assertSame(0, $this->countRefreshTokens($user), 'refresh tokens must be revoked by a password change');
    }

    public function testThePasswordOrEMailChangedBySomeoneElseIsToldToTheHolder(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->companyA);
        $moved = $this->makeUser('moved', ['ROLE_CLIENT'], $this->companyA);
        $oldAddress = $moved->getEmail();
        $newAddress = 'elsewhere-' . $this->suffix . '@example.test';

        $password = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $clientAdmin, ['plainPassword' => 'Set-By-Admin-7']);
        self::assertSame(200, $password['status'], json_encode($password['body']));
        $notice = $this->mailsTo($colleague->getEmail());
        self::assertCount(1, $notice);
        self::assertSame('The password of your Starlinger RECO account was changed', $notice[0]->getSubject());

        $email = $this->request('PATCH', '/api/v1/users/' . $moved->getId(), $clientAdmin, ['email' => $newAddress]);
        self::assertSame(200, $email['status'], json_encode($email['body']));
        $notice = $this->mailsTo($oldAddress);
        self::assertCount(1, $notice, 'the old address learns that it no longer logs in');
        self::assertSame('The e-mail address of your Starlinger RECO account was changed', $notice[0]->getSubject());
        self::assertStringContainsString('e***@example.test', (string) $notice[0]->getTextBody(), 'the new address is masked');
        self::assertStringNotContainsString($newAddress, (string) $notice[0]->getTextBody());

        // The holder changing the own password gets no such notice.
        $own = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $colleague, ['plainPassword' => 'Own-Choice-8', 'currentPassword' => 'Set-By-Admin-7']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame([], $this->mailsTo($colleague->getEmail()));
    }

    /** @return list<\Symfony\Component\Mime\Email> mails the last request sent or queued to an address */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter(
            $this->getMailerMessages(),
            static fn ($mail): bool => $mail instanceof \Symfony\Component\Mime\Email && $mail->getTo()[0]?->getAddress() === $address
        ));
    }

    public function testAdminSetsAnotherUsersPasswordWithoutCurrentPasswordAndRevokesRefreshTokens(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $target = $this->makeUser('target', ['ROLE_CLIENT'], $this->companyA);
        $this->makeRefreshToken($target);
        $this->makeRefreshToken($admin);

        $response = $this->request('PATCH', '/api/v1/users/' . $target->getId(), $admin, ['plainPassword' => 'Admin-Set-Pass-3']);

        self::assertSame(200, $response['status'], json_encode($response['body']));
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->reload($target), 'Admin-Set-Pass-3'));
        self::assertSame(0, $this->countRefreshTokens($target));
        self::assertSame(1, $this->countRefreshTokens($admin), "the acting admin's own sessions are untouched");
    }

    public function testProfileEditWithoutPasswordKeepsRefreshTokens(): void
    {
        $user = $this->makeUser('profile', ['ROLE_CLIENT'], $this->companyA);
        $this->makeRefreshToken($user);

        $response = $this->request('PATCH', '/api/v1/users/' . $user->getId(), $user, ['firstName' => 'Renamed']);

        self::assertSame(200, $response['status'], json_encode($response['body']));
        self::assertSame('Renamed', $this->reload($user)->getFirstName());
        self::assertSame(1, $this->countRefreshTokens($user));
    }

    // --- self-edit restrictions -------------------------------------------------

    public function testNonAdminCannotChangeOwnClientActiveStateOrEmail(): void
    {
        $user = $this->makeUser('mover', ['ROLE_CLIENT'], $this->companyA);
        $url = '/api/v1/users/' . $user->getId();

        // Another company's IRI does not resolve for a customer: it answers like a missing id (400).
        $attempts = [
            [400, ['client' => '/api/v1/clients/' . $this->companyB->getId()]],
            [403, ['client' => null]],
            [403, ['isActive' => false]],
            [403, ['email' => 'other-' . $this->suffix . '@example.test']],
        ];
        foreach ($attempts as [$expected, $payload]) {
            $response = $this->request('PATCH', $url, $user, $payload);
            self::assertSame($expected, $response['status'], json_encode($payload) . ' => ' . json_encode($response['body']));
        }

        $reloaded = $this->reload($user);
        self::assertSame($this->companyA->getId(), $reloaded->getClient()?->getId());
        self::assertTrue($reloaded->getIsActive());
        self::assertSame($user->getEmail(), $reloaded->getEmail());
    }

    public function testClientAdminCannotMoveThemselvesToAnotherClient(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);

        $response = $this->request('PATCH', '/api/v1/users/' . $clientAdmin->getId(), $clientAdmin, [
            'client' => '/api/v1/clients/' . $this->companyB->getId(),
        ]);

        // Another company's IRI does not resolve for a customer: it answers like a missing id (400).
        self::assertSame(400, $response['status'], json_encode($response['body']));
        self::assertSame($this->companyA->getId(), $this->reload($clientAdmin)->getClient()?->getId());
    }

    public function testClientAdminStillManagesUsersOfOwnClient(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->companyA);
        $url = '/api/v1/users/' . $colleague->getId();

        $deactivate = $this->request('PATCH', $url, $clientAdmin, ['isActive' => false]);
        self::assertSame(200, $deactivate['status'], json_encode($deactivate['body']));
        self::assertFalse($this->reload($colleague)->getIsActive());

        $move = $this->request('PATCH', $url, $clientAdmin, ['client' => '/api/v1/clients/' . $this->companyB->getId()]);
        // Another company's IRI does not resolve for a customer: it answers like a missing id (400).
        self::assertSame(400, $move['status'], json_encode($move['body']));
        self::assertSame($this->companyA->getId(), $this->reload($colleague)->getClient()?->getId());
    }

    public function testClientAdminWithoutAClientCannotCreateUsersInAnyClient(): void
    {
        $orphan = $this->makeUser('orphan', ['ROLE_CLIENT_ADMIN'], null);
        $email = 'planted-' . $this->suffix . '@example.test';

        $payload = [
            'email' => $email,
            'plainPassword' => 'Planted-User-1',
            'firstName' => 'Planted',
            'lastName' => 'User',
            'roles' => ['ROLE_CLIENT'],
        ];

        // Without a company no client IRI resolves (400); without one in the body the processor refuses (403).
        $named = $this->request('POST', '/api/v1/users', $orphan, $payload + ['client' => '/api/v1/clients/' . $this->companyB->getId()]);
        self::assertSame(400, $named['status'], json_encode($named['body']));
        $unnamed = $this->request('POST', '/api/v1/users', $orphan, $payload);
        self::assertSame(403, $unnamed['status'], json_encode($unnamed['body']));
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    /**
     * The /users path grants exactly what an invitation may grant: a client admin
     * cannot give a colleague or themselves the agent role, ROLE_FINANCE or ROLE_ADMIN.
     *
     * @param string[] $roles
     */
    #[DataProviderExternal(AuthResetInvitationApiTest::class, 'rolesAClientAdminMayNotGrant')]
    public function testClientAdminCannotGrantThroughUsersWhatAnInvitationMayNotGrant(array $roles): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->companyA);
        $email = 'climber-' . $this->suffix . '@example.test';

        $create = $this->request('POST', '/api/v1/users', $clientAdmin, [
            'email' => $email,
            'plainPassword' => 'Climber-User-1',
            'firstName' => 'Climbing',
            'lastName' => 'User',
            'roles' => $roles,
        ]);
        self::assertSame(403, $create['status'], 'POST: ' . json_encode($create['body']));
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $email]));

        $promote = $this->request('PATCH', '/api/v1/users/' . $colleague->getId(), $clientAdmin, ['roles' => $roles]);
        self::assertSame(403, $promote['status'], 'PATCH colleague: ' . json_encode($promote['body']));
        self::assertSame(['ROLE_CLIENT'], array_values(array_diff($this->reload($colleague)->getRoles(), ['ROLE_USER'])));

        $self = $this->request('PATCH', '/api/v1/users/' . $clientAdmin->getId(), $clientAdmin, [
            'roles' => [...$roles, 'ROLE_CLIENT_ADMIN'],
        ]);
        self::assertSame(403, $self['status'], 'PATCH self: ' . json_encode($self['body']));
        self::assertSame(['ROLE_CLIENT_ADMIN'], array_values(array_diff($this->reload($clientAdmin)->getRoles(), ['ROLE_USER'])));
    }

    public function testClientAdminMayStillEditAndDemoteAColleagueWithARoleItCannotGrant(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->companyA);
        $url = '/api/v1/users/' . $finance->getId();

        $rename = $this->request('PATCH', $url, $clientAdmin, ['firstName' => 'Renamed']);
        self::assertSame(200, $rename['status'], json_encode($rename['body']));
        self::assertContains('ROLE_FINANCE', $this->reload($finance)->getRoles());

        // The webshop sends the full new role list: taking a role away is allowed.
        $demote = $this->request('PATCH', $url, $clientAdmin, ['roles' => ['ROLE_CLIENT']]);
        self::assertSame(200, $demote['status'], json_encode($demote['body']));
        self::assertSame(['ROLE_CLIENT'], array_values(array_diff($this->reload($finance)->getRoles(), ['ROLE_USER'])));
    }

    public function testAClientAdminCannotDemoteDeactivateOrDeleteAnAdministratorOfItsCompany(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $staff = $this->makeUser('staff', ['ROLE_ADMIN'], $this->companyA);
        $url = '/api/v1/users/' . $staff->getId();

        foreach ([
            'demote and take over' => ['roles' => ['ROLE_CLIENT'], 'plainPassword' => 'Taken-Over-9'],
            'deactivate' => ['roles' => ['ROLE_CLIENT'], 'isActive' => false],
            'rename' => ['firstName' => 'Renamed'],
        ] as $label => $payload) {
            $answer = $this->request('PATCH', $url, $clientAdmin, $payload);
            self::assertSame(403, $answer['status'], $label . ': ' . json_encode($answer['body']));
        }
        self::assertSame(403, $this->request('DELETE', $url, $clientAdmin)['status'], 'delete');

        $reloaded = $this->reload($staff);
        self::assertContains('ROLE_ADMIN', $reloaded->getRoles());
        self::assertTrue($reloaded->getIsActive());
        self::assertSame(self::$passwordHash, $reloaded->getPassword());

        // Control: a Starlinger admin still manages it.
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        self::assertSame(200, $this->request('PATCH', $url, $admin, ['firstName' => 'Renamed'])['status']);
    }

    public function testAClientAdminCannotCreateUsersBeyondTheCompanysLimitByLeavingOutTheCompany(): void
    {
        $clientAdmin = $this->makeUser('cadmin', ['ROLE_CLIENT_ADMIN'], $this->companyA);
        $this->em->find(\App\Entity\Client::class, $this->companyA->getId())->setMaxActiveUsers(1);
        $this->em->flush();
        $email = 'beyond-' . $this->suffix . '@example.test';

        $answer = $this->request('POST', '/api/v1/users', $clientAdmin, [
            'email' => $email,
            'plainPassword' => 'Beyond-Limit-7',
            'firstName' => 'Beyond',
            'lastName' => 'Limit',
            'roles' => ['ROLE_CLIENT'],
        ]);

        self::assertSame(422, $answer['status'], json_encode($answer['body']));
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    public function testAdminMayStillChangeClientActiveStateAndEmail(): void
    {
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $target = $this->makeUser('target', ['ROLE_CLIENT'], $this->companyA);
        $newEmail = 'moved-' . $this->suffix . '@example.test';

        $response = $this->request('PATCH', '/api/v1/users/' . $target->getId(), $admin, [
            'client' => '/api/v1/clients/' . $this->companyB->getId(),
            'isActive' => false,
            'email' => $newEmail,
        ]);

        self::assertSame(200, $response['status'], json_encode($response['body']));
        $reloaded = $this->reload($target);
        self::assertSame($this->companyB->getId(), $reloaded->getClient()?->getId());
        self::assertFalse($reloaded->getIsActive());
        self::assertSame($newEmail, $reloaded->getEmail());
    }

    // --- logout -----------------------------------------------------------------

    public function testLogoutClearsBothCookiesWithTheirIssuingAttributes(): void
    {
        $user = $this->makeUser('logout', ['ROLE_CLIENT'], $this->companyA);
        $this->makeRefreshToken($user);

        $this->request('POST', '/api/token/refresh/logout', $user, []);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie;
        }
        $expected = self::getContainer()->getParameter('gesdinet_jwt_refresh_token.cookie');

        self::assertArrayHasKey('BEARER', $cookies);
        self::assertSame('/', $cookies['BEARER']->getPath());
        self::assertTrue($cookies['BEARER']->isCleared());
        self::assertTrue($cookies['BEARER']->isHttpOnly());

        self::assertArrayHasKey('refresh_token', $cookies);
        self::assertSame($expected['path'], $cookies['refresh_token']->getPath());
        self::assertSame($expected['same_site'], $cookies['refresh_token']->getSameSite());
        self::assertSame($expected['partitioned'], $cookies['refresh_token']->isPartitioned());
        self::assertTrue($cookies['refresh_token']->isCleared());

        self::assertSame(0, $this->countRefreshTokens($user));
    }

    // --- helpers ----------------------------------------------------------------

    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setRoles($roles);
        $user->setClient($client !== null ? $this->em->find(Client::class, $client->getId()) : null);
        self::$passwordHash ??= self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD);
        $user->setPassword(self::$passwordHash);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function makeRefreshToken(User $user): string
    {
        $value = bin2hex(random_bytes(32));
        $token = new RefreshToken();
        $token->setRefreshToken($value);
        $token->setUsername($user->getEmail());
        $token->setValid(new \DateTime('+1 day'));
        $this->em->persist($token);
        $this->em->flush();

        return $value;
    }

    private function countRefreshTokens(User $user): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(r.id) FROM App\Entity\RefreshToken r WHERE r.username = :u')
            ->setParameter('u', $user->getEmail())->getSingleScalarResult();
    }

    /** Fresh, managed copy straight from the database. */
    private function reload(User $user): User
    {
        $this->em->clear();

        return $this->em->find(User::class, $user->getId());
    }

    /** @return array{status:int, body:array<mixed>} */
    private function login(string $identifier, string $password): array
    {
        return $this->send('POST', '/api/login_check', [
            'CONTENT_TYPE' => 'application/json',
        ], ['username' => $identifier, 'password' => $password]);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function refresh(string $refreshToken): array
    {
        return $this->send('POST', '/api/token/refresh', [
            'CONTENT_TYPE' => 'application/json',
        ], ['refresh_token' => $refreshToken]);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function request(string $method, string $url, User $as, ?array $json = null): array
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return $this->send($method, $url, $server, $json);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function send(string $method, string $url, array $server, ?array $json): array
    {
        // No state may leak between requests: neither auth cookies set by a login
        // nor entities a rejected request left modified in the shared EntityManager.
        $this->client->getCookieJar()->clear();
        $this->em->clear();
        $server['REMOTE_ADDR'] = sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));

        $this->client->request($method, $url, [], [], $server, $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
