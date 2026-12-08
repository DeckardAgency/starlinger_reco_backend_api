<?php

namespace App\Controller;

use App\Repository\OrderRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Public health probe for uptime monitoring: is the database reachable, how many
 * messages (e-mails, notifications) ended up in the Messenger `failed` transport, and
 * how many placed orders need a person before they reach abas (`erpAttention`, see
 * ErpAttention; a failed send is not a failed message, so the queue count misses it),
 * and how long the oldest due message has waited for the worker
 * (`oldestWaitingMessageSeconds`; above MAX_WAITING_SECONDS the worker is not running).
 * `status` is "degraded" when any of these needs a person.
 *
 * 200 when the database answers, 503 otherwise. Deliberately no version, environment
 * or error details in the response.
 */
#[AsController]
class HealthController
{
    /** A due message waiting longer than this means the worker is not running. */
    public const MAX_WAITING_SECONDS = 300;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrderRepository $orders,
    ) {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $dbOk = false;
        $failedMessages = null;
        $erpAttention = null;
        $oldestWaiting = null;

        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
            $dbOk = true;
        } catch (\Throwable) {
            // reported as db: false below
        }

        if ($dbOk) {
            try {
                $failedMessages = (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM messenger_messages WHERE queue_name = :queue',
                    ['queue' => 'failed']
                );
            } catch (\Throwable) {
                // The transport table is created lazily; unknown is not unhealthy.
            }

            try {
                $erpAttention = $this->orders->countNeedingErpAttention();
            } catch (\Throwable) {
                // Unknown is reported as null, not as unhealthy.
            }

            // A stopped worker fails no message: they just wait. The oldest message that
            // is due (a delayed retry is not) and not yet handled shows it.
            try {
                $oldest = $this->connection->executeQuery(
                    "SELECT MIN(available_at) FROM messenger_messages
                     WHERE queue_name <> 'failed' AND delivered_at IS NULL AND available_at <= UTC_TIMESTAMP()"
                )->fetchOne();
                if (is_string($oldest) && $oldest !== '') {
                    $oldestWaiting = max(0, time() - (new \DateTimeImmutable($oldest, new \DateTimeZone('UTC')))->getTimestamp());
                }
            } catch (\Throwable) {
                // Unknown is reported as null, not as unhealthy.
            }
        }

        // Degraded: up, but something waits for a person (failed messages such as lost
        // mails, orders that did not reach abas). Monitoring should alert on it.
        $waitingTooLong = $oldestWaiting !== null && $oldestWaiting > self::MAX_WAITING_SECONDS;
        $status = !$dbOk ? 'error' : (($failedMessages > 0 || $erpAttention > 0 || $waitingTooLong) ? 'degraded' : 'ok');

        $response = new JsonResponse([
            'status' => $status,
            'db' => $dbOk,
            'failedMessages' => $failedMessages,
            'erpAttention' => $erpAttention,
            'oldestWaitingMessageSeconds' => $oldestWaiting,
        ], $dbOk ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
