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
 * 1. size = summed product weight x the delivery type's gross factor (DHL: 1.2,
 *    the packed weight); a type without a gross factor counts as size 0;
 * 2. DHL zone of the destination country x weight tier, plus the tier's step
 *    price; no zone, no tier or no weight: no transport price;
 * 3. x the fuel surcharge multiplier, + the packaging price for the size,
 *    rounded UP to a whole euro. Packaging is charged even without a transport
 *    price, as in the old shop.
 *
 * Parity rule (product decision, 7 Dec 2026: "same as the old shop"): the
 * arithmetic runs on the same unrounded floats in the same order as the old
 * code, and the size goes into the tier and packaging lookups as the old shop
 * writes it into its SQL (PHP's float-to-string, 14 significant digits). That
 * way every weight lands on the same tier, step and euro, edge cases included.
 *
 * Checked against the old shop's real orders with `app:erp:compare-legacy`.
 *
 * One calculation for both the checkout display (GET /delivery-cost/calculate)
 * and the delivery charge fixed on the order, so they never drift.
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
        $deliveryType ??= $this->deliveryTypeRepository->findDefault()
            ?? ($this->deliveryTypeRepository->findActive()[0] ?? null);
        if (!$deliveryType) {
            return [
                'deliveryCost' => 0,
                'fuelSurchargeMultiplier' => 1.0,
                'fuelSurchargeCost' => 0,
                'packagingCost' => 0,
                'totalShippingCost' => 0,
                'deliveryDays' => null,
                'message' => 'No delivery type available',
            ];
        }

        $size = $weight > 0 ? $weight * self::grossFactor($deliveryType) : 0.0;

        $dhlZone = $country->getDhlZone();
        $deliveryPrice = ($size > 0 && $dhlZone !== null)
            ? $this->deliveryPriceRepository->findPriceForWeightAndZone($deliveryType, self::asSqlNumber($size), $dhlZone)
            : null;
        $transport = $deliveryPrice ? self::tierPrice($deliveryPrice, $size) : 0.0;

        $fuelSurcharge = $this->fuelSurchargeRepository->findCurrent();
        $fuelSurchargeMultiplier = $fuelSurcharge ? (float) $fuelSurcharge->getFuelSurcharge() : 1.0;

        $packagingPrice = $this->packagingPriceRepository->findPriceForSize(self::asSqlNumber($size));
        $packaging = $packagingPrice ? (float) $packagingPrice->getPriceBase() : 0.0;

        $result = [
            // Breakdown for display; the charge itself is totalShippingCost.
            'deliveryCost' => round($transport, 2),
            'fuelSurchargeMultiplier' => $fuelSurchargeMultiplier,
            'fuelSurchargeCost' => round($transport * $fuelSurchargeMultiplier - $transport, 2),
            'packagingCost' => round($packaging, 2),
            'totalShippingCost' => (float) ceil($transport * $fuelSurchargeMultiplier + $packaging),
            'deliveryDays' => $deliveryPrice?->getDeliveryDays(),
            'deliveryTypeName' => $deliveryType->getName(),
            'dhlZone' => $dhlZone,
            'weight' => $weight,
            'chargeableWeight' => round($size, 6),
        ];

        // Informational only: the old shop charges packaging in both cases.
        if ($dhlZone === null) {
            $result['message'] = 'No DHL zone configured for this country';
        } elseif ($size > 0 && !$deliveryPrice) {
            $result['message'] = 'No price found for this weight and zone';
        }

        return $result;
    }

    /**
     * The delivery type's gross factor. Like the old shop, a type without one
     * makes the size 0 (packaging only).
     */
    public static function grossFactor(?DeliveryType $deliveryType): float
    {
        $factor = (float) $deliveryType?->getGrossFactor();

        return $factor > 0 ? $factor : 0.0;
    }

    /**
     * Tier base price plus its step price. Same rule and same float arithmetic as
     * the old shop: the first step is due from 0.01 kg above (stepStartsAt -
     * forEveryNextSize), then one more for every further forEveryNextSize.
     */
    private static function tierPrice(DeliveryPrice $deliveryPrice, float $size): float
    {
        $price = (float) $deliveryPrice->getPriceBase();

        $stepPrice = (float) $deliveryPrice->getPriceBaseStep();
        $stepSize = (float) $deliveryPrice->getForEveryNextSize();
        $stepStartsAt = (float) $deliveryPrice->getStepStartsAt();
        if ($stepPrice <= 0 || $stepSize <= 0 || $stepStartsAt <= 0) {
            return $price;
        }

        $firstStepFrom = $stepStartsAt - $stepSize + 0.01;
        $extra = $size >= $firstStepFrom ? $size - $firstStepFrom : 0.0;

        return $price + $stepPrice * floor($extra / $stepSize);
    }

    /**
     * The size as the old shop puts it into its SQL: PHP's float-to-string
     * (precision 14), so 6 x 1.2 = 7.199999999999999 is looked up as 7.2.
     */
    private static function asSqlNumber(float $size): string
    {
        return (string) $size;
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

    /** Summed item weight in kg, unrounded and in item order, as the old shop sums it. */
    public static function orderWeight(Order $order): float
    {
        $weight = 0.0;
        foreach ($order->getItems() as $item) {
            $weight += ($item->getProduct()?->getWeightKg() ?? 0.0) * $item->getQuantity();
        }

        return $weight;
    }
}
