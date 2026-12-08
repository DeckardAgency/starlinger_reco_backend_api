<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\Entity\Client;
use App\Entity\User;
use App\EventListener\UserAuditListener;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class UserAuditListenerTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>, ?int}> */
    private array $audited = [];
    private UserAuditListener $listener;

    protected function setUp(): void
    {
        $this->audited = [];
        $audit = $this->createStub(AuditLogger::class);
        $audit->method('log')->willReturnCallback(function (string $event, array $context = [], ?int $target = null): void {
            $this->audited[] = [$event, $context, $target];
        });
        $this->listener = new UserAuditListener($audit);
    }

    public function testCreationIsAuditedWithSortedRolesWithoutTheImplicitOne(): void
    {
        $user = $this->user(['ROLE_USER', 'ROLE_FINANCE', 'ROLE_CLIENT']);
        $user->setClient((new Client())->setId(4));

        $this->listener->postPersist(new PostPersistEventArgs($user, $this->em([])));

        self::assertSame([[
            'user.created',
            ['target_email' => 'jane@example.test', 'roles' => ['ROLE_CLIENT', 'ROLE_FINANCE'], 'client_id' => 4],
            12,
        ]], $this->audited);
    }

    public function testRoleChangeIsAuditedWithOldAndNewRoles(): void
    {
        $user = $this->user(['ROLE_ADMIN']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em([
            'roles' => [['ROLE_CLIENT', 'ROLE_USER'], ['ROLE_ADMIN']],
        ])));

        self::assertSame([[
            'user.roles_changed',
            ['target_email' => 'jane@example.test', 'old_roles' => ['ROLE_CLIENT'], 'new_roles' => ['ROLE_ADMIN']],
            12,
        ]], $this->audited);
    }

    public function testReorderedOrImplicitOnlyRoleChangesAreNotAudited(): void
    {
        $user = $this->user(['ROLE_CLIENT', 'ROLE_FINANCE']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em([
            'roles' => [['ROLE_FINANCE', 'ROLE_CLIENT'], ['ROLE_CLIENT', 'ROLE_FINANCE', 'ROLE_USER', 'ROLE_CLIENT']],
        ])));

        self::assertSame([], $this->audited);
    }

    public function testActivationAndDeactivationAreAudited(): void
    {
        $user = $this->user(['ROLE_CLIENT']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em(['isActive' => [true, false]])));
        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em(['isActive' => [false, true]])));

        self::assertSame([
            ['user.active_changed', ['target_email' => 'jane@example.test', 'old_is_active' => true, 'new_is_active' => false], 12],
            ['user.active_changed', ['target_email' => 'jane@example.test', 'old_is_active' => false, 'new_is_active' => true], 12],
        ], $this->audited);
    }

    public function testCompanyEmailAndUsernameChangesAreAuditedWithOldAndNewValues(): void
    {
        $user = $this->user(['ROLE_CLIENT']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em([
            'client' => [(new Client())->setId(4), (new Client())->setId(9)],
            'email' => ['old@example.test', 'jane@example.test'],
            'username' => [null, 'jane'],
        ])));

        self::assertSame([
            ['user.client_changed', ['target_email' => 'jane@example.test', 'old_client_id' => 4, 'new_client_id' => 9], 12],
            ['user.email_changed', ['target_email' => 'jane@example.test', 'old_email' => 'old@example.test', 'new_email' => 'jane@example.test'], 12],
            ['user.username_changed', ['target_email' => 'jane@example.test', 'old_username' => null, 'new_username' => 'jane'], 12],
        ], $this->audited);
    }

    public function testLeavingOrJoiningACompanyIsAudited(): void
    {
        $user = $this->user(['ROLE_CLIENT']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em(['client' => [(new Client())->setId(4), null]])));
        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em(['client' => [null, (new Client())->setId(4)]])));

        self::assertSame([[4, null], [null, 4]], array_map(
            static fn (array $record): array => [$record[1]['old_client_id'], $record[1]['new_client_id']],
            $this->audited
        ));
    }

    public function testUnrelatedOrNoOpChangesAreNotAudited(): void
    {
        $user = $this->user(['ROLE_CLIENT']);

        $this->listener->postUpdate(new PostUpdateEventArgs($user, $this->em([
            'firstName' => ['Jane', 'Janet'],
            'password' => ['old-hash', 'new-hash'],
            'isActive' => [true, true],
        ])));

        self::assertSame([], $this->audited);
    }

    public function testRoleAndActiveChangeInOneFlushGiveTwoRecords(): void
    {
        $this->listener->postUpdate(new PostUpdateEventArgs($this->user(['ROLE_CLIENT_ADMIN']), $this->em([
            'roles' => [['ROLE_CLIENT'], ['ROLE_CLIENT_ADMIN']],
            'isActive' => [false, true],
        ])));

        self::assertSame(['user.roles_changed', 'user.active_changed'], array_column($this->audited, 0));
    }

    public function testDeletionIsAuditedAfterTheDeleteWithTheIdRememberedBefore(): void
    {
        $user = $this->user(['ROLE_CLIENT']);
        $em = $this->em([]);

        $this->listener->preRemove(new PreRemoveEventArgs($user, $em));
        self::assertSame([], $this->audited, 'nothing is reported before the delete happened');

        $this->listener->postRemove(new PostRemoveEventArgs($user, $em));
        self::assertSame([['user.deleted', ['target_email' => 'jane@example.test'], 12]], $this->audited);

        // A second postRemove for the same object reports nothing more.
        $this->listener->postRemove(new PostRemoveEventArgs($user, $em));
        self::assertCount(1, $this->audited);
    }

    public function testOtherEntitiesAreIgnored(): void
    {
        $client = new Client();
        $em = $this->em(['roles' => [[], ['ROLE_ADMIN']], 'isActive' => [true, false]]);

        $this->listener->postPersist(new PostPersistEventArgs($client, $em));
        $this->listener->postUpdate(new PostUpdateEventArgs($client, $em));
        $this->listener->preRemove(new PreRemoveEventArgs($client, $em));
        $this->listener->postRemove(new PostRemoveEventArgs($client, $em));

        self::assertSame([], $this->audited);
    }

    /** @param string[] $roles */
    private function user(array $roles): User
    {
        $user = (new User())->setId(12)->setEmail('jane@example.test');
        $user->setRoles($roles);

        return $user;
    }

    /** @param array<string, array{mixed, mixed}> $changeSet */
    private function em(array $changeSet): EntityManagerInterface
    {
        $uow = $this->createStub(UnitOfWork::class);
        $uow->method('getEntityChangeSet')->willReturn($changeSet);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);

        return $em;
    }
}
