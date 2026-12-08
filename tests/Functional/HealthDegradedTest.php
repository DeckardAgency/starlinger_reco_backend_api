<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Controller\HealthController;
use App\Repository\OrderRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;

/**
 * Degraded paths of the health probe, driven through a stubbed connection: the
 * real database cannot be taken down inside the test run.
 */
final class HealthDegradedTest extends TestCase
{
    public function testUnreachableDatabaseYields503WithoutDetails(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willThrowException(new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused at 10.0.0.5'));
        $connection->expects(self::never())->method('fetchOne');

        $response = (new HealthController($connection, $this->orders(3)))();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            ['status' => 'error', 'db' => false, 'failedMessages' => null, 'erpAttention' => null, 'oldestWaitingMessageSeconds' => null],
            json_decode((string) $response->getContent(), true)
        );
        self::assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        self::assertStringNotContainsString('10.0.0.5', (string) $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testMissingTransportTableIsUnknownNotUnhealthy(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($this->createStub(Result::class));
        $connection->method('fetchOne')->willThrowException(new \RuntimeException("Table 'messenger_messages' doesn't exist"));

        $response = (new HealthController($connection, $this->orders(0)))();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['status' => 'ok', 'db' => true, 'failedMessages' => null, 'erpAttention' => 0, 'oldestWaitingMessageSeconds' => null],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testFailedMessagesAreCountedOnTheFailedQueueOnly(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($this->createStub(Result::class));
        $connection->expects(self::once())->method('fetchOne')
            ->with(self::stringContains('messenger_messages'), ['queue' => 'failed'])
            ->willReturn('7');

        $response = (new HealthController($connection, $this->orders(3)))();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['status' => 'degraded', 'db' => true, 'failedMessages' => 7, 'erpAttention' => 3, 'oldestWaitingMessageSeconds' => null],
            json_decode((string) $response->getContent(), true)
        );
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testAnUnanswerableOrderCountIsUnknownNotUnhealthy(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($this->createStub(Result::class));
        $connection->method('fetchOne')->willReturn('0');
        $orders = $this->createStub(OrderRepository::class);
        $orders->method('countNeedingErpAttention')->willThrowException(new \RuntimeException('Unknown column'));

        $response = (new HealthController($connection, $orders))();

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(json_decode((string) $response->getContent(), true)['erpAttention']);
    }

    public function testOrdersWaitingForAbasAloneMakeTheServiceDegraded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($this->createStub(Result::class));
        $connection->method('fetchOne')->willReturn('0');

        $body = json_decode((string) (new HealthController($connection, $this->orders(2)))()->getContent(), true);

        self::assertSame('degraded', $body['status'], 'monitoring alerts when orders wait for a person');
    }

    public function testAMessageThatWaitsForTheWorkerTooLongMakesTheServiceDegraded(): void
    {
        $waiting = $this->createStub(Result::class);
        $waiting->method('fetchOne')->willReturn(gmdate('Y-m-d H:i:s', time() - 600));
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(
            fn (string $sql) => str_contains($sql, 'messenger_messages') ? $waiting : $this->createStub(Result::class)
        );
        $connection->method('fetchOne')->willReturn('0');

        $body = json_decode((string) (new HealthController($connection, $this->orders(0)))()->getContent(), true);

        self::assertSame('degraded', $body['status'], 'a stopped worker shows');
        self::assertGreaterThanOrEqual(600, $body['oldestWaitingMessageSeconds']);
    }

    private function orders(int $needingAttention): OrderRepository
    {
        $orders = $this->createStub(OrderRepository::class);
        $orders->method('countNeedingErpAttention')->willReturn($needingAttention);

        return $orders;
    }
}
