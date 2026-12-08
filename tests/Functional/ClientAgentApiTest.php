<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\User;

/**
 * The client-agent flow end to end on its own fixtures (it used to need the demo data
 * of app:create-agent-fixtures and was skipped without it): an agent company manages
 * company A; its agent lists A and orders on A's behalf, never for company B; a
 * customer's own delegation fields are stripped.
 */
final class ClientAgentApiTest extends IsolationTestCase
{
    private Client $agentCompany;
    private User $agent;

    protected static function prefix(): string
    {
        return 'agent-api';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->agentCompany = $this->makeClient('G');
        $this->agentCompany->setIsClientAgent(true);
        $this->agentCompany->addManagedClient($this->clientA);
        $this->agent = $this->makeUser('agent', ['ROLE_USER_CLIENT_AGENT'], $this->agentCompany);
        $this->em->flush();
    }

    public function testAgentSeesManagedClients(): void
    {
        $response = $this->get('/api/v1/agent/managed-clients', $this->agent);

        self::assertSame(200, $response['status']);
        self::assertSame([$this->clientA->getId()], $this->ids($response));
    }

    public function testNonAgentIsForbiddenFromManagedClients(): void
    {
        self::assertSame(403, $this->get('/api/v1/agent/managed-clients', $this->userA)['status']);
    }

    public function testAgentCanOrderOnBehalfOfManagedClient(): void
    {
        $response = $this->request('POST', '/api/v1/orders', $this->agent, $this->orderPayload($this->clientA, $this->clientA));

        self::assertSame(201, $response['status'], json_encode($response['body']));
        self::assertSame($this->clientA->getId(), $response['body']['onBehalfOfClient']['id'] ?? null);
        self::assertSame($this->clientA->getId(), $response['body']['items'][0]['onBehalfOfClient']['id'] ?? null);
    }

    public function testAgentCannotOrderOnBehalfOfUnmanagedClient(): void
    {
        // Company B is not managed: its IRI does not resolve for the agent (like a missing id).
        $response = $this->request('POST', '/api/v1/orders', $this->agent, $this->orderPayload($this->clientB, null));

        self::assertSame(400, $response['status'], json_encode($response['body']));
        self::assertStringNotContainsString($this->clientB->getName(), $response['raw']);
    }

    public function testNonAgentDelegationIsStripped(): void
    {
        $response = $this->request('POST', '/api/v1/orders', $this->userA, $this->orderPayload($this->clientA, $this->clientA));

        // The line is accepted but the delegation is stripped server-side.
        self::assertSame(201, $response['status'], json_encode($response['body']));
        self::assertNull($response['body']['onBehalfOfClient'] ?? null);
        self::assertNull($response['body']['items'][0]['onBehalfOfClient'] ?? null);
    }

    /** @return array<string, mixed> */
    private function orderPayload(Client $itemClient, ?Client $orderClient): array
    {
        $payload = [
            'isDraft' => true,
            'items' => [[
                'product' => $this->iri('products', $this->product),
                'quantity' => 1,
                'onBehalfOfClient' => $this->iri('clients', $itemClient),
            ]],
        ];
        if ($orderClient !== null) {
            $payload['onBehalfOfClient'] = $this->iri('clients', $orderClient);
        }

        return $payload;
    }
}
