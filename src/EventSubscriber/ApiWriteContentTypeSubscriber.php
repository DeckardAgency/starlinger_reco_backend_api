<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Second line of CSRF defence behind CsrfOriginSubscriber. A cross-site form can only
 * send application/x-www-form-urlencoded, multipart/form-data or text/plain, and only
 * those go out without a CORS preflight. So under /api a POST, PUT or PATCH may carry
 * no content type (a call without a body), a JSON one, or multipart/form-data on the
 * three upload routes; anything else answers 415 before the firewall. The custom
 * controllers that decode JSON from any body (checkout, DHL booking, client price)
 * are covered by this as well as API Platform's own operations.
 */
final class ApiWriteContentTypeSubscriber implements EventSubscriberInterface
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH'];
    private const JSON_TYPES = ['application/json', 'application/ld+json', 'application/merge-patch+json'];
    private const UPLOAD_ROUTES = [
        '_api_/media_items{._format}_post',
        '_api_/support_tickets{._format}_post',
        'documentation_upload_media',
    ];

    public static function getSubscribedEvents(): array
    {
        // After the router (32), so the route is known; before the firewall (8).
        return [KernelEvents::REQUEST => ['onKernelRequest', 9]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()
            || !in_array($request->getMethod(), self::WRITE_METHODS, true)
            || !str_starts_with(rawurldecode($request->getPathInfo()), '/api/')) {
            return;
        }

        $header = trim((string) $request->headers->get('Content-Type', ''));
        if ($header === '') {
            return;
        }

        $type = strtolower(trim(explode(';', $header, 2)[0]));
        if (in_array($type, self::JSON_TYPES, true)) {
            return;
        }
        if ($type === 'multipart/form-data' && in_array($request->attributes->get('_route'), self::UPLOAD_ROUTES, true)) {
            return;
        }

        throw new UnsupportedMediaTypeHttpException(sprintf('The content type "%s" is not accepted here; send JSON.', $type));
    }
}
