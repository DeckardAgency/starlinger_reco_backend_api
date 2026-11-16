<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scheduler;

use App\Message\CleanupSecurityTokensMessage;
use App\Message\RefreshPendingTrackingMessage;
use App\Scheduler\TrackingScheduleProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

final class TrackingScheduleProviderTest extends TestCase
{
    /** @return iterable<string, array{?string, int}> */
    public static function intervals(): iterable
    {
        yield 'configured interval' => ['30 minutes', 1800];
        yield 'another configured interval' => ['6 hours', 21600];
        yield 'unset falls back to two hours' => [null, 7200];
        yield 'empty falls back to two hours' => ['', 7200];
    }

    #[DataProvider('intervals')]
    public function testTrackingRefreshInterval(?string $interval, int $expectedSeconds): void
    {
        $messages = $this->messagesByClass(new TrackingScheduleProvider(new ArrayAdapter(), $interval));

        self::assertSame($expectedSeconds, $this->secondsBetweenRuns($messages[RefreshPendingTrackingMessage::class]));
    }

    public function testScheduleHoldsTheTrackingRefreshAndTheDailyTokenCleanup(): void
    {
        $messages = $this->messagesByClass(new TrackingScheduleProvider(new ArrayAdapter(), '2 hours'));

        self::assertSame(
            [RefreshPendingTrackingMessage::class, CleanupSecurityTokensMessage::class],
            array_keys($messages)
        );
        self::assertSame(86400, $this->secondsBetweenRuns($messages[CleanupSecurityTokensMessage::class]));
    }

    public function testScheduleIsStatefulOnTheGivenCache(): void
    {
        $cache = new ArrayAdapter();

        self::assertSame($cache, (new TrackingScheduleProvider($cache, null))->getSchedule()->getState());
    }

    /** @return array<class-string, RecurringMessage> */
    private function messagesByClass(TrackingScheduleProvider $provider): array
    {
        $byClass = [];
        foreach ($provider->getSchedule()->getRecurringMessages() as $recurring) {
            $context = new MessageContext('tracking', $recurring->getId(), $recurring->getTrigger(), new \DateTimeImmutable());
            foreach ($recurring->getMessages($context) as $message) {
                $byClass[$message::class] = $recurring;
            }
        }

        return $byClass;
    }

    private function secondsBetweenRuns(RecurringMessage $recurring): int
    {
        $trigger = $recurring->getTrigger();
        self::assertInstanceOf(TriggerInterface::class, $trigger);
        $first = $trigger->getNextRunDate(new \DateTimeImmutable('2026-01-01 00:00:00'));
        self::assertNotNull($first);
        $second = $trigger->getNextRunDate($first);
        self::assertNotNull($second);

        return $second->getTimestamp() - $first->getTimestamp();
    }
}
