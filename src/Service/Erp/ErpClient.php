<?php

namespace App\Service\Erp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP access to Starlinger's ERP middleware (the "CUPO" queue in front of abas).
 *
 * - Orders: POST {base}/cupo/shp0 with the order JSON; the immediate answer
 *   {"error": false, "portalRefID": "..."} only means "queued", abas answers
 *   later through our /webhook/cupo/shp0 callback.
 * - Order confirmation PDF: GET {base}{ERP_CONFIRMATION_PATH}, by default
 *   /cupo/shp0/oc/{customerID}/{portalRefID} (the middleware's route
 *   GET /cupo/{system}/oc/:customerID/:portalRefID, given by Starlinger on
 *   27 Nov 2026). The old middleware had the same route under /query.
 */
class ErpClient
{
    public const ORDER_PATH = '/cupo/shp0';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        private readonly string $confirmationPathTemplate,
        private readonly float $timeout = 20.0,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->baseUrl) !== '';
    }

    public function orderUrl(): string
    {
        return rtrim($this->baseUrl, '/') . self::ORDER_PATH;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string, data: array<string, mixed>}
     * @throws ErpException when unreachable or the answer is not JSON
     */
    public function submitOrder(array $payload): array
    {
        $this->assertConfigured();

        try {
            $response = $this->httpClient->request('POST', $this->orderUrl(), [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'timeout' => $this->timeout,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface|\JsonException $e) {
            throw new ErpException('Middleware not reachable: ' . $e->getMessage(), null, null, $e);
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ErpException(sprintf('Middleware answered HTTP %d without JSON.', $status), $status, $body);
        }

        return ['status' => $status, 'body' => $body, 'data' => $data];
    }

    /**
     * @return string the PDF bytes
     * @throws ErpException when the document is not available (yet)
     */
    public function fetchOrderConfirmation(string $customerId, string $portalRefId): string
    {
        $this->assertConfigured();

        $path = strtr($this->confirmationPathTemplate, [
            '{customerID}' => rawurlencode($customerId),
            '{portalRefID}' => rawurlencode($portalRefId),
        ]);
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');

        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => $this->timeout]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new ErpException('Middleware not reachable: ' . $e->getMessage(), null, null, $e);
        }

        if ($status !== 200) {
            throw new ErpException(sprintf('Order confirmation not available (HTTP %d).', $status), $status, mb_substr($body, 0, 2000));
        }
        if (!str_starts_with($body, '%PDF')) {
            throw new ErpException('The middleware returned a document that is not a PDF.', $status, mb_substr($body, 0, 2000));
        }

        return $body;
    }

    private function assertConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new ErpException('ERP_MIDDLEWARE_URL is not set.');
        }
    }
}
