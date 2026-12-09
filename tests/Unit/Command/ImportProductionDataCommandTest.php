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
