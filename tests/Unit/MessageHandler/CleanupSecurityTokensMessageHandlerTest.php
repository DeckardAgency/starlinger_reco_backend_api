<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\CleanupSecurityTokensMessage;
use App\MessageHandler\CleanupSecurityTokensMessageHandler;
use App\Service\SecurityTokenCleaner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CleanupSecurityTokensMessageHandlerTest extends TestCase
{
    public function testItRunsTheCleanupOnceWithTheDefaultRetentionAndLogsTheCounts(): void
    {
        $stats = ['resetTokensExpired' => 2, 'resetTokensDeleted' => 0, 'invitationsExpired' => 1, 'invitationsDeleted' => 0, 'refreshTokensDeleted' => 5];

        $cleaner = $this->createMock(SecurityTokenCleaner::class);
        $cleaner->expects(self::once())->method('cleanup')->with()->willReturn($stats);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Scheduled security token cleanup completed', $stats);

        (new CleanupSecurityTokensMessageHandler($cleaner, $logger))(new CleanupSecurityTokensMessage());
    }

    public function testAFailingCleanupIsNotSwallowed(): void
    {
        $cleaner = $this->createStub(SecurityTokenCleaner::class);
        $cleaner->method('cleanup')->willThrowException(new \RuntimeException('database is gone'));

        $this->expectException(\RuntimeException::class);

        (new CleanupSecurityTokensMessageHandler($cleaner, $this->createStub(LoggerInterface::class)))(new CleanupSecurityTokensMessage());
    }
}
