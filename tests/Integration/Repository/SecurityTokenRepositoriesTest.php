<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\PasswordResetToken;
use App\Entity\User;
use App\Entity\UserInvitation;
use App\Repository\PasswordResetTokenRepository;
use App\Repository\UserInvitationRepository;
use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Query methods behind password reset, invitations and login identifier lookup.
 * The table-wide cleanup methods (markExpiredTokens, deleteOldTokens,
 * deleteOldInvitations) are covered by SecurityTokenCleanupTest.
 */
final class SecurityTokenRepositoriesTest extends DatabaseTestCase
{
    protected const TAG = 'STR';

    private PasswordResetTokenRepository $tokens;
    private User $jane;
    private User $john;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = self::getContainer()->get(PasswordResetTokenRepository::class);
        $this->jane = $this->makeUser('jane');
        $this->john = $this->makeUser('john');
    }

    public function testFindValidTokenOnlyReturnsPendingUnexpiredTokens(): void
    {
        $valid = $this->makeToken($this->jane);
        $expired = $this->makeToken($this->jane, expiresAt: new \DateTime('-1 minute'));
        $used = $this->makeToken($this->jane, status: PasswordResetToken::STATUS_USED);
        $revoked = $this->makeToken($this->jane, status: PasswordResetToken::STATUS_REVOKED);
        $markedExpired = $this->makeToken($this->jane, status: PasswordResetToken::STATUS_EXPIRED);
        $this->em->clear();

        self::assertSame($valid->getId(), $this->tokens->findValidToken($valid->getPlainToken())?->getId());
        self::assertNull($this->tokens->findValidToken($expired->getPlainToken()));
        self::assertNull($this->tokens->findValidToken($used->getPlainToken()));
        self::assertNull($this->tokens->findValidToken($revoked->getPlainToken()));
        self::assertNull($this->tokens->findValidToken($markedExpired->getPlainToken()));
        self::assertNull($this->tokens->findValidToken('no-such-token-' . $this->suffix));
        self::assertNull($this->tokens->findValidToken(''));
        self::assertNull($this->tokens->findValidToken(substr((string) $valid->getPlainToken(), 0, 64)), 'a prefix is not enough');
        self::assertNull($this->tokens->findValidToken($valid->getPlainToken() . "' OR '1'='1"));
        self::assertNull($this->tokens->findValidToken((string) $valid->getToken()), 'the stored hash is not a token');
    }

    public function testFindActiveByUserReturnsThatUsersUsableTokensNewestFirst(): void
    {
        $older = $this->makeToken($this->jane, createdAt: new \DateTime('-20 minutes'));
        $newer = $this->makeToken($this->jane, createdAt: new \DateTime('-5 minutes'));
        $this->makeToken($this->jane, expiresAt: new \DateTime('-1 minute'));
        $this->makeToken($this->jane, status: PasswordResetToken::STATUS_USED);
        $this->makeToken($this->jane, status: PasswordResetToken::STATUS_REVOKED);
        $this->makeToken($this->john);

        $ids = array_map(static fn (PasswordResetToken $t) => $t->getId(), $this->tokens->findActiveByUser($this->jane));

        self::assertSame([$newer->getId(), $older->getId()], $ids);
    }

    public function testCountRecentByUserCountsEveryRequestOfTheWindowWhateverItsStatus(): void
    {
        $this->makeToken($this->jane, createdAt: new \DateTime('-10 minutes'));
        $this->makeToken($this->jane, status: PasswordResetToken::STATUS_USED, createdAt: new \DateTime('-30 minutes'));
        $this->makeToken($this->jane, status: PasswordResetToken::STATUS_REVOKED, createdAt: new \DateTime('-59 minutes'));
        $this->makeToken($this->jane, createdAt: new \DateTime('-90 minutes'));
        $this->makeToken($this->john, createdAt: new \DateTime('-10 minutes'));

        self::assertSame(3, $this->tokens->countRecentByUser($this->jane));
        self::assertSame(3, $this->tokens->countRecentByUser($this->jane, 1));
        self::assertSame(4, $this->tokens->countRecentByUser($this->jane, 2));
        self::assertSame(1, $this->tokens->countRecentByUser($this->john));
        self::assertSame(0, $this->tokens->countRecentByUser($this->makeUser('nobody')));
    }

    public function testRevokeAllForUserRevokesOnlyThatUsersPendingTokens(): void
    {
        $pending = $this->makeToken($this->jane);
        $pendingButExpired = $this->makeToken($this->jane, expiresAt: new \DateTime('-1 minute'));
        $used = $this->makeToken($this->jane, status: PasswordResetToken::STATUS_USED);
        $othersPending = $this->makeToken($this->john);

        self::assertSame(2, $this->tokens->revokeAllForUser($this->jane));
        $this->em->clear();

        self::assertSame(PasswordResetToken::STATUS_REVOKED, $this->tokens->find($pending->getId())->getStatus());
        self::assertSame(PasswordResetToken::STATUS_REVOKED, $this->tokens->find($pendingButExpired->getId())->getStatus());
        self::assertSame(PasswordResetToken::STATUS_USED, $this->tokens->find($used->getId())->getStatus());
        self::assertSame(PasswordResetToken::STATUS_PENDING, $this->tokens->find($othersPending->getId())->getStatus());
        self::assertNull($this->tokens->findValidToken($pending->getPlainToken()), 'a revoked link is dead');
        self::assertSame(0, $this->tokens->revokeAllForUser($this->jane), 'nothing left to revoke');
    }

    public function testFindPendingInvitationByEmail(): void
    {
        $invitations = self::getContainer()->get(UserInvitationRepository::class);
        $pending = $this->makeInvitation('pending', UserInvitation::STATUS_PENDING);
        $completed = $this->makeInvitation('completed', UserInvitation::STATUS_COMPLETED);
        $revoked = $this->makeInvitation('revoked', UserInvitation::STATUS_REVOKED);
        $expired = $this->makeInvitation('expired', UserInvitation::STATUS_EXPIRED);
        $this->em->clear();

        self::assertSame($pending->getId(), $invitations->findPendingByEmail($pending->getEmail())?->getId());
        self::assertNull($invitations->findPendingByEmail($completed->getEmail()));
        self::assertNull($invitations->findPendingByEmail($revoked->getEmail()));
        self::assertNull($invitations->findPendingByEmail($expired->getEmail()));
        self::assertNull($invitations->findPendingByEmail('nobody-' . $this->marker() . '@example.test'));
        self::assertNull($invitations->findPendingByEmail("' OR 1=1 -- "));
    }

    public function testLoginIdentifierIsTheEmailFirstThenTheUsername(): void
    {
        $users = self::getContainer()->get(UserRepository::class);
        $this->jane->setUsername('jane-' . $this->marker());
        $this->john->setUsername('shadow-' . $this->marker());
        $this->em->flush();
        $this->em->clear();

        self::assertSame($this->jane->getId(), $users->loadUserByIdentifier($this->jane->getEmail())?->getId());
        self::assertSame($this->jane->getId(), $users->loadUserByIdentifier('jane-' . $this->marker())?->getId());
        self::assertSame($this->john->getId(), $users->loadUserByIdentifier('shadow-' . $this->marker())?->getId());
        self::assertNull($users->loadUserByIdentifier('nobody-' . $this->marker()));
        self::assertNull($users->loadUserByIdentifier(''));
        self::assertNull($users->loadUserByIdentifier("' OR '1'='1"));
    }

    public function testEmailWinsOverAnotherUsersIdenticalUsername(): void
    {
        $users = self::getContainer()->get(UserRepository::class);
        $this->em->getConnection()->executeStatement(
            'UPDATE user SET username = :name WHERE id = :id',
            ['name' => $this->jane->getEmail(), 'id' => $this->john->getId()]
        );
        $this->em->clear();

        self::assertSame($this->jane->getId(), $users->loadUserByIdentifier($this->jane->getEmail())?->getId());
    }

    public function testUpgradePasswordStoresTheNewHashAndRejectsForeignUsers(): void
    {
        $users = self::getContainer()->get(UserRepository::class);

        $users->upgradePassword($this->jane, 'rehashed-value');
        $this->em->clear();
        self::assertSame('rehashed-value', $users->find($this->jane->getId())->getPassword());

        $this->expectException(UnsupportedUserException::class);
        $users->upgradePassword(new InMemoryUser('someone', 'x'), 'rehashed-value');
    }

    private function makeToken(
        User $user,
        string $status = PasswordResetToken::STATUS_PENDING,
        ?\DateTime $expiresAt = null,
        ?\DateTime $createdAt = null,
    ): PasswordResetToken {
        $token = (new PasswordResetToken())->setUser($user)->setCreatedBy($user)->setStatus($status);
        if ($expiresAt !== null) {
            $token->setExpiresAt($expiresAt);
        }
        if ($createdAt !== null) {
            $token->setCreatedAt($createdAt);
        }
        $this->em->persist($token);
        $this->em->flush();

        return $token;
    }

    private function makeInvitation(string $tag, string $status): UserInvitation
    {
        $invitation = (new UserInvitation())
            ->setEmail('invited-' . $tag . '-' . $this->marker() . '@example.test')
            ->setFirstName('Invited')
            ->setLastName('Person')
            ->setCreatedBy($this->jane)
            ->setStatus($status);
        $this->em->persist($invitation);
        $this->em->flush();

        return $invitation;
    }
}
