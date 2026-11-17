<?php

namespace App\Service\Carrier;

use App\Enum\TrackingStatus;
use App\Service\Carrier\Dto\TrackingEventDto;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client for DHL's public Track and Trace API.
 *
 * Docs: https://developer.dhl.com/api-reference/shipment-tracking
 * Endpoint: GET {baseUrl}/track/shipments?trackingNumber=XYZ
 * Auth: header DHL-API-Key
 */
class DhlClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $apiKey,
        private readonly string $baseUrl,
    ) {
    }

    /**
     * Fetch tracking events from DHL for a tracking number. A carrier failure is
     * logged and reads as "no events", so a batch refresh carries on.
     *
     * @return TrackingEventDto[] events ordered chronologically (oldest first)
     */
    public function fetchTrackingEvents(string $trackingNumber): array
    {
        try {
            return $this->fetchTrackingEventsOrFail($trackingNumber);
        } catch (CarrierException $e) {
            $this->logger->error('DHL tracking request failed', [
                'tracking_number' => $trackingNumber,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return TrackingEventDto[] events ordered chronologically (oldest first)
     *
     * @throws CarrierException when DHL cannot be reached or does not answer with JSON
     */
    public function fetchTrackingEventsOrFail(string $trackingNumber): array
    {
        if (empty($this->apiKey)) {
            $this->logger->warning('DHL API key is not configured; skipping tracking refresh.');
            return [];
        }

        try {
            $response = $this->httpClient->request('GET', rtrim($this->baseUrl, '/') . '/track/shipments', [
                'query' => ['trackingNumber' => $trackingNumber],
                'headers' => [
                    'DHL-API-Key' => $this->apiKey,
                    'Accept' => 'application/json',
                ],
                // timeout = idle timeout between chunks; max_duration caps the total
                // wall time so a hung DHL endpoint can't tie up a PHP-FPM worker
                // (this call runs synchronously on the manual-refresh endpoint).
                'timeout' => 8,
                'max_duration' => 12,
            ]);

            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            // Transport errors, timeouts and bodies that are not JSON (a proxy error page).
            throw new CarrierException($e->getMessage(), 0, $e);
        }

        $shipment = $data['shipments'][0] ?? null;
        if (!is_array($shipment)) {
            return [];
        }

        $events = [];
        foreach ((array) ($shipment['events'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $statusCode = $raw['statusCode'] ?? $raw['status'] ?? '';
            try {
                $occurredAt = !empty($raw['timestamp'])
                    ? new \DateTimeImmutable((string) $raw['timestamp'])
                    : new \DateTimeImmutable();
            } catch (\Exception $e) {
                // One unreadable event must not cost the readable ones.
                $this->logger->warning('DHL tracking event with an unreadable timestamp skipped', [
                    'tracking_number' => $trackingNumber,
                    'timestamp' => $raw['timestamp'],
                ]);
                continue;
            }

            $events[] = new TrackingEventDto(
                status: TrackingStatus::fromDhlStatus(is_string($statusCode) ? $statusCode : ''),
                occurredAt: $occurredAt,
                description: self::text($raw['description'] ?? $raw['status'] ?? null),
                location: self::text($raw['location']['address']['addressLocality'] ?? null),
            );
        }

        // DHL returns newest-first; reverse so callers persist chronologically
        return array_reverse($events);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
