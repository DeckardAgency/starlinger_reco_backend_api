<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Public health probe for uptime monitoring: is the database reachable, and how many
 * messages (e-mails, notifications) ended up in the Messenger `failed` transport.
 *
 * 200 when the database answers, 503 otherwise. Deliberately no version, environment
 * or error details in the response.
 */
#[AsController]
class HealthController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $dbOk = false;
        $failedMessages = null;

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
        }

        $response = new JsonResponse([
            'status' => $dbOk ? 'ok' : 'error',
            'db' => $dbOk,
            'failedMessages' => $failedMessages,
        ], $dbOk ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
