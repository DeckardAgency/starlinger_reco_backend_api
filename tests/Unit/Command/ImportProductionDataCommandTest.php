<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ImportProductionDataCommand;
use App\Service\MediaUploader;
use App\Service\OpenPayments;
use App\Service\OrderDocumentStorage;
use App\Service\OrderNumberSequence;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The import empties the webshop database before it refills it. These cases must
 * end before a single statement reaches either database. Both connections are
 * mocks, so nothing here can touch a real database.
 */
final class ImportProductionDataCommandTest extends TestCase
{
    private Connection&MockObject $target;
    private Connection&MockObject $legacy;
    private ImportProductionDataCommand $command;
    private BufferedOutput $buffer;
    private string $printedSoFar = '';
    private ?string $mediaRoot = null;
    /** @var array<string, list<mixed>> */
    private array $written = [];

    protected function tearDown(): void
    {
        if ($this->mediaRoot !== null) {
            (new Filesystem())->remove($this->mediaRoot);
        }
    }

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
        $run = $this->importLegacyShop();

        self::assertSame(
            [[20, 3, 8.506]],
            array_map(static fn (array $row): array => [$row['client_id'], $row['product_id'], $row['price']], $run['inserted']['client_product_price']),
            "only the real customer price; the rule's row is not a customer price"
        );
        self::assertSame(
            [[105, 1, '-30.0000'], [107, 0, '-90.0000'], [111, 1, '-10.0000']],
            array_map(static fn (array $row): array => [$row['id'], $row['is_active'], $row['adjustment_percent']], $run['inserted']['discount'])
        );
        self::assertSame(
            [[105, 1], [105, 2]],
            array_map(static fn (array $row): array => [$row['discount_id'], $row['product_id']], $run['inserted']['product_discount']),
            'the rule applies to exactly the products it selects'
        );
        self::assertStringContainsString('s_product_attribute_configuration_id = 324', $run['ruleQueries'][0]);
        self::assertContains(
            ['UPDATE discount SET is_active = 0 WHERE id IN (?)', [[111]]],
            $run['statements'],
            'a rule that selects no product would apply to every product: inactive'
        );
        self::assertStringContainsString('their product rules are not understood (check the products and activate them in the admin): 107 "special -90%"', $run['display']);
        self::assertStringContainsString('1 company/product pairs get another discount than the old shop stored', $run['display']);
        self::assertStringContainsString('company 10, product P-2: old shop no discount, webshop discount 105', $run['display']);
    }

    /** A price has at most 2 decimals; the old shop stores 4. */
    public function testLegacyPricesWithMoreThanTwoDecimalsAreRoundedToCentsAndNamed(): void
    {
        $run = $this->importLegacyShop();

        self::assertSame(
            [['product', ['price' => 12.35], ['id' => 3]], ['client_product_price', ['price' => 8.51], ['id' => 2]]],
            $run['updates']
        );
        self::assertStringContainsString(
            'Prices with more than 2 decimals, rounded to cents: product P-3: 12.346 to 12.35 client_product_price 2: 8.506 to 8.51',
            $run['display']
        );
    }

    /**
     * A full import of a small legacy shop: two companies, three products, discount
     * rules and price rows. Both connections are mocks; the target records what is written.
     *
     * @return array{inserted: array<string, list<array<string, mixed>>>, statements: list<array{string, array<mixed>}>, updates: list<array{string, array<string, mixed>, array<string, mixed>}>, ruleQueries: list<string>, display: string}
     */
    private function importLegacyShop(): array
    {
        $inserted = [];
        $statements = [];
        $updates = [];
        $ruleQueries = [];
        $this->target->method('fetchFirstColumn')->willReturn([]);
        $this->target->method('insert')->willReturnCallback(function (string $table, array $row) use (&$inserted): int {
            $inserted[trim($table, '`')][] = $row;

            return 1;
        });
        $this->target->method('update')->willReturnCallback(function (string $table, array $data, array $criteria) use (&$updates): int {
            $updates[] = [$table, $data, $criteria];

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
        $this->target->method('fetchAllAssociative')->willReturnCallback(function (string $sql) use (&$inserted): array {
            if (str_contains($sql, 'AS label, price FROM product')) {
                return array_map(static fn (array $row): array => ['id' => $row['id'], 'label' => $row['part_no'], 'price' => $row['price']], $inserted['product']);
            }
            if (str_contains($sql, 'AS label, price FROM client_product_price')) {
                return array_map(static fn (array $row): array => ['id' => $row['id'], 'label' => $row['id'], 'price' => $row['price']], $inserted['client_product_price']);
            }

            // The lowest-id active discount that lists the company and links the product.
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
        $product = static fn (int $id, string $price = '10.0000'): array => [
            'id' => $id, 'name' => 'Part ' . $id, 'code' => 'P-' . $id, 'price_base' => $price,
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
            if (str_contains($sql, 'order_state_id')) {
                return []; // no orders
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
            str_contains($sql, 'FROM product_entity ORDER BY id') && str_contains($sql, 'OFFSET 0') => [$product(1), $product(2), $product(3, '12.3460')],
            str_contains($sql, 'FROM product_account_price_entity') && str_contains($sql, 'OFFSET 0') => [
                // Rule 105's result for company A, stored for product 1 only (product 2
                // joined the discount group after the old shop last recalculated).
                $priceRow(1, 10, 1, 105, '7.0000'),
                // A real customer price.
                $priceRow(2, 20, 3, null, null, '8.5060'),
            ],
            default => [],
        });

        $tester = $this->tester('dev');
        self::assertSame(Command::SUCCESS, $tester->execute(['--force' => true], ['interactive' => false]), $tester->getDisplay());

        return [
            'inserted' => $inserted,
            'statements' => $statements,
            'updates' => $updates,
            'ruleQueries' => $ruleQueries,
            'display' => $this->display($tester),
        ];
    }

    public function testProductsKeepTheEnglishMetaDescriptionForTheSearch(): void
    {
        $this->legacy->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [], // product_product_group_link_entity
            [
                $this->legacyProduct(112359, ['meta_description' => '{"3":"FILTER BLANK D125,3 \\/ MESH 20","6":"FILTERRONDE D125,3"}']),
                $this->legacyProduct(112360, ['meta_description' => '{"3":"  "}']),
                $this->legacyProduct(112361, ['meta_description' => null]),
            ],
            [],
        );
        $inserted = [];
        $this->target->method('insert')->willReturnCallback(static function (string $table, array $row) use (&$inserted): int {
            $inserted[$row['id']] = $row;

            return 1;
        });

        $command = $this->command('dev');
        $io = new \ReflectionProperty($command, 'io');
        $io->setValue($command, new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
        (new \ReflectionMethod($command, 'importProducts'))->invoke($command, $this->legacy, $this->target, 'unused');

        self::assertSame('FILTER BLANK D125,3 / MESH 20', $inserted[112359]['search_text']);
        self::assertNull($inserted[112360]['search_text'], 'blank: nothing to search');
        self::assertNull($inserted[112361]['search_text']);
    }

    /**
     * A product_entity row as the old shop stores it (per-store JSON texts).
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function legacyProduct(int $id, array $overrides): array
    {
        return $overrides + [
            'id' => $id,
            'name' => '{"3":"FILTER BLANK","6":"FILTERRONDE"}',
            'code' => 'AZRE-' . $id,
            'catalog_code' => 'AZRE-' . $id,
            'description' => '{"3":""}',
            'short_description' => null,
            'url' => null,
            'price_base' => '64.0000',
            'qty_step' => '100.0000',
            'entity_state_id' => 1,
            'active' => 1,
            'is_visible' => 1,
            'is_saleable' => 1,
            'qty' => '9999.0000',
            'created' => '2024-02-29 14:50:26',
            'modified' => '2024-02-29 14:50:26',
        ];
    }

    public function testOrderStatesAreMappedByTheirCodeNotTheirName(): void
    {
        $this->givenLegacyShop([
            'FROM order_state_entity' => [
                ['id' => 1, 'name' => 'New', 'state_code' => 'new'],
                ['id' => 7, 'name' => 'Ready for shipment', 'state_code' => 'ready_to_ship'],
                ['id' => 9, 'name' => 'Completed', 'state_code' => 'completed'],
                ['id' => 10, 'name' => 'Djelomicno isporuceno', 'state_code' => 'partially_delivered'],
                ['id' => 12, 'name' => 'Archived', 'state_code' => 'archived'],
            ],
        ], ['order_state_id' => [1, 9]]);

        $this->step('buildLookupMaps', $this->legacy);

        self::assertSame(
            [1 => 'new', 7 => 'ready_for_shipment', 9 => 'delivered', 10 => 'delivered'],
            $this->property('orderStateMap'),
            'completed and partially delivered are final in the old shop: delivered'
        );
        self::assertStringContainsString('Order states without a mapping, used by no imported order: archived', $this->printed());
    }

    public function testAnOrderInAStateWithoutMappingEndsTheRunBeforeAnythingIsEmptied(): void
    {
        $this->legacy->method('fetchOne')->willReturn('1');
        $this->givenLegacyShop(
            ['FROM order_state_entity' => [['id' => 1, 'state_code' => 'new'], ['id' => 11, 'state_code' => 'on_hold']]],
            ['order_state_id' => [1, 11]]
        );
        $this->target->expects(self::never())->method('executeStatement');

        $tester = $this->tester('dev');

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true], ['interactive' => false]));
        self::assertStringContainsString('in states the import cannot map (11 "on_hold")', $this->display($tester));
        self::assertStringContainsString('Nothing was changed', $this->display($tester));
    }

    /** The old shop's state history becomes the order's history, with who and when. */
    public function testTheOrderHistoryComesFromTheStateHistoryWithWhoAndWhen(): void
    {
        $history = static fn (int $id, int $order, int $state, string $by): array => [
            'id' => $id, 'order_id' => $order, 'order_state_id' => $state, 'created' => sprintf('2025-01-0%d 10:00:00', $id), 'created_by' => $by,
        ];
        $this->givenLegacyShop([
            'FROM user_entity' => [['id' => 7, 'username' => 'Buyer@Example.test', 'email' => 'buyer@example.test'], ['id' => 8, 'username' => 'gone', 'email' => 'gone@example.test']],
            'FROM order_state_entity' => [['id' => 1, 'state_code' => 'new'], ['id' => 8, 'state_code' => 'shipped'], ['id' => 9, 'state_code' => 'completed']],
            'FROM order_state_history_entity' => [
                $history(1, 50, 1, 'buyer@example.test'),
                $history(2, 50, 1, 'BUYER@example.test'),
                $history(3, 50, 8, 'system'),
                $history(4, 50, 9, 'gone'),
                $history(5, 51, 1, 'buyer@example.test'),
            ],
        ]);
        $this->step('buildLookupMaps', $this->legacy);
        (new \ReflectionProperty($this->command, 'importedIds'))->setValue($this->command, ['order' => [50 => true], 'user' => [7 => true]]);

        $this->step('importOrderLogs', $this->legacy, $this->target, 'unused');

        $logs = $this->written('order_log');
        self::assertSame([1, 2, 3, 4], array_keys($logs), 'only the history of imported orders');
        self::assertSame(
            [['draft', 'new', 7], ['new', 'new', 7], ['new', 'shipped', null], ['shipped', 'delivered', null]],
            array_map(static fn (array $log): array => [$log['previous_status'], $log['new_status'], $log['changed_by_id']], array_values($logs))
        );
        self::assertSame('2025-01-03 10:00:00', $logs[3]['created_at']);
        self::assertSame(['source' => 'old shop', 'legacy_id' => 3, 'legacy_state' => 'shipped', 'changed_by' => 'system'], json_decode($logs[3]['metadata'], true));
        self::assertSame('completed', json_decode($logs[4]['metadata'], true)['legacy_state']);
        self::assertSame('gone', json_decode($logs[4]['metadata'], true)['changed_by'], 'a login that is not imported stays named');
    }

    /**
     * An order the old shop sent to abas gets a final ERP state (a NULL state can be sent
     * again); its state comes from the state code and it was dispatched when it first
     * entered "shipped".
     */
    public function testImportedOrdersKeepTheirAbasHandoffStateAndDispatchDate(): void
    {
        $this->givenLegacyShop([
            'FROM order_state_entity' => [['id' => 3, 'state_code' => 'delivered'], ['id' => 8, 'state_code' => 'shipped'], ['id' => 9, 'state_code' => 'completed']],
            'SELECT * FROM order_entity' => [
                $this->legacyOrder(234, ['order_state_id' => 3, 'sent_to_erp' => 1, 'remote_code' => 'Webshop-lite-Prod-00004', 'date_sent_to_erp' => '2024-10-10 14:16:03']),
                $this->legacyOrder(298, ['order_state_id' => 9, 'sent_to_erp' => 1, 'remote_code' => 'Webshop-lite-Prod-00068', 'date_sent_to_erp' => '2026-10-30 12:01:40']),
                $this->legacyOrder(301, ['order_state_id' => 3, 'sent_to_erp' => 0]),
            ],
            'FROM order_document_entity' => [['order_id' => 234, 'confirmed_at' => '2024-10-10 14:20:00']],
            'FROM order_state_history_entity' => [['order_id' => 234, 'dispatched_at' => '2024-10-12 09:00:00']],
        ]);
        $this->step('buildLookupMaps', $this->legacy);
        $this->givenImported(['client' => [318319 => true]], ['accountUserMap' => [318319 => 11810]]);

        $this->step('importOrders', $this->legacy, $this->target, 'unused');

        $orders = $this->written('order');
        self::assertSame(['delivered', 'delivered', 'delivered'], array_column($orders, 'status'), 'completed is final: delivered');
        self::assertSame([ImportProductionDataCommand::ERP_STATUS_OF_SENT_ORDERS, 'confirmed', null], array_column($orders, 'erp_status'));
        self::assertSame(['2024-10-10 14:20:00', null, null], array_column($orders, 'erp_confirmed_at'));
        self::assertSame(['2024-10-12 09:00:00', null, null], array_column($orders, 'dispatched_at'));
        self::assertStringContainsString('2 of them were sent to abas by the old shop: ERP state "confirmed", never sent again', $this->printed());
    }

    /**
     * The old shop's base_price_discount includes VAT for companies that pay VAT; the
     * order's discount is net, the sum of its lines' (original - net unit price) x qty.
     */
    public function testTheOrderDiscountIsTheNetSumOfItsLines(): void
    {
        $line = static fn (int $id, int $product, ?string $original = null, string $unit = '10.0000', string $qty = '1.0000'): array => [
            'id' => $id, 'order_id' => 234, 'product_id' => $product, 'qty' => $qty,
            'base_price_item_without_tax' => $unit, 'original_base_price_item_without_tax' => $original,
            'base_price_without_tax' => null, 'base_price_tax' => '0.0000',
        ];
        $this->givenLegacyShop([
            'FROM order_state_entity' => [['id' => 3, 'state_code' => 'delivered']],
            'SELECT * FROM order_entity' => [$this->legacyOrder(234, [
                'order_state_id' => 3, 'base_price_items_without_tax' => '60.0000', 'base_price_discount' => '12.0000',
            ])],
            'FROM order_item_entity' => [
                $line(1, 1, '30.0000', '25.0000', '2.0000'), // 2 x 5.00 off
                $line(2, 2),                                 // no original price: nothing off
                $line(3, 2, '10.3333', '10.0000', '3.0000'), // 3 x 0.3333 = 0.9999
                $line(4, 9, '100.0000', '50.0000'),          // a product the import does not keep
            ],
        ]);
        $this->step('buildLookupMaps', $this->legacy);
        $this->givenImported(['client' => [318319 => true], 'product' => [1 => true, 2 => true]], ['accountUserMap' => [318319 => 11810]]);

        $this->step('importOrders', $this->legacy, $this->target, 'unused');

        $order = $this->written('order')[234];
        self::assertSame(11.0, $order['total_discount'], 'net, not 12.00 with VAT');
        self::assertSame(71.0, $order['subtotal_before_discount']);
        self::assertSame(60.0, $order['total_amount'], 'the net items total is unchanged');
    }

    /** DHL sends the warehouse's postcode as the sender's; the old shop keeps it on the city. */
    public function testTheWarehouseGetsThePostcodeOfItsCity(): void
    {
        $this->givenLegacyShop([
            'warehouse_entity' => [['id' => 5029, 'name' => 'Starlinger', 'city_id' => 9667, 'address' => 'Sonnenuhrgasse 4']],
            'FROM city_entity' => [['id' => 9667, 'name' => 'WEISSENBACH', 'postal_code' => '2564', 'country_id' => 19]],
        ]);
        $this->step('buildLookupMaps', $this->legacy);

        $this->step('importWarehouses', $this->legacy, $this->target, 'unused');

        $warehouse = $this->written('warehouse')[5029];
        self::assertSame(['2564', 'WEISSENBACH', 19], [$warehouse['postal_code'], $warehouse['city'], $warehouse['country_id']]);
    }

    /**
     * No abas number: left empty, never invented, so the ERP handoff keeps refusing the
     * company. Neither an abas nor a VAT number: a record the old software made per login,
     * no customer, imported inactive.
     */
    public function testCompaniesWithoutAnAbasNumberKeepItEmptyAndThoseWithoutAVatNumberAreInactive(): void
    {
        $account = static fn (int $id, ?string $code, ?string $vat, string $name = 'Company', ?int $taxType = null): array => [
            'id' => $id, 'name' => $name, 'code' => $code, 'oib' => $vat, 'is_active' => 1, 'entity_state_id' => 1,
            'tax_type_id' => $taxType, 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $this->givenLegacyShop(['FROM account_entity' => [
            $account(1, 'K10001', 'ATU1'),
            $account(2, '', 'ES-B1', 'Company', 1),
            $account(3, null, null),
            $account(4, null, ' ', ' ', 5),
        ]]);
        $this->givenImported([], ['taxTypeMap' => [1 => 0.0, 5 => 20.0]]);

        $this->step('importClients', $this->legacy, $this->target, 'unused');

        $clients = $this->written('client');
        self::assertSame([1 => 'K10001', 2 => null, 3 => null, 4 => null], array_column($clients, 'code', 'id'));
        self::assertSame([1 => 1, 2 => 1, 3 => 0, 4 => 0], array_column($clients, 'is_active', 'id'), 'a VAT number alone keeps the company a customer');
        self::assertSame([null, null], [$clients[3]['vat_number'], $clients[4]['vat_number']]);
        self::assertSame('Unnamed company 4', $clients[4]['name'], 'the name may not be blank');
        self::assertSame([1 => 0, 2 => 1, 3 => 0, 4 => 0], array_column($clients, 'vat_exempt', 'id'), 'a tax type at 0 %: no VAT');
        self::assertStringContainsString('1 pay no VAT (tax type at 0 %): 2', $this->printed());
        self::assertStringContainsString('3 without an abas customer number', $this->printed());
        self::assertStringContainsString('2 of them have no VAT number either and are imported inactive (no customers): 3, 4', $this->printed());
    }

    /**
     * The old shop's copies of an order confirmation: CC = the company's live, active
     * contacts flagged for it; BCC = their live support persons, once each. Only the
     * counts are printed, never an address; a dry run counts as well.
     */
    #[DataProvider('dryRunOrNot')]
    public function testCompaniesGetTheOldShopsOrderConfirmationCopies(bool $dryRun): void
    {
        $account = static fn (int $id): array => [
            'id' => $id, 'name' => 'Company', 'code' => 'K' . $id, 'oib' => null, 'is_active' => 1, 'entity_state_id' => 1,
            'tax_type_id' => null, 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $this->givenLegacyShop([
            'FROM account_entity' => [$account(1), $account(2), $account(3)],
            'c.order_confirmation_cc = 1' => [
                ['account_id' => 1, 'email' => 'buyer@customer.test'],
                ['account_id' => 1, 'email' => ' Boss@Customer.test '],
                ['account_id' => 1, 'email' => 'boss@customer.test'],
                ['account_id' => 9, 'email' => 'gone@customer.test'],
            ],
            'c.support_person_id' => [
                ['account_id' => 1, 'email' => 'desk@supplier.test'],
                ['account_id' => 1, 'email' => 'desk@supplier.test'],
                ['account_id' => 2, 'email' => 'desk@supplier.test'],
            ],
        ]);
        $this->givenImported([], ['taxTypeMap' => [], 'dryRun' => $dryRun]);

        $this->step('importClients', $this->legacy, $this->target, 'unused');

        if ($dryRun) {
            self::assertSame([], $this->written('client'), 'a dry run writes nothing');
        } else {
            $clients = $this->written('client');
            self::assertSame(
                [1 => ['buyer@customer.test', 'Boss@Customer.test'], 2 => [], 3 => []],
                array_map(static fn (array $c): array => json_decode($c['order_confirmation_cc'], true), $clients),
                'trimmed, each address once, the company that is not imported left out'
            );
            self::assertSame(
                [1 => ['desk@supplier.test'], 2 => ['desk@supplier.test'], 3 => []],
                array_map(static fn (array $c): array => json_decode($c['order_confirmation_bcc'], true), $clients)
            );
        }
        self::assertStringContainsString('Order confirmation CC: 1 companies, 2 addresses', $this->printed());
        self::assertStringContainsString('Order confirmation BCC: 2 companies, 2 addresses', $this->printed());
        self::assertStringNotContainsString('@', $this->printed(), 'no address is printed');

        $queries = [];
        $this->step('legacyOrderConfirmationCopies', $this->recordingLegacy($queries));
        self::assertStringContainsString('c.entity_state_id = 1 AND c.is_active = 1', $queries[0], 'CC: live, active contacts');
        self::assertStringContainsString('c.entity_state_id = 1 AND e.entity_state_id = 1', $queries[1], 'BCC: live contacts, live employees');
    }

    /** @return iterable<string, array{bool}> */
    public static function dryRunOrNot(): iterable
    {
        yield 'import' => [false];
        yield 'dry run' => [true];
    }

    /** A legacy connection that records its queries and returns no rows. */
    private function recordingLegacy(array &$queries): Connection
    {
        $legacy = $this->createMock(Connection::class);
        $legacy->method('fetchAllAssociative')->willReturnCallback(static function (string $sql) use (&$queries): array {
            $queries[] = $sql;

            return [];
        });

        return $legacy;
    }

    /**
     * A login's company is the account of its live contact (contact_entity.core_user_id),
     * as in the old shop; without one it has no company and cannot log in. Only old
     * admins of the admin domains stay admins. A login's contact is never a second user,
     * and a contact with the e-mail of another user is skipped.
     */
    public function testLoginsBelongToTheCompanyOfTheirOwnLiveContact(): void
    {
        $login = static fn (int $id, string $email, string $roles = 'a:0:{}'): array => [
            'id' => $id, 'email' => $email, 'username' => $email, 'roles' => $roles, 'enabled' => 1, 'entity_state_id' => 1,
            'password' => 'legacy-hash', 'first_name' => 'First', 'last_name' => 'Last', 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $contact = static fn (int $id, int $account, ?int $login, string $email, int $state = 1, ?string $phone = null): array => [
            'id' => $id, 'account_id' => $account, 'core_user_id' => $login, 'email' => $email, 'entity_state_id' => $state, 'is_active' => 1,
            'phone' => $phone, 'first_name' => 'First', 'last_name' => 'Last', 'created' => '2024-01-01 00:00:00', 'modified' => '2024-01-01 00:00:00',
        ];
        $superAdmin = 'a:1:{i:0;s:16:"ROLE_SUPER_ADMIN";}';
        $this->givenLegacyShop([
            'FROM contact_entity' => [
                $contact(10, 100, 1, 'staff@starlinger.com', 2),
                $contact(11, 200, 1, 'staff@starlinger.com', 1, '+43 7672 12345-67'),
                $contact(12, 100, 2, 'helper@example.test'),
                $contact(13, 100, 3, 'dev@grafit.net', 2, '01 234'),
                $contact(14, 100, 4, 'buyer@customer.test', 1, ' '),
                $contact(15, 100, 5, 'gone@customer.test', 2),
                $contact(16, 200, null, 'gone@customer.test'),
                $contact(17, 300, 6, 'moved@customer.test'),
                $contact(18, 100, 8, 'other-address@grafit.net'),
                $contact(19, 200, null, 'colleague@customer.test', 1, '0664 1'),
                $contact(20, 300, null, 'old@customer.test'),
                $contact(21, 100, 99, 'former@customer.test'),
            ],
            'FROM user_entity' => [
                $login(1, 'staff@starlinger.com', $superAdmin),
                $login(2, 'helper@example.test', $superAdmin),
                $login(3, 'dev@grafit.net', $superAdmin),
                $login(4, 'buyer@customer.test'),
                $login(5, 'gone@customer.test'),
                $login(6, 'moved@customer.test'),
                $login(7, 'nobody@customer.test'),
                $login(8, 'dev2@grafit.net', $superAdmin),
            ],
            'FROM user_role_entity' => [
                ['core_user_id' => 1, 'role_code' => 'ROLE_COMMERCE_ADMIN'],
                ['core_user_id' => 2, 'role_code' => 'ROLE_COMMERCE_ADMIN'],
                ['core_user_id' => 4, 'role_code' => 'ROLE_CUSTOMER'],
            ],
        ]);
        $this->givenImported(['client' => [100 => true, 200 => true]], ['adminDomains' => ['starlinger.com', 'grafit.net']]);

        $this->step('importUsers', $this->legacy, $this->target, 'unused');

        $users = $this->written('user');
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], array_keys($users), 'contact 19 and 21 (whose login is not imported) become users 9 and 10');
        self::assertSame(
            [1 => 200, 2 => 100, 3 => null, 4 => 100, 5 => null, 6 => null, 7 => null, 8 => 100, 9 => 200, 10 => 100],
            array_column($users, 'client_id', 'id')
        );
        self::assertSame(
            [1 => 1, 2 => 0, 3 => 1, 4 => 1, 5 => 0, 6 => 0, 7 => 0, 8 => 1, 9 => 1, 10 => 1],
            array_column($users, 'is_active', 'id'),
            'no live contact: no login, unless an admin; an admin of another domain: no login'
        );
        self::assertSame(['ROLE_ADMIN', 'ROLE_CLIENT_ADMIN'], json_decode($users[1]['roles'], true));
        self::assertSame(['ROLE_CLIENT'], json_decode($users[2]['roles'], true), 'no admin role of any kind');
        self::assertSame(['ROLE_ADMIN'], json_decode($users[3]['roles'], true));
        self::assertSame(['ROLE_CLIENT'], json_decode($users[4]['roles'], true));
        self::assertSame(
            [1 => '+43 7672 12345-67', 3 => null, 4 => null, 9 => '0664 1'],
            array_intersect_key(array_column($users, 'phone_number', 'id'), [1 => 0, 3 => 0, 4 => 0, 9 => 0]),
            'the phone of its live contact'
        );
        $contactUsers = $this->property('contactUserMap');
        ksort($contactUsers);
        self::assertSame(
            [10 => 1, 11 => 1, 12 => 2, 13 => 3, 14 => 4, 15 => 5, 17 => 6, 18 => 8, 19 => 9, 21 => 10],
            $contactUsers,
            'every contact of a login (an order names its contact) and every contact made a user'
        );
        self::assertSame([200 => 1, 100 => 2], $this->property('accountUserMap'), 'the first user of each company');
        self::assertStringContainsString('Admin rights (domains starlinger.com, grafit.net): 3 old admin logins keep them, 1 lose them and are imported inactive: 2', $this->printed());
        self::assertSame('starlinger.com,grafit.net', $this->command->getDefinition()->getOption('admin-domains')->getDefault());
        self::assertStringContainsString('4 logins have no live contact in a live company: no company, inactive unless admin: 3, 5, 6, 7', $this->printed());
        self::assertStringContainsString('Skipped 1 contacts whose e-mail another user already has: 16', $this->printed());
    }

    /**
     * The order's own contact placed it (its login, or the user made from it), not the
     * company's first user; a contact that became no user falls back to that, counted.
     */
    public function testAnOrderIsPlacedByItsOwnContact(): void
    {
        $this->givenLegacyShop([
            'FROM order_state_entity' => [['id' => 3, 'state_code' => 'delivered']],
            'SELECT * FROM order_entity' => [
                $this->legacyOrder(234, ['order_state_id' => 3, 'contact_id' => 147099]),
                $this->legacyOrder(265, ['order_state_id' => 3, 'contact_id' => 147137, 'account_id' => 318333]),
                $this->legacyOrder(270, ['order_state_id' => 3, 'contact_id' => 147146]),
            ],
        ]);
        $this->step('buildLookupMaps', $this->legacy);
        $this->givenImported(['client' => [318319 => true, 318333 => true]], [
            'contactUserMap' => [147099 => 11810, 147137 => 11837],
            'accountUserMap' => [318319 => 11798, 318333 => 11836],
        ]);

        $this->step('importOrders', $this->legacy, $this->target, 'unused');

        self::assertSame([234 => 11810, 265 => 11837, 270 => 11798], array_column($this->written('order'), 'user_id', 'id'));
        self::assertStringContainsString("1 orders whose contact is no imported user, placed by their company's first user instead: 270", $this->printed());
    }

    /**
     * The old shop's pictures, by product id, stored like an admin upload in the old
     * order; the selected one (else the first) is the featured image. The pictures a
     * product had are removed first, rows and files, so a re-run doubles nothing.
     */
    public function testProductPicturesComeFromTheOldShopAndReplaceTheEarlierOnes(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $old = $this->mediaRoot() . '/old/Products';
        (new Filesystem())->dumpFile($old . '/112357/azre-01002_2.png', $png);
        (new Filesystem())->dumpFile($old . '/112357/azre-01002_1.png', $png);
        (new Filesystem())->dumpFile($old . '/112636/azzk-00476.png', $png);
        (new Filesystem())->dumpFile($old . '/112370/azzk-00476.png', $png);
        (new Filesystem())->dumpFile($this->mediaRoot() . '/uploads/products/earlier-run.png', $png);
        (new Filesystem())->dumpFile($this->mediaRoot() . '/uploads/products/shared.png', $png);
        $picture = static fn (int $id, int $product, string $file, ?int $selected = null): array => ['id' => $id, 'product_id' => $product, 'file' => $product . '/' . $file, 'selected' => $selected];
        $this->givenLegacyShop(['FROM product_images_entity' => [
            $picture(1, 112357, 'azre-01002_2.png'),   // no ord: first, as MySQL sorts NULL
            $picture(2, 112357, 'azre-01002_1.png'),
            $picture(3, 112357, 'gone.png'),
            $picture(4, 112370, 'azzk-00476.png'),     // the deleted product with the same part number
            $picture(5, 112636, 'old.png'),
            $picture(6, 112636, 'azzk-00476.png', 1),
        ]]);
        $this->target->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'file_path' => '/uploads/products/earlier-run.png'],
            ['id' => 8, 'file_path' => '/uploads/products/shared.png'],
        ]);
        $this->target->method('fetchFirstColumn')->willReturn(['/uploads/products/shared.png']);
        $this->target->method('lastInsertId')->willReturnCallback(fn (): int => 100 + count($this->written['media_item']));
        $this->givenImported(['product' => [112357 => true, 112636 => true]], ['imagesDir' => $old]);

        $this->step('importProductImages', $this->legacy, $this->target, 'unused');

        $media = $this->written['media_item'];
        self::assertSame([112357, 112357, 112636], array_column($media, 'product_id'), 'by product id: not the deleted product with the same part number');
        self::assertMatchesRegularExpression('#^/uploads/products/azre-01002-2-[0-9a-f]{32}\.png$#', $media[0]['file_path']);
        self::assertFileExists($this->mediaRoot() . '/uploads' . substr($media[2]['file_path'], strlen('/uploads')));
        self::assertSame(
            [[['featured_image_id' => 101], ['id' => 112357]], [['featured_image_id' => 103], ['id' => 112636]]],
            $this->written['update product'],
            'the first picture, or the selected one'
        );
        self::assertContains(['DELETE FROM media_item WHERE product_id IS NOT NULL', []], $this->written['statements']);
        self::assertFileDoesNotExist($this->mediaRoot() . '/uploads/products/earlier-run.png', 'no orphan file from an earlier run');
        self::assertFileExists($this->mediaRoot() . '/uploads/products/shared.png', 'another media row still uses it');
        self::assertFileExists($old . '/112357/azre-01002_1.png', 'the old shop keeps its files');
        self::assertStringContainsString('2 picture file(s) not found', $this->printed());
        self::assertStringContainsString('2 earlier product pictures removed; 3 pictures imported for 2 products (2 main pictures), 2 files missing, 0 refused', $this->printed());
    }

    public function testWithoutAnImagesDirectoryTheProductPicturesAreLeftAlone(): void
    {
        $this->legacy->expects(self::never())->method('fetchAllAssociative');
        $this->target->expects(self::never())->method('executeStatement');

        $this->step('importProductImages', $this->legacy, $this->target, 'unused');

        self::assertStringContainsString('Skipped: pass --images-dir=<old shop>/web/Documents/Products to import them', $this->printed());
    }

    /** A temporary directory for files the import reads and writes. */
    private function mediaRoot(): string
    {
        return $this->mediaRoot ??= sys_get_temp_dir() . '/import-production-test-' . bin2hex(random_bytes(4));
    }

    /**
     * An order_entity row as the old shop stores it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function legacyOrder(int $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'entity_state_id' => 1, 'increment_id' => (string) (4000000 + $id - 230), 'account_id' => 318319,
            'contact_id' => null, 'order_state_id' => 1, 'sent_to_erp' => 0, 'remote_code' => null, 'date_sent_to_erp' => null,
            'base_price_items_without_tax' => '50.0000', 'base_price_delivery_without_tax' => '0.0000', 'base_price_tax' => '10.0000',
            'base_price_discount' => '0.0000', 'currency_id' => null, 'created' => '2024-10-10 13:32:33', 'modified' => '2024-10-14 12:49:03',
        ];
    }

    /**
     * What earlier import steps left on the command.
     *
     * @param array<string, array<int, true>> $importedIds
     * @param array<string, mixed> $properties
     */
    private function givenImported(array $importedIds, array $properties = []): void
    {
        $this->step('isLive', []); // creates the command
        (new \ReflectionProperty($this->command, 'importedIds'))->setValue($this->command, $importedIds);
        foreach ($properties as $name => $value) {
            (new \ReflectionProperty($this->command, $name))->setValue($this->command, $value);
        }
    }

    /**
     * The legacy shop as SQL fragment => rows (fetchAllAssociative) and SQL fragment =>
     * column (fetchFirstColumn); the first fragment the query contains wins, others
     * return nothing. The target records inserts, updates and statements.
     *
     * @param array<string, list<array<string, mixed>>> $rows
     * @param array<string, list<mixed>> $columns
     */
    private function givenLegacyShop(array $rows, array $columns = []): void
    {
        $pick = static function (array $results, string $sql): array {
            foreach ($results as $fragment => $result) {
                if (str_contains($sql, $fragment)) {
                    return $result;
                }
            }

            return [];
        };
        $this->legacy->method('fetchAllAssociative')->willReturnCallback(static fn (string $sql): array => $pick($rows, $sql));
        $this->legacy->method('fetchFirstColumn')->willReturnCallback(static fn (string $sql): array => $pick($columns, $sql));
        $this->target->method('insert')->willReturnCallback(function (string $table, array $row): int {
            $this->written[trim($table, '`')][] = $row;

            return 1;
        });
        $this->target->method('update')->willReturnCallback(function (string $table, array $data, array $criteria): int {
            $this->written['update ' . trim($table, '`')][] = [$data, $criteria];

            return 1;
        });
        $this->target->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            $this->written['statements'][] = [$sql, $params];

            return 0;
        });
    }

    /** Runs one private step of the import on the command under test. */
    private function step(string $method, mixed ...$arguments): mixed
    {
        if (!isset($this->command)) {
            $this->command = $this->command('dev');
            $this->buffer = new BufferedOutput();
            (new \ReflectionProperty($this->command, 'io'))->setValue($this->command, new SymfonyStyle(new ArrayInput([]), $this->buffer));
        }

        return (new \ReflectionMethod($this->command, $method))->invoke($this->command, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->command, $name))->getValue($this->command);
    }

    /** What the steps printed so far, on single spaces. */
    private function printed(): string
    {
        $this->printedSoFar .= $this->buffer->fetch();

        return (string) preg_replace('/\s+/', ' ', $this->printedSoFar);
    }

    /**
     * Rows written to a table, keyed by id.
     *
     * @return array<int, array<string, mixed>>
     */
    private function written(string $table): array
    {
        return array_column($this->written[$table] ?? [], null, 'id');
    }

    /** The console wraps long messages; compare on single spaces. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function tester(string $environment): CommandTester
    {
        return new CommandTester($this->command($environment));
    }

    private function command(string $environment): ImportProductionDataCommand
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->target);

        return new ImportProductionDataCommand(
            $this->legacy,
            $entityManager,
            $this->createMock(UserPasswordHasherInterface::class),
            new OrderNumberSequence($this->createMock(Connection::class)),
            $environment,
            $this->createMock(OrderDocumentStorage::class),
            new OpenPayments(),
            new MediaUploader(new AsciiSlugger(), $this->mediaRoot() . '/uploads', $this->mediaRoot() . '/storage'),
        );
    }
}
