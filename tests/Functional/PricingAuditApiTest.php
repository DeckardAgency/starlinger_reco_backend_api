<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ClientProductPrice;
use Monolog\LogRecord;

/**
 * What a customer pays is on record: every create, change and delete of a client
 * price (and of the other price and discount rules, same listener) and every manual
 * change of a company's spent budget, with old and new value and the actor.
 */
final class PricingAuditApiTest extends IsolationTestCase
{
    private ClientProductPrice $price;

    protected static function prefix(): string
    {
        return 'price-audit';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->price = $this->makeClientPrice($this->clientA, 71.0);
        $this->em->flush();
    }

    public function testPriceChangesAreAuditedWithOldAndNewValueAndTheActor(): void
    {
        $url = '/api/v1/client_product_prices/' . $this->price->getId();

        self::assertSame(200, $this->request('PATCH', $url, $this->admin, ['price' => 99.5])['status']);
        $changed = $this->records('price.changed');
        self::assertCount(1, $changed);
        self::assertSame('ClientProductPrice', $changed[0]->context['entity']);
        self::assertSame($this->clientA->getId(), $changed[0]->context['client_id']);
        self::assertEquals(['old' => 71.0, 'new' => 99.5], $changed[0]->context['values']['price']);
        self::assertSame($this->admin->getId(), $changed[0]->context['actor']['id']);

        self::assertSame(204, $this->request('DELETE', $url, $this->admin)['status']);
        $deleted = $this->records('price.deleted');
        self::assertCount(1, $deleted);
        self::assertSame($this->price->getId(), $deleted[0]->context['id']);
        self::assertEquals(99.5, $deleted[0]->context['values']['price']);

        $created = $this->request('POST', '/api/v1/client_product_prices', $this->admin, [
            'client' => $this->iri('clients', $this->clientA),
            'product' => $this->iri('products', $this->product),
            'price' => 12.25,
        ]);
        self::assertSame(201, $created['status'], json_encode($created['body']));
        self::assertCount(1, $this->records('price.created'));
    }

    public function testAManualChangeOfTheSpentBudgetIsAudited(): void
    {
        $answer = $this->request('PATCH', $this->iri('clients', $this->clientA), $this->admin, ['amountSpent' => '1234.00']);
        self::assertSame(200, $answer['status'], json_encode($answer['body']));

        $changed = $this->records('client.changed');
        self::assertCount(1, $changed);
        self::assertContains('amountSpent', $changed[0]->context['fields']);
        self::assertSame('1234.00', $changed[0]->context['values']['amountSpent']['new']);
    }

    /** @return list<LogRecord> audit records of the last request */
    private function records(string $event): array
    {
        return array_values(array_filter(
            self::getContainer()->get('monolog.handler.audit_test')->getRecords(),
            static fn (LogRecord $record): bool => $record->message === $event
        ));
    }
}
