<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Order;
use App\Message\SendOrderToErpMessage;
use App\MessageHandler\SendOrderToErpMessageHandler;
use App\Repository\OrderRepository;
use App\Service\Erp\ErpAttentionNotifier;
use App\Service\Erp\ErpOrderSender;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * When the automatic handoff gives up, the order desk is told. The sender is a mock:
 * nothing here builds or sends a message to the middleware.
 */
final class SendOrderToErpMessageHandlerTest extends TestCase
{
    private ErpOrderSender&MockObject $sender;
    private MessageBusInterface&MockObject $bus;
    private ErpAttentionNotifier&MockObject $attention;
    private Order $order;

    protected function setUp(): void
    {
        $this->sender = $this->createMock(ErpOrderSender::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->attention = $this->createMock(ErpAttentionNotifier::class);
        $this->order = (new Order())->setId(7)->setOrderNumber('00000007');
    }

    public function testAFailedAttemptWithRetriesLeftIsRetriedQuietly(): void
    {
        $this->order->setErpAttempts(1);
        $this->sender->method('send')->willReturn(ErpOrderSender::RESULT_FAILED);
        $this->bus->expects(self::once())->method('dispatch')->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));
        $this->attention->expects(self::never())->method('notify');

        $this->handle();
    }

    public function testTheLastFailedAttemptIsReported(): void
    {
        $this->order->setErpAttempts(count(SendOrderToErpMessageHandler::RETRY_DELAYS_MINUTES) + 1);
        $this->sender->method('send')->willReturn(ErpOrderSender::RESULT_FAILED);
        $this->bus->expects(self::never())->method('dispatch');
        $this->attention->expects(self::once())->method('notify')->with($this->order, ErpAttentionNotifier::REASON_ATTEMPTS_USED_UP);

        $this->handle();
    }

    public function testAnOrderThatCannotBeTurnedIntoAMessageIsReported(): void
    {
        $this->sender->method('send')->willReturn(ErpOrderSender::RESULT_INVALID);
        $this->bus->expects(self::never())->method('dispatch');
        $this->attention->expects(self::once())->method('notify')->with($this->order, ErpAttentionNotifier::REASON_INVALID);

        $this->handle();
    }

    public function testSentLoggedOrSkippedOrdersAreNotReported(): void
    {
        $this->sender->method('send')->willReturnOnConsecutiveCalls(
            ErpOrderSender::RESULT_SENT,
            ErpOrderSender::RESULT_LOGGED,
            ErpOrderSender::RESULT_SKIPPED,
            ErpOrderSender::RESULT_OFF,
        );
        $this->bus->expects(self::never())->method('dispatch');
        $this->attention->expects(self::never())->method('notify');

        for ($i = 0; $i < 4; ++$i) {
            $this->handle();
        }
    }

    private function handle(): void
    {
        $repository = $this->createStub(OrderRepository::class);
        $repository->method('find')->willReturn($this->order);

        (new SendOrderToErpMessageHandler($repository, $this->sender, $this->bus, $this->attention))(new SendOrderToErpMessage(7));
    }
}
