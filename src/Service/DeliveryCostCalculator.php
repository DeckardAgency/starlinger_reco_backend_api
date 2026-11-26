<?php

namespace App\Service;

use App\Entity\Country;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Repository\AddressRepository;
use App\Repository\DeliveryPriceRepository;
use App\Repository\DeliveryTypeRepository;
use App\Repository\FuelSurchargeRepository;
use App\Repository\PackagingPriceRepository;

/**
 * Net delivery charge from the imported legacy price lists: DHL zone of the
 * destination country × weight tier (+ step price above the tier), times the
 * fuel surcharge multiplier, plus the packaging price for the weight.
 *
 * One calculation for both the checkout display (GET /delivery-cost/calculate)
 * and the delivery line the ERP handoff sends to abas, so they never drift.
 */
class DeliveryCostCalculator
{
    public function __construct(
        private readonly DeliveryPriceRepository $deliveryPriceRepository,
        private readonly DeliveryTypeRepository $deliveryTypeRepository,
        private readonly FuelSurchargeRepository $fuelSurchargeRepository,
        private readonly PackagingPriceRepository $packagingPriceRepository,
        private readonly AddressRepository $addressRepository,
    ) {
    }

    /**
     * @return array<string, mixed> the /delivery-cost/calculate response body
     */
    public function calculate(Country $country, float $weight, ?DeliveryType $deliveryType = null): array
    {
        $empty = [
            'deliveryCost' => 0,
            'fuelSurchargeMultiplier' => 1.0,
            'fuelSurchargeCost' => 0,
            'packagingCost' => 0,
            'totalShippingCost' => 0,
            'deliveryDays' => null,
        ];

        $dhlZone = $country->getDhlZone();
        if ($dhlZone === null) {
            return $empty + ['message' => 'No DHL zone configured for this country'];
        }

        $deliveryType ??= $this->deliveryTypeRepository->findDefault()
            ?? ($this->deliveryTypeRepository->findActive()[0] ?? null);
        if (!$deliveryType) {
            return $empty + ['message' => 'No delivery type available'];
        }

        $deliveryPrice = $this->deliveryPriceRepository->findPriceForWeightAndZone($deliveryType, $weight, $dhlZone);
        if (!$deliveryPrice) {
            return $empty + [
                'deliveryTypeName' => $deliveryType->getName(),
                'dhlZone' => $dhlZone,
                'weight' => $weight,
                'message' => 'No price found for this weight and zone',
            ];
        }

        $totalCost = (float) $deliveryPrice->getPriceBase();

        // Step pricing above the tier's start weight
        $stepStartsAt = $deliveryPrice->getStepStartsAt() ? (float) $deliveryPrice->getStepStartsAt() : null;
        $forEveryNextSize = $deliveryPrice->getForEveryNextSize() ? (float) $deliveryPrice->getForEveryNextSize() : null;
        $priceBaseStep = $deliveryPrice->getPriceBaseStep() ? (float) $deliveryPrice->getPriceBaseStep() : null;
        if ($stepStartsAt !== null && $forEveryNextSize !== null && $priceBaseStep !== null
            && $weight > $stepStartsAt && $forEveryNextSize > 0) {
            $totalCost += ceil(($weight - $stepStartsAt) / $forEveryNextSize) * $priceBaseStep;
        }

        $deliveryCost = round($totalCost, 2);

        $fuelSurcharge = $this->fuelSurchargeRepository->findLatestForDeliveryType($deliveryType);
        $fuelSurchargeMultiplier = $fuelSurcharge ? (float) $fuelSurcharge->getFuelSurcharge() : 1.0;
        $fuelSurchargeCost = round($deliveryCost * $fuelSurchargeMultiplier - $deliveryCost, 2);
        $deliveryCostWithFuel = round($deliveryCost * $fuelSurchargeMultiplier, 2);

        $packagingPrice = $this->packagingPriceRepository->findPriceForSize($weight);
        $packagingCost = $packagingPrice ? round((float) $packagingPrice->getPriceBase(), 2) : 0.0;

        return [
            'deliveryCost' => $deliveryCost,
            'fuelSurchargeMultiplier' => $fuelSurchargeMultiplier,
            'fuelSurchargeCost' => $fuelSurchargeCost,
            'packagingCost' => $packagingCost,
            'totalShippingCost' => round($deliveryCostWithFuel + $packagingCost, 2),
            'deliveryDays' => $deliveryPrice->getDeliveryDays(),
            'deliveryTypeName' => $deliveryType->getName(),
            'dhlZone' => $dhlZone,
            'weight' => $weight,
        ];
    }

    /**
     * The order's net delivery charge, as the checkout showed it: shipping
     * address country, summed item weight, the order's delivery type.
     * Null when it can't be determined (no shipping address/country).
     */
    public function forOrder(Order $order): ?float
    {
        $address = $order->getShippingAddressId() ? $this->addressRepository->find($order->getShippingAddressId()) : null;
        $country = $address?->getCountry();
        if (!$country) {
            return null;
        }

        return (float) $this->calculate($country, self::orderWeight($order), $order->getDeliveryType())['totalShippingCost'];
    }

    /** Summed item weight in kg (Product::getWeightKg, as the checkout sums it). */
    public static function orderWeight(Order $order): float
    {
        $weight = 0.0;
        foreach ($order->getItems() as $item) {
            $weight += $item->getQuantity() * ($item->getProduct()?->getWeightKg() ?? 0.0);
        }

        return round($weight, 3);
    }
}
