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
 * queries are compiled and run read-only with a row limit. The product search ranks
 * its hits like the old shop; its matching is covered by ProductSearchApiTest.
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
        yield from self::fieldFilters();
        yield 'products' => [ProductSearchFilter::class, Product::class, [], true];
    }

    /**
     * The filters that match the term in a list of fields.
     *
     * @return iterable<string, array{class-string<AbstractFilter>, class-string, string[], bool}>
     */
    public static function fieldFilters(): iterable
    {
        // filter, entity, searched fields, numeric input also matches the id
        yield 'users' => [UserSearchFilter::class, User::class, ['email', 'firstName', 'lastName', 'username'], false];
        yield 'clients' => [ClientSearchFilter::class, Client::class, ['name', 'code', 'email'], true];
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     * @param string[]                     $fields
     */
    #[DataProvider('fieldFilters')]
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
    #[DataProvider('fieldFilters')]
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
        foreach (self::fieldFilters() as [$filterClass, $entity]) {
            $qb = $this->apply($filterClass, $entity, ['search' => $term]);
            $trimmed = trim($term);

            self::assertStringNotContainsString($trimmed, $qb->getDQL(), $filterClass);
            self::assertSame('%' . $trimmed . '%', $this->parameters($qb)['search_p1'], $filterClass);
            $this->assertRuns($qb);
        }
    }

    /**
     * The product search binds the term (read like the old shop: lower case, without
     * quotes and percent signs) and its words; LIKE wildcards in it are escaped.
     */
    #[DataProvider('hostileTerms')]
    public function testHostileTermsStayInsideTheProductSearchParameters(string $term): void
    {
        $qb = $this->apply(ProductSearchFilter::class, Product::class, ['search' => $term]);

        self::assertStringNotContainsString(trim($term), $qb->getDQL());
        foreach ($this->parameters($qb) as $name => $value) {
            self::assertIsScalar($value, $name);
            if (is_string($value) && str_starts_with($name, 'search')) {
                self::assertDoesNotMatchRegularExpression('/(?<!!)_/', trim($value, '%'), $name . ': a LIKE wildcard in the term is escaped');
            }
        }
        $this->assertRuns($qb);
    }

    public function testProductSearchRanksItsHitsAndKeepsTheTermOutOfTheDql(): void
    {
        $qb = $this->apply(ProductSearchFilter::class, Product::class, ['search' => "  Filter  <b>Blank</b> 50%_ "]);
        $parameters = $this->parameters($qb);

        self::assertStringContainsString('AS HIDDEN search_rank', $qb->getDQL());
        self::assertSame(['search_rank ASC'], array_map('strval', $qb->getDQLPart('orderBy')));
        self::assertContains('%filter blank 50!_%', $parameters, 'tags, white space, case and "%" normalised; "_" escaped');
        self::assertContains('filterblank50', $parameters, 'the part-number form: letters and digits only');
        self::assertContains('%blank%', $parameters, 'each word is bound on its own');
        $this->assertRuns($qb);
    }

    /**
     * @param class-string<AbstractFilter> $filterClass
     * @param class-string                 $entity
     */
    #[DataProvider('filters')]
    public function testArrayValueIsIgnoredInsteadOfFailing(string $filterClass, string $entity): void
    {
        // What ?search[]=a&search[]=b arrives as.
        $qb = $this->apply($filterClass, $entity, ['search' => ['a', 'b']]);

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
        // The select stays as built: the product search orders by a hidden select.
        $rows = (clone $qb)->setMaxResults(1)->getQuery()->getResult();

        self::assertLessThanOrEqual(1, count($rows));
    }
}
