<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\CreateTestUsersCommand;
use App\Command\Support\FixturePassword;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The seeding command creates missing accounts only. It must never reset the
 * password or the roles of an existing account (on a shared database that would
 * take the account over), and outside dev and test it neither uses nor prints the
 * development default. The EntityManager is a mock: nothing reaches a database.
 */
final class CreateTestUsersCommandTest extends TestCase
{
    private mixed $appEnv = null;
    private bool $hadAppEnv = false;

    protected function setUp(): void
    {
        $this->hadAppEnv = array_key_exists('APP_ENV', $_SERVER);
        $this->appEnv = $_SERVER['APP_ENV'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadAppEnv) {
            $_SERVER['APP_ENV'] = $this->appEnv;
        } else {
            unset($_SERVER['APP_ENV']);
        }
    }

    public function testAnExistingAccountIsLeftUnchanged(): void
    {
        $_SERVER['APP_ENV'] = 'dev';
        $existing = (new User())->setEmail('admin@starlinger.com');
        $existing->setPassword('the-real-hash');
        $existing->setRoles(['ROLE_CLIENT']);

        $persisted = [];
        $hasher = $this->createMock(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturnCallback(static function (User $user): string {
            self::assertNotSame('admin@starlinger.com', $user->getEmail(), 'the existing account must not be re-hashed');

            return 'new-hash';
        });

        $tester = new CommandTester(new CreateTestUsersCommand(
            $this->entityManager(['admin@starlinger.com' => $existing], $persisted),
            $hasher
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame('the-real-hash', $existing->getPassword());
        self::assertSame(['ROLE_CLIENT', 'ROLE_USER'], $existing->getRoles());
        self::assertNotContains($existing, $persisted);
        self::assertCount(3, $persisted, 'the three missing accounts are created');
        self::assertStringContainsString('Exists, left unchanged: admin@starlinger.com', $tester->getDisplay());
    }

    public function testOutsideDevAndTestNothingIsCreatedWithoutAnExplicitPassword(): void
    {
        $_SERVER['APP_ENV'] = 'staging';
        $persisted = [];

        $tester = new CommandTester(new CreateTestUsersCommand(
            $this->entityManager([], $persisted),
            $this->createMock(UserPasswordHasherInterface::class)
        ));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame([], $persisted);
    }

    public function testOutsideDevAndTestThePasswordIsNotPrinted(): void
    {
        $_SERVER['APP_ENV'] = 'prod';
        $persisted = [];

        $tester = new CommandTester(new CreateTestUsersCommand(
            $this->entityManager([], $persisted),
            $this->createMock(UserPasswordHasherInterface::class)
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['--password' => 'Explicit-Seed-Pass-9']));
        self::assertStringNotContainsString('Explicit-Seed-Pass-9', $tester->getDisplay());
        self::assertStringNotContainsString(FixturePassword::DEV_DEFAULT, $tester->getDisplay());
    }

    /**
     * @param array<string, User> $byEmail
     * @param list<object> $persisted
     */
    private function entityManager(array $byEmail, array &$persisted): EntityManagerInterface
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?User => $byEmail[$criteria['email'] ?? ''] ?? null
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        return $entityManager;
    }
}
