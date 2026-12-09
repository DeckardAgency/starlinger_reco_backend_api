<?php

namespace App\Controller;

use App\Service\AuditLogger;
use App\Service\Erp\ErpCallbackHandler;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Callbacks from Starlinger's ERP middleware (paths fixed by the middleware and
 * the old webshop). They sit on their own firewall without a login
 * (security.yaml "erp_webhook"); every call must carry the shared
 * X-Webhook-Token of our middleware profile (ERP_WEBHOOK_TOKEN).
 *
 * Answers are JSON, HTTP 200 once a message is processed (accepted or
 * rejected), as the middleware expects. Use HTTPS directly: an HTTP redirect
 * would turn the POST into a GET.
 *
 * Every refused call is audited (webhook.rejected, with reason and address) and
 * every accepted one too (webhook.accepted); calls are limited per address
 * (rate limiter "webhook"). A token shorter than MIN_TOKEN_LENGTH, such as the
 * placeholder of .env.local.dist, counts as not configured.
 */
final class ErpWebhookController extends AbstractController
{
    public function __construct(
        private readonly ErpCallbackHandler $handler,
        private readonly string $webhookToken,
        private readonly RateLimiterFactoryInterface $webhookLimiter,
        private readonly AuditLogger $audit,
    ) {
    }

    public const MIN_TOKEN_LENGTH = 32;

    #[Route('/webhook/ping', name: 'erp_webhook_ping', methods: ['GET', 'POST'])]
    public function ping(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $this->handler->logPing($request->getContent());

        return new JsonResponse(['error' => false]);
    }

    #[Route('/webhook/cupo/shp0', name: 'erp_webhook_result', methods: ['POST'])]
    public function result(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        // ?abasError=true is only a hint from the middleware; the JSON "error" field decides.
        $body = $request->getContent();

        return $this->answer($this->handler->handleResult(self::decode($body), $body));
    }

    #[Route('/webhook/cupo/shp0/oc', name: 'erp_webhook_confirmation', methods: ['POST'])]
    public function confirmation(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $body = $request->getContent();

        return $this->answer($this->handler->handleConfirmation(self::decode($body), $body));
    }

    private function deny(Request $request): ?JsonResponse
    {
        if (!$this->webhookLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return $this->reject($request, 'rate_limited', new JsonResponse(['error' => true, 'status' => 'too many requests'], Response::HTTP_TOO_MANY_REQUESTS));
        }
        if (strlen(trim($this->webhookToken)) < self::MIN_TOKEN_LENGTH) {
            return $this->reject($request, 'not_configured', new JsonResponse(['error' => true, 'status' => 'not configured'], Response::HTTP_SERVICE_UNAVAILABLE));
        }
        $sent = (string) $request->headers->get('X-Webhook-Token', '');
        if (!hash_equals($this->webhookToken, $sent)) {
            return $this->reject($request, $sent === '' ? 'missing_token' : 'wrong_token', new JsonResponse(['error' => true, 'status' => 'unauthorized'], Response::HTTP_UNAUTHORIZED));
        }

        $this->audit->log('webhook.accepted', ['path' => $request->getPathInfo()]);

        return null;
    }

    private function reject(Request $request, string $reason, JsonResponse $answer): JsonResponse
    {
        $this->audit->log('webhook.rejected', ['path' => $request->getPathInfo(), 'reason' => $reason], null, null, LogLevel::WARNING);

        return $answer;
    }

    private function answer(string $outcome): JsonResponse
    {
        return match ($outcome) {
            ErpCallbackHandler::OUTCOME_RECEIVED => new JsonResponse(['error' => false, 'status' => 'received']),
            ErpCallbackHandler::OUTCOME_UNKNOWN_ORDER => new JsonResponse(['error' => true, 'status' => 'unknown order'], Response::HTTP_NOT_FOUND),
            ErpCallbackHandler::OUTCOME_DOCUMENT_UNAVAILABLE => new JsonResponse(['error' => true, 'status' => 'order confirmation could not be downloaded'], Response::HTTP_BAD_GATEWAY),
            ErpCallbackHandler::OUTCOME_WRONG_STATE => new JsonResponse(['error' => true, 'status' => 'order was not handed to abas'], Response::HTTP_CONFLICT),
            ErpCallbackHandler::OUTCOME_UNPROCESSABLE => new JsonResponse(['error' => true, 'status' => 'invalid field values'], Response::HTTP_UNPROCESSABLE_ENTITY),
            default => new JsonResponse(['error' => true, 'status' => 'invalid message'], Response::HTTP_BAD_REQUEST),
        };
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $body): ?array
    {
        $data = json_decode($body, true);

        return is_array($data) ? $data : null;
    }
}
