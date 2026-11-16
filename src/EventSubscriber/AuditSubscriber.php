<?php

namespace App\EventSubscriber;

use App\Service\AuditLogger;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenNotFoundEvent;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Audit events that are easiest to observe from the outside of the code that causes
 * them: data exports (by route) and failed token refreshes (gesdinet events).
 */
final class AuditSubscriber implements EventSubscriberInterface
{
    /** Route name => what is exported. */
    private const EXPORT_ROUTES = [
        'users_export_excel' => 'users_excel',
        'clients_export_excel' => 'clients_excel',
        'orders_export_excel' => 'orders_excel',
        '_api_/orders/export/excel_get_collection' => 'orders_excel',
        'api_products_export_excel' => 'products_excel',
        'export_excel' => 'products_excel',
        'order_export_pdf' => 'order_pdf',
    ];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
            'gesdinet.refresh_token_failure' => 'onRefreshFailure',
            'gesdinet.refresh_token_not_found' => 'onRefreshTokenNotFound',
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $export = self::EXPORT_ROUTES[(string) $request->attributes->get('_route')] ?? null;
        if ($export === null || !$event->getResponse()->isSuccessful()) {
            return;
        }

        $context = ['export' => $export, 'path' => $request->getPathInfo()];
        if ($export === 'order_pdf') {
            $context['order_id'] = (int) $request->attributes->get('id');
        }

        $this->audit->log('data.export', $context);
    }

    public function onRefreshFailure(RefreshAuthenticationFailureEvent $event): void
    {
        // Only the exception TYPE: gesdinet's messages can embed the refresh token.
        $this->audit->log('token.refresh.failure', [
            'reason' => (new \ReflectionClass($event->getException()))->getShortName(),
        ], null, null, LogLevel::WARNING);
    }

    public function onRefreshTokenNotFound(RefreshTokenNotFoundEvent $event): void
    {
        $this->audit->log('token.refresh.failure', ['reason' => 'MissingToken'], null, null, LogLevel::WARNING);
    }
}
