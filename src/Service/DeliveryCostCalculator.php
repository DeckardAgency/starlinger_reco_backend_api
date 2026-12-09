<?php

namespace App\Service;

use App\Entity\Country;
use App\Entity\DeliveryPrice;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Repository\AddressRepository;
use App\Repository\DeliveryPriceRepository;
use App\Repository\DeliveryTypeRepository;
use App\Repository\FuelSurchargeRepository;
use App\Repository\PackagingPriceRepository;

/**
 * Net delivery charge from the imported legacy price lists, calculated exactly
 * like the old webshop (StarlingerCrmProcessManager::calculateDelivery), because
 * customers and abas are used to those amounts:
 *
 * 1. chargeable weight = product weight x the delivery type's gross factor
 *    (DHL: 1.2, the packed weight);
 * 2. DHL zone of the destination country x weight tier, plus the tier's step
 *    price; a cart without any weight gets no transport price at all;
 * 3. x the fuel surcharge multiplier, + the packaging price for the chargeable
 *    weight, rounded UP to a whole euro.
 *
 * Checked against the old shop's real orders with `app:erp:compare-legacy`.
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

        $grossFactor = self::grossFactor($deliveryType);
        // Rounded only to drop float noise (6 x 1.2 = 7.199999...), so tier edges behave.
        $chargeableWeight = round(max(0.0, $weight) * $grossFactor, 6);

        // A cart without any weight has nothing to look up: the old shop charges packaging only.
        $deliveryPrice = null;
        $deliveryCost = 0.0;
        if ($chargeableWeight > 0) {
            $deliveryPrice = $this->deliveryPriceRepository->findPriceForWeightAndZone($deliveryType, $chargeableWeight, $dhlZone);
            if (!$deliveryPrice) {
                return $empty + [
                    'deliveryTypeName' => $deliveryType->getName(),
                    'dhlZone' => $dhlZone,
                    'weight' => $weight,
                    'chargeableWeight' => $chargeableWeight,
                    'message' => 'No price found for this weight and zone',
                ];
            }
            $deliveryCost = round(self::tierPrice($deliveryPrice, $chargeableWeight), 2);
        }

        $fuelSurcharge = $this->fuelSurchargeRepository->findLatestForDeliveryType($deliveryType);
        $fuelSurchargeMultiplier = $fuelSurcharge ? (float) $fuelSurcharge->getFuelSurcharge() : 1.0;
        $fuelSurchargeCost = round($deliveryCost * $fuelSurchargeMultiplier - $deliveryCost, 2);

        $packagingPrice = $this->packagingPriceRepository->findPriceForSize($chargeableWeight);
        $packagingCost = $packagingPrice ? round((float) $packagingPrice->getPriceBase(), 2) : 0.0;

        return [
            'deliveryCost' => $deliveryCost,
            'fuelSurchargeMultiplier' => $fuelSurchargeMultiplier,
            'fuelSurchargeCost' => $fuelSurchargeCost,
            'packagingCost' => $packagingCost,
            // Whole euros, rounded up (the inner round only removes float noise such as 54.000000001).
            'totalShippingCost' => (float) ceil(round($deliveryCost * $fuelSurchargeMultiplier + $packagingCost, 6)),
            'deliveryDays' => $deliveryPrice?->getDeliveryDays(),
            'deliveryTypeName' => $deliveryType->getName(),
            'dhlZone' => $dhlZone,
            'weight' => $weight,
            'chargeableWeight' => $chargeableWeight,
        ];
    }

    /**
     * The delivery type's gross factor; a type without one is charged by product weight.
     */
    public static function grossFactor(?DeliveryType $deliveryType): float
    {
        $factor = (float) $deliveryType?->getGrossFactor();

        return $factor > 0 ? $factor : 1.0;
    }

    /**
     * Tier base price plus its step price. Same rule as the old shop: the first
     * step is due from 0.01 kg above (stepStartsAt - forEveryNextSize), then one
     * more for every further forEveryNextSize.
     */
    private static function tierPrice(DeliveryPrice $deliveryPrice, float $chargeableWeight): float
    {
        $price = (float) $deliveryPrice->getPriceBase();

        $stepPrice = (float) $deliveryPrice->getPriceBaseStep();
        $stepSize = (float) $deliveryPrice->getForEveryNextSize();
        $stepStartsAt = (float) $deliveryPrice->getStepStartsAt();
        if ($stepPrice <= 0 || $stepSize <= 0 || $stepStartsAt <= 0) {
            return $price;
        }

        $firstStepFrom = $stepStartsAt - $stepSize + 0.01;
        $extra = $chargeableWeight >= $firstStepFrom ? $chargeableWeight - $firstStepFrom : 0.0;

        // 1e-9 keeps an exact multiple (1.5 / 0.5) from landing just below the whole number.
        return $price + $stepPrice * floor($extra / $stepSize + 1e-9);
    }

    /**
     * The order's net delivery charge, as the checkout showed it: shipping
     * address country, summed item weight, the order's delivery type. A placed
     * order uses the country it was placed with (Order::$shippingCountry), not
     * the address row as it is today; older orders fall back to the row.
     * Null when it can't be determined (no shipping address/country).
     */
    public function forOrder(Order $order): ?float
    {
        $country = $order->getShippingCountry();
        if ($country === null && $order->getShippingAddressSnapshot() === null && $order->getShippingAddressId()) {
            $country = $this->addressRepository->find($order->getShippingAddressId())?->getCountry();
        }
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
