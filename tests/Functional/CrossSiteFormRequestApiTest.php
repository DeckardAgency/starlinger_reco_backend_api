<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * What a cross-site form can send (urlencoded, multipart, text/plain, POST with
 * _method) must not reach an API write, whatever the Origin check decides: it is the
 * second line behind CsrfOriginSubscriber. These requests carry no Origin header, so
 * only the content type and method rules stand between them and the controllers.
 */
final class CrossSiteFormRequestApiTest extends IsolationTestCase
{
    protected static function prefix(): string
    {
        return 'csrf-form';
    }

    public function testATextPlainJsonCheckoutIsRefused(): void
    {
        $answer = $this->request('POST', '/api/v1/orders/checkout', $this->userA, [
            'groups' => [[
                'onBehalfOfClient' => null,
                'shippingAddressId' => $this->addressA->getId(),
                'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
            ]],
        ], 'text/plain');

        self::assertSame(415, $answer['status'], json_encode($answer['body']));
        self::assertSame(0, (int) $this->dbValue('SELECT COUNT(*) FROM `order` WHERE user_id = :u', ['u' => $this->userA->getId()]));
    }

    public function testMethodOverrideNoLongerTurnsAPostIntoADelete(): void
    {
        $answer = $this->request('POST', $this->iri('users', $this->userB) . '?_method=DELETE', $this->admin);

        self::assertContains($answer['status'], [405, 415], json_encode($answer['body']));
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM user WHERE id = :id', ['id' => $this->userB->getId()]));
    }

    public function testAnEmptyFormPostToABodilessActionIsRefused(): void
    {
        // A draft: even if the request got through, nothing would be sent anywhere.
        $draft = $this->makeOrder($this->userA, true);
        $this->em->flush();

        $form = $this->request('POST', '/api/v1/orders/' . $draft->getId() . '/erp/send', $this->admin, null, 'application/x-www-form-urlencoded');
        self::assertSame(415, $form['status'], json_encode($form['body']));

        // Control: the same call as the admin app makes it (no body, no content type) is answered.
        self::assertSame(409, $this->request('POST', '/api/v1/orders/' . $draft->getId() . '/erp/send', $this->admin)['status']);
    }
}
