<?php

namespace App\EventSubscriber;

use App\Service\AuditLogger;
use Psr\Log\LogLevel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Puts refused requests into the audit log (actor and address come from AuditLogger):
 *  - access.denied (warning) for every 403: operation security, voters, processors,
 *    and the CSRF check, which runs before the firewall (actor "anonymous");
 *  - access.not_found (info) for a logged-in caller's 404 under /api: the company
 *    checks answer another company's records with 404 on purpose, so walking through
 *    foreign ids shows up here, with the account that did it.
 * Before, none of these left a record with identity and address.
 */
final class RefusedRequestAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Security $security,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Above the security exception listener (1), which turns access denials into responses.
        return [KernelEvents::EXCEPTION => ['onKernelException', 10]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $error = $event->getThrowable();
        $status = match (true) {
            $error instanceof AccessDeniedException => 403,
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            default => null,
        };

        $request = $event->getRequest();
        $context = [
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'route' => $request->attributes->get('_route'),
            'status' => $status,
        ];

        if ($status === 403) {
            $this->audit->log('access.denied', $context + ['reason' => mb_substr($error->getMessage(), 0, 200)], null, null, LogLevel::WARNING);

            return;
        }

        if ($status === 404 && $this->security->getUser() !== null && str_starts_with(rawurldecode($request->getPathInfo()), '/api/')) {
            $this->audit->log('access.not_found', $context);
        }
    }
}
