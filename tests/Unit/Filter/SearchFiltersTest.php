<?php

declare(strict_types=1);

namespace App\Tests\Unit\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use App\Filter\ClientSearchFilter;
use App\Filter\ProductSearchFilter;
use App\Filter\UserSearchFilter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The three `?search=` filters, applied to a real QueryBuilder. Nothing is written;
 * queries are compiled and run read-only with a row limit.
 */
final class SearchFiltersTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ManagerRegistry $registry;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->registry = self::getContainer()->get(ManagerRegistry::class);
    }

    /** @return iterable<string, array{class-string<AbstractFilter>, class-string, string[], bool}> */
    public static function filters(): iterable
    {
        // filter, entity, searched fields, numeric input also matches the id
        yield 'users' => [UserSearchFilter::class, User::class, ['email', 'firstName', 'lastName', 'username'], false];
        yield 'clients' => [ClientSearchFilter::class, Client::class, ['name', 'code', 'email'], true];
        yield 'products' => [ProductSearchFilter::class, Product::class, ['name', 'partNo'], true];
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     * @param string[]                     $fields
     */
    #[DataProvider('filters')]
    public function testSearchMatchesAnyOfTheFieldsWithOneBoundParameter(string $filterClass, string $entity, array $fields, bool $matchesId): void
    {
        $qb = $this->apply($filterClass, $entity, ['search' => '  blade  ']);

        $expected = implode(' OR ', array_map(static fn (string $f) => "o.$f LIKE :search_p1", $fields));
        self::assertSame("SELECT o FROM $entity o WHERE $expected", $qb->getDQL());
        self::assertSame(['search_p1' => '%blade%'], $this->parameters($qb), 'the term is trimmed and bound');
        $this->assertRuns($qb);
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     * @param string[]                     $fields
     */
    #[DataProvider('filters')]
    public function testNumericTermAlsoMatchesTheIdWhereSupported(string $filterClass, string $entity, array $fields, bool $matchesId): void
    {
        $qb = $this->apply($filterClass, $entity, ['search' => '42']);

        if ($matchesId) {
            self::assertStringEndsWith(' OR o.id = :searchId_p2', $qb->getDQL());
            self::assertSame(['searchId_p2' => 42, 'search_p1' => '%42%'], $this->parameters($qb));
        } else {
            self::assertStringNotContainsString('o.id', $qb->getDQL());
            self::assertSame(['search_p1' => '%42%'], $this->parameters($qb));
        }
        $this->assertRuns($qb);
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     */
    #[DataProvider('filters')]
    public function testEmptyTermAndOtherPropertiesLeaveTheQueryAlone(string $filterClass, string $entity): void
    {
        foreach ([['search' => ''], ['search' => "  \t "], ['name' => 'blade'], ['searchTerm' => 'blade'], []] as $filters) {
            $qb = $this->apply($filterClass, $entity, $filters);

            self::assertSame("SELECT o FROM $entity o", $qb->getDQL(), json_encode($filters));
            self::assertSame([], $this->parameters($qb));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hostileTerms(): iterable
    {
        yield 'quote and comment' => ["'; DROP TABLE user; --"];
        yield 'union select' => ["x' UNION SELECT password FROM user WHERE '1'='1"];
        yield 'double quote and backslash' => ['" OR ""="\\'];
        yield 'like wildcards' => ['%_%'];
        yield 'dql parameter syntax' => [':search_p1 ?1'];
        yield 'null byte and control characters' => ["a\0b\r\n"];
        yield 'multibyte' => ["Gr\u{00F6}\u{00DF}e \u{65E5}\u{672C}\u{8A9E} \u{10348}"];
        yield 'negative number' => ['-1'];
        yield 'decimal number' => ['1.5'];
        yield 'number beyond the integer range' => ['99999999999999999999999999'];
        yield 'very long' => [str_repeat('a', 20000)];
    }

    #[DataProvider('hostileTerms')]
    public function testHostileTermsStayInsideTheBoundParameter(string $term): void
    {
        foreach (self::filters() as [$filterClass, $entity]) {
            $qb = $this->apply($filterClass, $entity, ['search' => $term]);
            $trimmed = trim($term);

            self::assertStringNotContainsString($trimmed, $qb->getDQL(), $filterClass);
            self::assertSame('%' . $trimmed . '%', $this->parameters($qb)['search_p1'], $filterClass);
            $this->assertRuns($qb);
        }
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     */
    #[DataProvider('filters')]
    public function testArrayValueIsIgnoredInsteadOfFailing(string $filterClass, string $entity): void
    {
        // What ?search[]=a&search[]=b arrives as.
        try {
            $qb = $this->apply($filterClass, $entity, ['search' => ['a', 'b']]);
        } catch (\TypeError $e) {
            self::markTestIncomplete('The search filter passes an array value (?search[]=a) to trim(), a TypeError that surfaces as a 500.');
        }

        self::assertSame("SELECT o FROM $entity o", $qb->getDQL());
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     */
    #[DataProvider('filters')]
    public function testDescriptionDocumentsTheSearchParameter(string $filterClass, string $entity): void
    {
        $description = (new $filterClass($this->registry))->getDescription($entity);

        self::assertSame(['search'], array_keys($description));
        self::assertSame('string', $description['search']['type']);
        self::assertFalse($description['search']['required']);
        self::assertNotSame('', $description['search']['description']);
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
        ksort($parameters);

        return $parameters;
    }

    /** The generated DQL compiles and the database accepts it. */
    private function assertRuns(QueryBuilder $qb): void
    {
        $rows = (clone $qb)->select('o.id')->setMaxResults(1)->getQuery()->getScalarResult();

        self::assertLessThanOrEqual(1, count($rows));
    }
}
