<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\DeliveryType;
use App\Entity\PaymentType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a customer must send to place an order (OrderPriceProcessor::assertReadyToPlace):
 * an active delivery address of the company the order is for, and an available delivery
 * and payment type. Tests that are about something else merge placement() into their
 * order body and call removePlacementFixtures() first thing in tearDown.
 */
trait OrderPlacementFixtures
{
    /** @var int[] addresses this trait created */
    private array $placementAddressIds = [];
    private ?int $placementDeliveryTypeId = null;
    private ?int $placementPaymentTypeId = null;

    /**
     * The company's first active delivery address (a new one without a country, so no
     * tax, when it has none) and an available delivery and payment type.
     *
     * @return array{shippingAddressId: int, deliveryType: string, paymentType: string}
     */
    protected function placement(EntityManagerInterface $em, Client $company): array
    {
        $address = $em->getRepository(Address::class)->findOneBy(
            ['client' => $company->getId(), 'isDelivery' => true, 'isActive' => true],
            ['id' => 'ASC']
        );
        if ($address === null) {
            $address = (new Address())
                ->setClient($em->getReference(Client::class, $company->getId()))
                ->setStreet('Placement Street 1')
                ->setCity('Testtown')
                ->setPostalCode('1000')
                ->setIsDelivery(true);
            $em->persist($address);
            $em->flush();
            $this->placementAddressIds[] = (int) $address->getId();
        }

        return ['shippingAddressId' => (int) $address->getId()] + $this->placementTypes($em);
    }

    /**
     * An available delivery and payment type, created once per test.
     *
     * @return array{deliveryType: string, paymentType: string}
     */
    protected function placementTypes(EntityManagerInterface $em): array
    {
        if ($this->placementDeliveryTypeId === null) {
            $deliveryType = (new DeliveryType())->setName('Placement delivery ' . bin2hex(random_bytes(4)));
            $paymentType = (new PaymentType())->setName('Placement payment ' . bin2hex(random_bytes(4)));
            $em->persist($deliveryType);
            $em->persist($paymentType);
            $em->flush();
            $this->placementDeliveryTypeId = (int) $deliveryType->getId();
            $this->placementPaymentTypeId = (int) $paymentType->getId();
        }

        return [
            'deliveryType' => '/api/v1/delivery_types/' . $this->placementDeliveryTypeId,
            'paymentType' => '/api/v1/payment_types/' . $this->placementPaymentTypeId,
        ];
    }

    /** Removes what placement() created; orders keep existing, without the types. */
    protected function removePlacementFixtures(EntityManagerInterface $em): void
    {
        $conn = $em->getConnection();
        foreach ($this->placementAddressIds as $id) {
            $conn->executeStatement('DELETE FROM address WHERE id = :id', ['id' => $id]);
        }
        if ($this->placementDeliveryTypeId !== null) {
            $conn->executeStatement('UPDATE `order` SET delivery_type_id = NULL WHERE delivery_type_id = :id', ['id' => $this->placementDeliveryTypeId]);
            $conn->executeStatement('DELETE FROM delivery_type WHERE id = :id', ['id' => $this->placementDeliveryTypeId]);
        }
        if ($this->placementPaymentTypeId !== null) {
            $conn->executeStatement('UPDATE `order` SET payment_type_id = NULL WHERE payment_type_id = :id', ['id' => $this->placementPaymentTypeId]);
            $conn->executeStatement('DELETE FROM payment_type WHERE id = :id', ['id' => $this->placementPaymentTypeId]);
        }
        $this->placementAddressIds = [];
        $this->placementDeliveryTypeId = null;
        $this->placementPaymentTypeId = null;
    }
}
