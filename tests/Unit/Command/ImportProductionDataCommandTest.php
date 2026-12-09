<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ImportProductionDataCommand;
use App\Service\OpenPayments;
use App\Service\OrderDocumentStorage;
use App\Service\OrderNumberSequence;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The import empties the webshop database before it refills it. These cases must
 * end before a single statement reaches either database. Both connections are
 * mocks, so nothing here can touch a real database.
 */
final class ImportProductionDataCommandTest extends TestCase
{
    private Connection&MockObject $target;
    private Connection&MockObject $legacy;

    protected function setUp(): void
    {
        $this->target = $this->createMock(Connection::class);
        $this->target->method('getDatabase')->willReturn('reco_target');
        $this->legacy = $this->createMock(Connection::class);
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>, bool}> */
    public static function refusedRuns(): iterable
    {
        yield 'prod without --force' => ['prod', [], [], false];
        yield 'prod with --force but no terminal' => ['prod', ['--force' => true], [], false];
        yield 'prod with --force and a wrong name' => ['prod', ['--force' => true], ['reco'], true];
        yield 'prod, one entity only, no terminal' => ['prod', ['--force' => true, '--entity' => 'user'], [], false];
        yield 'staging without --force' => ['staging', [], [], false];
        yield 'dev full run without a terminal or --force' => ['dev', [], [], false];
        yield 'dev full run with a wrong name' => ['dev', [], ['yes'], true];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $answers
     */
    #[DataProvider('refusedRuns')]
    public function testRefusedRunsChangeNothing(string $environment, array $options, array $answers, bool $interactive): void
    {
        $this->target->expects(self::never())->method('executeStatement');
        $this->legacy->expects(self::never())->method('fetchOne');

        $tester = $this->tester($environment);
        $tester->setInputs($answers);

        self::assertSame(Command::FAILURE, $tester->execute($options, ['interactive' => $interactive]));
        self::assertStringContainsString('Nothing was changed', $this->display($tester));
    }

    public function testAnUnreadableLegacyDatabaseEndsTheRunBeforeAnythingIsEmptied(): void
    {
        $this->legacy->method('fetchOne')->willThrowException(new \RuntimeException('Connection refused'));
        $this->target->expects(self::never())->method('executeStatement');

        $tester = $this->tester('dev');

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true], ['interactive' => false]));
        self::assertStringContainsString('The legacy database cannot be read', $this->display($tester));
    }

    public function testAnEmptyLegacyTableEndsTheRunBeforeAnythingIsEmptied(): void
    {
        $this->legacy->method('fetchOne')->willReturn('0');
        $this->target->expects(self::never())->method('executeStatement');

        $tester = $this->tester('prod');
        $tester->setInputs(['reco_target']);

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true], ['interactive' => true]));
        self::assertStringContainsString('is empty', $this->display($tester));
    }

    /**
     * The old shop writes every discount rule's result into product_account_price_entity
     * (type = the rule). Imported as customer prices AND as a company-wide discount, the
     * percent came off twice and reached products outside the rule. Now: the rule is a
     * discount linked to exactly the products it selects, its rows are no customer prices.
     */
    public function testDiscountRulesBecomeDiscountsOnTheirProductsAndTheirPriceRowsAreNoCustomerPrices(): void
    {
        $inserted = [];
        $statements = [];
        $ruleQueries = [];
        $this->target->method('fetchFirstColumn')->willReturn([]);
        $this->target->method('insert')->willReturnCallback(function (string $table, array $row) use (&$inserted): int {
            $inserted[trim($table, '`')][] = $row;

            return 1;
        });
        $this->target->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$statements): int {
            $statements[] = [$sql, $params];

            return 0;
        });
        $this->target->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []) use (&$inserted): mixed {
            foreach (str_contains($sql, 'part_no') ? $inserted['product'] : [] as $product) {
                if ($product['id'] === $params[0]) {
                    return $product['part_no'];
                }
            }

            return '0';
        });
        // The lowest-id active discount that lists the company and links the product.
        $this->target->method('fetchAllAssociative')->willReturnCallback(function () use (&$inserted): array {
            $applied = [];
            foreach ($inserted['discount'] as $discount) {
                foreach ($inserted['discount_client'] as $client) {
                    foreach ($inserted['product_discount'] as $link) {
                        if ($discount['is_active'] && $client['discount_id'] === $discount['id'] && $link['discount_id'] === $discount['id']) {
                            $key = $client['client_id'] . ':' . $link['product_id'];
                            $applied[$key] = min($applied[$key] ?? PHP_INT_MAX, $discount['id']);
                        }
                    }
                }
            }

            return array_map(static fn (string $key, int $id): array => ['client_id' => explode(':', $key)[0], 'product_id' => explode(':', $key)[1], 'discount_id' => $id], array_keys($applied), $applied);
        });

        $rule = static fn (int $id, string $name, int $percent, string $rules): array => [
            'id' => $id, 'name' => $name, 'is_active' => 1, 'entity_state_id' => 1, 'discount_percent' => $percent,
            'date_from' => '2024-01-01 00:00:00', 'date_to' => '2124-01-01 00:00:00', 'rules' => $rules,
            'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $group = static fn (int $option): string => sprintf('[{"attributeId":"s_324","data":"s.discount_group","search_type":"in","search":{"value":"%d"}}]', $option);
        $product = static fn (int $id): array => [
            'id' => $id, 'name' => 'Part ' . $id, 'code' => 'P-' . $id, 'price_base' => '10.0000',
            'show_on_store' => '{"3":1}', 'entity_state_id' => 1, 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $priceRow = static fn (int $id, int $account, int $productId, ?int $type, ?string $discountPrice, ?string $price = null): array => [
            'id' => $id, 'account_id' => $account, 'product_id' => $productId, 'type' => $type, 'entity_state_id' => 1,
            'price_base' => $price, 'discount_price_base' => $discountPrice, 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];

        $this->legacy->method('fetchOne')->willReturn('1'); // every core table has rows; s_324 is an option list (type 1)
        $this->legacy->method('fetchFirstColumn')->willReturnCallback(function (string $sql) use (&$ruleQueries): array {
            if (str_contains($sql, 'FROM discount_catalog_entity')) {
                return [105, 107, 111];
            }
            $ruleQueries[] = $sql;

            return str_contains($sql, 'configuration_option IN (3716)') ? [1, 2] : [];
        });
        $this->legacy->method('fetchAllAssociative')->willReturnCallback(fn (string $sql): array => match (true) {
            str_starts_with($sql, 'SELECT * FROM discount_catalog_entity') => [
                $rule(105, 'ET -30%', 30, $group(3716)),
                $rule(107, 'special -90%', 90, '[{"attributeId":742,"data":"active","search_type":"eq","search":{"value":"1"}}]'),
                $rule(111, 'Nothing in it', 10, $group(9999)),
            ],
            str_starts_with($sql, 'SELECT * FROM account_entity') => [
                ['id' => 10, 'name' => 'Company A', 'code' => 'A'],
                ['id' => 20, 'name' => 'Company B', 'code' => 'B'],
            ],
            str_contains($sql, 'FROM discount_catalog_account_link_entity') => [
                ['discount_id' => 105, 'client_id' => 10],
                ['discount_id' => 107, 'client_id' => 20],
                ['discount_id' => 111, 'client_id' => 20],
            ],
            str_contains($sql, 'FROM product_entity ORDER BY id') && str_contains($sql, 'OFFSET 0') => [$product(1), $product(2), $product(3)],
            str_contains($sql, 'FROM product_account_price_entity') && str_contains($sql, 'OFFSET 0') => [
                // Rule 105's result for company A, stored for product 1 only (product 2
                // joined the discount group after the old shop last recalculated).
                $priceRow(1, 10, 1, 105, '7.0000'),
                // A real customer price.
                $priceRow(2, 20, 3, null, null, '8.5000'),
            ],
            default => [],
        });

        $tester = $this->tester('dev');
        self::assertSame(Command::SUCCESS, $tester->execute(['--force' => true], ['interactive' => false]), $tester->getDisplay());

        self::assertSame(
            [[20, 3, 8.5]],
            array_map(static fn (array $row): array => [$row['client_id'], $row['product_id'], $row['price']], $inserted['client_product_price']),
            "only the real customer price; the rule's row is not a customer price"
        );
        self::assertSame(
            [[105, 1, '-30.0000'], [107, 0, '-90.0000'], [111, 1, '-10.0000']],
            array_map(static fn (array $row): array => [$row['id'], $row['is_active'], $row['adjustment_percent']], $inserted['discount'])
        );
        self::assertSame(
            [[105, 1], [105, 2]],
            array_map(static fn (array $row): array => [$row['discount_id'], $row['product_id']], $inserted['product_discount']),
            'the rule applies to exactly the products it selects'
        );
        self::assertStringContainsString('s_product_attribute_configuration_id = 324', $ruleQueries[0]);
        self::assertContains(
            ['UPDATE discount SET is_active = 0 WHERE id IN (?)', [[111]]],
            $statements,
            'a rule that selects no product would apply to every product: inactive'
        );

        $display = $this->display($tester);
        self::assertStringContainsString('their product rules are not understood (check the products and activate them in the admin): 107 "special -90%"', $display);
        self::assertStringContainsString('1 company/product pairs get another discount than the old shop stored', $display);
        self::assertStringContainsString('company 10, product P-2: old shop no discount, webshop discount 105', $display);
    }

    /** The console wraps long messages; compare on single spaces. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function tester(string $environment): CommandTester
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->target);

        return new CommandTester(new ImportProductionDataCommand(
            $this->legacy,
            $entityManager,
            $this->createMock(UserPasswordHasherInterface::class),
            new OrderNumberSequence($this->createMock(Connection::class)),
            $environment,
            $this->createMock(OrderDocumentStorage::class),
            new OpenPayments(),
        ));
    }
}
