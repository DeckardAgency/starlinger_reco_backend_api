<?php

namespace App\MessageHandler;

use App\Message\CleanupSecurityTokensMessage;
use App\Service\SecurityTokenCleaner;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class CleanupSecurityTokensMessageHandler
{
    public function __construct(
        private readonly SecurityTokenCleaner $cleaner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(CleanupSecurityTokensMessage $message): void
    {
        $this->logger->info('Scheduled security token cleanup completed', $this->cleaner->cleanup());
    }
}
