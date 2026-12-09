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
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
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
        );
    }
}
