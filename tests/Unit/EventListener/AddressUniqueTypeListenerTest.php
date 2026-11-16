<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\Entity\Address;
use App\Entity\Client;
use App\Tests\Integration\Repository\DatabaseTestCase;

/**
 * AddressUniqueTypeListener against real rows: one billing address per client,
 * any number of delivery addresses.
 */
final class AddressUniqueTypeListenerTest extends DatabaseTestCase
{
    protected const TAG = 'AUT';

    private Client $company;
    private Client $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeClient('A');
        $this->otherCompany = $this->makeClient('B');
    }

    public function testNewBillingAddressReplacesThePreviousOneOfTheSameClient(): void
    {
        $old = $this->makeAddress($this->company, billing: true, delivery: true);
        $others = $this->makeAddress($this->otherCompany, billing: true, delivery: false);

        $new = $this->makeAddress($this->company, billing: true, delivery: false);

        self::assertSame(
            [$old->getId() => [false, true], $new->getId() => [true, false], $others->getId() => [true, false]],
            $this->flags($old, $new, $others),
            'the old address keeps its delivery flag, another client keeps its billing address'
        );
    }

    public function testSwitchingAnExistingAddressToBillingUnsetsTheOthers(): void
    {
        $billing = $this->makeAddress($this->company, billing: true, delivery: false);
        $plain = $this->makeAddress($this->company, billing: false, delivery: true);

        $plain->setIsBilling(true);
        $this->em->flush();

        self::assertSame(
            [$billing->getId() => [false, false], $plain->getId() => [true, true]],
            $this->flags($billing, $plain)
        );
    }

    public function testSavingANonBillingAddressLeavesTheBillingAddressAlone(): void
    {
        $billing = $this->makeAddress($this->company, billing: true, delivery: false);

        $delivery = $this->makeAddress($this->company, billing: false, delivery: true);
        $delivery->setCity('Linz');
        $this->em->flush();

        self::assertSame(
            [$billing->getId() => [true, false], $delivery->getId() => [false, true]],
            $this->flags($billing, $delivery)
        );
    }

    public function testSeveralDeliveryAddressesMayCoexist(): void
    {
        $first = $this->makeAddress($this->company, billing: false, delivery: true);
        $second = $this->makeAddress($this->company, billing: false, delivery: true);
        $third = $this->makeAddress($this->company, billing: true, delivery: true);

        self::assertSame(
            [$first->getId() => [false, true], $second->getId() => [false, true], $third->getId() => [true, true]],
            $this->flags($first, $second, $third)
        );
    }

    private function makeAddress(Client $client, bool $billing, bool $delivery): Address
    {
        $address = (new Address())
            ->setClient($client)
            ->setStreet('Main Street 1')
            ->setCity('Vienna')
            ->setIsBilling($billing)
            ->setIsDelivery($delivery);
        $this->em->persist($address);
        $this->em->flush();

        return $address;
    }

    /** @return array<int, array{bool, bool}> id => [isBilling, isDelivery], read straight from the database */
    private function flags(Address ...$addresses): array
    {
        $flags = [];
        foreach ($addresses as $address) {
            $row = $this->em->getConnection()->fetchAssociative(
                'SELECT is_billing, is_delivery FROM address WHERE id = :id',
                ['id' => $address->getId()]
            );
            $flags[$address->getId()] = [(bool) $row['is_billing'], (bool) $row['is_delivery']];
        }

        return $flags;
    }
}
