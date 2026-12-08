<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ErpWebhookController;
use App\Service\AuditLogger;
use App\Service\Erp\ErpCallbackHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The webhook guard: a token too short to be real (the template placeholder) means
 * "not configured", and an address that keeps calling is throttled; both are audited.
 * The handler is a stub: nothing here processes a callback.
 */
final class ErpWebhookControllerTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $audited = [];

    public function testATokenShorterThan32CharactersCountsAsNotConfigured(): void
    {
        $answer = $this->controller('short-placeholder', 100)->ping($this->call('short-placeholder'));

        self::assertSame(503, $answer->getStatusCode());
        self::assertSame([['webhook.rejected', 'not_configured']], $this->reasons());
    }

    public function testAnAddressThatKeepsCallingIsThrottled(): void
    {
        $token = str_repeat('k', 40);
        $controller = $this->controller($token, 2);

        self::assertSame(200, $controller->ping($this->call($token))->getStatusCode());
        self::assertSame(200, $controller->ping($this->call($token))->getStatusCode());
        self::assertSame(429, $controller->ping($this->call($token))->getStatusCode());
        self::assertSame(['webhook.accepted', 'webhook.accepted', 'webhook.rejected'], array_column($this->audited, 0));
        self::assertSame('rate_limited', $this->audited[2][1]['reason']);
    }

    private function controller(string $token, int $limit): ErpWebhookController
    {
        $audit = $this->createStub(AuditLogger::class);
        $audit->method('log')->willReturnCallback(function (string $event, array $context = []): void {
            $this->audited[] = [$event, $context];
        });
        $limiter = new RateLimiterFactory(['id' => 'webhook', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 minute'], new InMemoryStorage());

        return new ErpWebhookController($this->createStub(ErpCallbackHandler::class), $token, $limiter, $audit);
    }

    private function call(string $token): Request
    {
        return Request::create('/webhook/ping', 'POST', [], [], [], ['HTTP_X_WEBHOOK_TOKEN' => $token, 'REMOTE_ADDR' => '203.0.113.9'], '{}');
    }

    /** @return list<array{string, string}> */
    private function reasons(): array
    {
        return array_map(static fn (array $a): array => [$a[0], (string) ($a[1]['reason'] ?? '')], $this->audited);
    }
}
