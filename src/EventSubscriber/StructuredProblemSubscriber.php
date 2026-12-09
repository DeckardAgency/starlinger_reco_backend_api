<?php

namespace App\EventSubscriber;

use App\Exception\StructuredProblemInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Renders a StructuredProblemInterface exception as an RFC 7807 problem document
 * with its extension members (e.g. the unavailable products of an order). API
 * Platform's error listener would keep only title and detail.
 *
 * Runs after Symfony has logged the exception (priority 0) and before API
 * Platform's error listener (-96). The members API Platform writes for every
 * error (`type`, `title`, `status`, `detail`, `description`) are kept, so callers
 * that only read `detail` see no difference.
 */
final class StructuredProblemSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', -64]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof StructuredProblemInterface) {
            return;
        }

        $status = $exception->getStatusCode();
        $event->setResponse(new JsonResponse(
            [
                'type' => '/errors/' . $status,
                'title' => 'An error occurred',
                'status' => $status,
                'detail' => $exception->getMessage(),
                'description' => $exception->getMessage(),
            ] + $exception->getProblemExtensions(),
            $status,
            ['Content-Type' => 'application/problem+json'] + $exception->getHeaders()
        ));
    }
}
