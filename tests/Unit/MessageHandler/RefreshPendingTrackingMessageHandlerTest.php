<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\RefreshPendingTrackingMessage;
use App\MessageHandler\RefreshPendingTrackingMessageHandler;
use App\Service\TrackingService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RefreshPendingTrackingMessageHandlerTest extends TestCase
{
    public function testItRefreshesAllPendingOrdersOnceAndLogsTheStatistics(): void
    {
        $stats = ['orders' => 4, 'events' => 7, 'errors' => 0];

        $tracking = $this->createMock(TrackingService::class);
        $tracking->expects(self::once())->method('refreshAllPending')->willReturn($stats);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Scheduled tracking refresh completed', $stats);

        (new RefreshPendingTrackingMessageHandler($tracking, $logger))(new RefreshPendingTrackingMessage());
    }
}
