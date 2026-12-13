<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\User;

/**
 * A company's order confirmation copies (orderConfirmationCc / orderConfirmationBcc) are
 * other people's addresses: administrators read and write them; the company's own users,
 * its client admin and a client agent neither see them anywhere nor can change them.
 */
final class ClientOrderConfirmationCopiesApiTest extends IsolationTestCase
{
    private const FIELDS = ['orderConfirmationCc', 'orderConfirmationBcc'];

    private Client $agentCompany;
    private User $agent;

    protected static function prefix(): string
    {
        return 'occ-api';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA
            ->setOrderConfirmationCc(['cc-copy@example.test'])
            ->setOrderConfirmationBcc(['bcc-copy@example.test']);
        $this->agentCompany = $this->makeClient('G');
        $this->agentCompany->setIsClientAgent(true);
        $this->agentCompany->addManagedClient($this->clientA);
        $this->agent = $this->makeUser('agent', ['ROLE_USER_CLIENT_AGENT'], $this->agentCompany);
        $this->em->flush();
    }

    public function testAnAdministratorReadsThem(): void
    {
        $item = $this->get($this->iri('clients', $this->clientA), $this->admin);
        self::assertSame(200, $item['status']);
        self::assertSame(['cc-copy@example.test'], $item['body']['orderConfirmationCc']);
        self::assertSame(['bcc-copy@example.test'], $item['body']['orderConfirmationBcc']);

        $list = $this->get('/api/v1/clients?code=' . urlencode($this->clientA->getCode()), $this->admin);
        self::assertSame(200, $list['status']);
        self::assertSame(['cc-copy@example.test'], $list['body']['member'][0]['orderConfirmationCc'] ?? null);
    }

    public function testTheCompanysOwnUsersAndAnAgentDoNotSeeThem(): void
    {
        foreach (['customer' => $this->userA, 'client admin' => $this->adminA] as $who => $user) {
            foreach ([$this->iri('clients', $this->clientA), '/api/v1/clients', '/api/me'] as $url) {
                $response = $this->get($url, $user);
                self::assertSame(200, $response['status'], $who . ' ' . $url);
                $this->assertHidden($response['raw'], $who . ' ' . $url);
            }
        }

        $managed = $this->get('/api/v1/agent/managed-clients', $this->agent);
        self::assertSame(200, $managed['status']);
        self::assertSame([$this->clientA->getId()], $this->ids($managed));
        $this->assertHidden($managed['raw'], 'agent managed clients');
    }

    public function testOnlyAnAdministratorWritesThem(): void
    {
        $payload = ['orderConfirmationCc' => ['intruder@example.test'], 'orderConfirmationBcc' => []];
        foreach ([$this->userA, $this->adminA, $this->agent] as $user) {
            self::assertSame(403, $this->request('PATCH', $this->iri('clients', $this->clientA), $user, $payload)['status']);
        }
        self::assertSame(['cc-copy@example.test'], $this->stored('order_confirmation_cc'));
        self::assertSame(['bcc-copy@example.test'], $this->stored('order_confirmation_bcc'));

        $response = $this->request('PATCH', $this->iri('clients', $this->clientA), $this->admin, [
            'orderConfirmationCc' => [' Buyer@Example.test ', 'buyer@example.test', '', 'second@example.test'],
            'orderConfirmationBcc' => ['desk@example.test'],
        ]);
        self::assertSame(200, $response['status'], $response['raw']);
        self::assertSame(['Buyer@Example.test', 'second@example.test'], $response['body']['orderConfirmationCc'], 'trimmed, case kept, each once');
        self::assertSame(['Buyer@Example.test', 'second@example.test'], $this->stored('order_confirmation_cc'));
        self::assertSame(['desk@example.test'], $this->stored('order_confirmation_bcc'));
    }

    public function testAnInvalidOrTooLongListIsRefusedNamingTheEntry(): void
    {
        $invalid = $this->request('PATCH', $this->iri('clients', $this->clientA), $this->admin, [
            'orderConfirmationCc' => ['fine@example.test', 'not-an-address'],
        ]);
        self::assertSame(422, $invalid['status'], $invalid['raw']);
        self::assertSame('orderConfirmationCc[1]', $invalid['body']['violations'][0]['propertyPath'] ?? null);
        self::assertStringContainsString('not-an-address', $invalid['body']['violations'][0]['message'] ?? '');

        $tooMany = array_map(static fn (int $i): string => 'copy' . $i . '@example.test', range(1, Client::MAX_ORDER_CONFIRMATION_COPIES + 1));
        $tooLong = $this->request('PATCH', $this->iri('clients', $this->clientA), $this->admin, ['orderConfirmationBcc' => $tooMany]);
        self::assertSame(422, $tooLong['status'], $tooLong['raw']);
        self::assertSame('orderConfirmationBcc', $tooLong['body']['violations'][0]['propertyPath'] ?? null);

        self::assertSame(['cc-copy@example.test'], $this->stored('order_confirmation_cc'));
        self::assertSame(['bcc-copy@example.test'], $this->stored('order_confirmation_bcc'));
    }

    public function testANewCompanyStartsWithoutCopies(): void
    {
        $response = $this->request('POST', '/api/v1/clients', $this->admin, [
            'name' => 'New ' . $this->key,
            'code' => 'N-' . $this->key,
        ]);
        self::assertSame(201, $response['status'], $response['raw']);
        self::assertSame([], $response['body']['orderConfirmationCc']);
        self::assertSame([], $response['body']['orderConfirmationBcc']);
    }

    private function assertHidden(string $raw, string $where): void
    {
        foreach (self::FIELDS as $field) {
            self::assertStringNotContainsString($field, $raw, $where);
        }
        self::assertStringNotContainsString('copy@example.test', $raw, $where);
    }

    /** @return list<string> */
    private function stored(string $column): array
    {
        return json_decode((string) $this->dbValue(
            'SELECT ' . $column . ' FROM client WHERE id = :id',
            ['id' => $this->clientA->getId()]
        ), true);
    }
}
