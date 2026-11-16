<?php

declare(strict_types=1);

namespace App\Tests\Unit\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use App\Entity\Address;
use App\Entity\Client;
use App\Entity\User;
use App\Filter\MissingDeliveryAddressFilter;
use App\Filter\NoClientFilter;
use App\Filter\NoRoleFilter;
use App\Security\Roles;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The boolean flag filters (?hasClient, ?hasRole, ?hasActiveDeliveryAddress),
 * applied to a real QueryBuilder. Read-only.
 */
final class FlagFiltersTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ManagerRegistry $registry;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->registry = self::getContainer()->get(ManagerRegistry::class);
    }

    /** @return iterable<string, array{mixed}> */
    public static function truthy(): iterable
    {
        yield 'true' => ['true'];
        yield '1' => ['1'];
        yield 'on' => ['on'];
        yield 'yes' => ['yes'];
        yield 'boolean true' => [true];
    }

    /** @return iterable<string, array{mixed}> */
    public static function falsy(): iterable
    {
        yield 'false' => ['false'];
        yield '0' => ['0'];
        yield 'off' => ['off'];
        yield 'no' => ['no'];
        yield 'empty string' => [''];
        yield 'boolean false' => [false];
    }

    /** @return iterable<string, array{mixed}> */
    public static function notBoolean(): iterable
    {
        yield 'word' => ['maybe'];
        yield 'number' => ['2'];
        yield 'sql' => ["1' OR '1'='1"];
        yield 'array' => [['true']];
        yield 'nested array' => [['a' => ['b' => 'true']]];
        yield 'very long' => [str_repeat('true', 5000)];
    }

    #[DataProvider('truthy')]
    public function testHasClientTrueKeepsUsersWithAClient(mixed $value): void
    {
        $qb = $this->apply(NoClientFilter::class, User::class, ['hasClient' => $value]);

        self::assertSame('SELECT o FROM ' . User::class . ' o WHERE o.client IS NOT NULL', $qb->getDQL());
        $this->assertRuns($qb);
    }

    #[DataProvider('falsy')]
    public function testHasClientFalseKeepsUsersWithoutAClient(mixed $value): void
    {
        $qb = $this->apply(NoClientFilter::class, User::class, ['hasClient' => $value]);

        self::assertSame('SELECT o FROM ' . User::class . ' o WHERE o.client IS NULL', $qb->getDQL());
        $this->assertRuns($qb);
    }

    #[DataProvider('truthy')]
    public function testHasRoleTrueKeepsUsersWithAFunctionalRole(mixed $value): void
    {
        $qb = $this->apply(NoRoleFilter::class, User::class, ['hasRole' => $value]);

        self::assertSame(
            'SELECT o FROM ' . User::class . ' o WHERE (o.roles LIKE :functionalRole_p1 OR o.roles LIKE :functionalRole_p2'
            . ' OR o.roles LIKE :functionalRole_p3 OR o.roles LIKE :functionalRole_p4 OR o.roles LIKE :functionalRole_p5)',
            $qb->getDQL()
        );
        self::assertSame(
            array_map(static fn (string $role) => '%' . $role . '%', Roles::FUNCTIONAL),
            array_values($this->parameters($qb)),
            'one bound pattern per functional role'
        );
        $this->assertRuns($qb);
    }

    #[DataProvider('falsy')]
    public function testHasRoleFalseKeepsUsersWithoutAnyFunctionalRole(mixed $value): void
    {
        $qb = $this->apply(NoRoleFilter::class, User::class, ['hasRole' => $value]);

        self::assertStringContainsString(' WHERE NOT (o.roles LIKE :functionalRole_p1 OR ', $qb->getDQL());
        self::assertCount(count(Roles::FUNCTIONAL), $this->parameters($qb));
        $this->assertRuns($qb);
    }

    #[DataProvider('truthy')]
    public function testHasActiveDeliveryAddressTrueUsesAnExistsSubquery(mixed $value): void
    {
        $qb = $this->apply(MissingDeliveryAddressFilter::class, Client::class, ['hasActiveDeliveryAddress' => $value]);

        self::assertSame(
            'SELECT o FROM ' . Client::class . ' o WHERE EXISTS (SELECT deliveryAddress_a1.id FROM ' . Address::class
            . ' deliveryAddress_a1 WHERE deliveryAddress_a1.client = o AND deliveryAddress_a1.isActive = true'
            . ' AND deliveryAddress_a1.isDelivery = true)',
            $qb->getDQL()
        );
        self::assertSame([], $this->parameters($qb));
        $this->assertRuns($qb);
    }

    #[DataProvider('falsy')]
    public function testHasActiveDeliveryAddressFalseNegatesTheSubquery(mixed $value): void
    {
        $qb = $this->apply(MissingDeliveryAddressFilter::class, Client::class, ['hasActiveDeliveryAddress' => $value]);

        self::assertStringContainsString(' WHERE NOT EXISTS (SELECT deliveryAddress_a1.id FROM ', $qb->getDQL());
        $this->assertRuns($qb);
    }

    #[DataProvider('notBoolean')]
    public function testValuesThatAreNotBooleansAreIgnoredByEveryFlagFilter(mixed $value): void
    {
        $cases = [
            [NoClientFilter::class, User::class, 'hasClient'],
            [NoRoleFilter::class, User::class, 'hasRole'],
            [MissingDeliveryAddressFilter::class, Client::class, 'hasActiveDeliveryAddress'],
        ];
        foreach ($cases as [$filterClass, $entity, $property]) {
            $qb = $this->apply($filterClass, $entity, [$property => $value]);

            self::assertSame("SELECT o FROM $entity o", $qb->getDQL(), $filterClass);
            self::assertSame([], $this->parameters($qb), $filterClass);
        }
    }

    public function testOtherPropertiesAreIgnored(): void
    {
        $filters = ['search' => 'true', 'isActive' => 'true', 'hasclient' => 'true'];

        foreach ([[NoClientFilter::class, User::class], [NoRoleFilter::class, User::class], [MissingDeliveryAddressFilter::class, Client::class]] as [$filterClass, $entity]) {
            self::assertSame("SELECT o FROM $entity o", $this->apply($filterClass, $entity, $filters)->getDQL(), $filterClass);
        }
    }

    public function testFiltersCombineOnOneQuery(): void
    {
        $qb = $this->em->getRepository(User::class)->createQueryBuilder('o');
        $names = new QueryNameGenerator();
        $context = ['filters' => ['hasClient' => 'false', 'hasRole' => 'false']];
        (new NoClientFilter($this->registry))->apply($qb, $names, User::class, null, $context);
        (new NoRoleFilter($this->registry))->apply($qb, $names, User::class, null, $context);

        self::assertStringContainsString('WHERE o.client IS NULL AND (NOT (o.roles LIKE', $qb->getDQL());
        $this->assertRuns($qb);
    }

    public function testDescriptionsDocumentABooleanParameter(): void
    {
        $cases = [
            [NoClientFilter::class, User::class, 'hasClient'],
            [NoRoleFilter::class, User::class, 'hasRole'],
            [MissingDeliveryAddressFilter::class, Client::class, 'hasActiveDeliveryAddress'],
        ];
        foreach ($cases as [$filterClass, $entity, $property]) {
            $description = (new $filterClass($this->registry))->getDescription($entity);

            self::assertSame([$property], array_keys($description));
            self::assertSame($property, $description[$property]['property']);
            self::assertSame('bool', $description[$property]['type']);
            self::assertFalse($description[$property]['required']);
        }
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     * @param array<string, mixed>         $filters
     */
    private function apply(string $filterClass, string $entity, array $filters): QueryBuilder
    {
        $qb = $this->em->getRepository($entity)->createQueryBuilder('o');
        (new $filterClass($this->registry))->apply($qb, new QueryNameGenerator(), $entity, null, ['filters' => $filters]);

        return $qb;
    }

    /** @return array<string, mixed> */
    private function parameters(QueryBuilder $qb): array
    {
        $parameters = [];
        foreach ($qb->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter->getValue();
        }

        return $parameters;
    }

    /** The generated DQL compiles and the database accepts it. */
    private function assertRuns(QueryBuilder $qb): void
    {
        $rows = (clone $qb)->select('o.id')->setMaxResults(1)->getQuery()->getScalarResult();

        self::assertLessThanOrEqual(1, count($rows));
    }
}
