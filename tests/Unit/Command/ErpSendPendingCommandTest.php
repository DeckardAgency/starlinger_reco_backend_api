<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ErpSendPendingCommand;
use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Service\Erp\ErpOrderSender;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The catch-up run must tell cron when orders still did not go out. Repository and
 * sender are mocks: this never runs the command against a database or the middleware.
 */
final class ErpSendPendingCommandTest extends TestCase
{
    public function testAllOrdersSentIsSuccess(): void
    {
        $tester = $this->tester([ErpOrderSender::RESULT_SENT, ErpOrderSender::RESULT_LOGGED]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testAFailedOrInvalidOrderMakesTheRunFail(): void
    {
        foreach ([ErpOrderSender::RESULT_FAILED, ErpOrderSender::RESULT_INVALID] as $bad) {
            $tester = $this->tester([ErpOrderSender::RESULT_SENT, $bad]);

            self::assertSame(Command::FAILURE, $tester->execute([]), $bad);
            self::assertStringContainsString('1 of 2 orders could not be sent', $tester->getDisplay(), $bad);
        }
    }

    public function testADryRunSendsNothingAndSucceeds(): void
    {
        $sender = $this->sender();
        $sender->expects(self::never())->method('send');

        self::assertSame(Command::SUCCESS, (new CommandTester(new ErpSendPendingCommand($this->repository(2), $sender)))->execute(['--dry-run' => true]));
    }

    /** @param list<string> $results */
    private function tester(array $results): CommandTester
    {
        $sender = $this->sender();
        $sender->method('send')->willReturnOnConsecutiveCalls(...$results);

        return new CommandTester(new ErpSendPendingCommand($this->repository(count($results)), $sender));
    }

    private function sender(): ErpOrderSender&\PHPUnit\Framework\MockObject\MockObject
    {
        $sender = $this->createMock(ErpOrderSender::class);
        $sender->method('getMode')->willReturn(ErpOrderSender::MODE_ON);
        $sender->method('isEnabled')->willReturn(true);

        return $sender;
    }

    private function repository(int $orders): OrderRepository
    {
        $list = [];
        for ($i = 1; $i <= $orders; ++$i) {
            $list[] = (new Order())->setId($i)->setOrderNumber(sprintf('%08d', $i));
        }
        $repository = $this->createStub(OrderRepository::class);
        $repository->method('findWaitingForErp')->willReturn($list);

        return $repository;
    }
}
