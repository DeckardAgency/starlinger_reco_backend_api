<?php

namespace App\Service;

/**
 * The one place where resolved adjustments become a price. Used by the product
 * serializer (shop listing), the order processor (price snapshot) and the
 * client-product endpoints so the arithmetic cannot drift between them.
 *
 * Rules:
 *  - fixed price override: the client pays min(base, fixed). It is a discount
 *    only when it actually lowers the price; it never raises it.
 *  - percentage: base + round(base * percent / 100, 2). Negative = discount,
 *    positive = markup. The amount is rounded to cents and then taken off (or
 *    added), exactly as the old shop computes its discount prices
 *    (DiscountRulesManager: price_base - round(price_base * percent / 100, 2));
 *    rounding the whole price instead can land one cent apart.
 *  - no adjustment (null or 0 %): the base price, unchanged.
 *  - markup AND discount for the same client (applyAdjustments): the markup is
 *    applied first and becomes the client's regular price; the discount (or
 *    fixed price) is then applied to that marked-up price and shown against it.
 */
final class PriceAdjuster
{
    /**
     * Compose the client's markup and discount into one price.
     */
    public function applyAdjustments(float $basePrice, ResolvedAdjustments $adjustments): AdjustedPrice
    {
        $markedUp = $this->apply($basePrice, $adjustments->markup);
        if ($adjustments->discount === null) {
            return $markedUp;
        }

        $discounted = $this->apply($markedUp->finalPrice, $adjustments->discount);
        if (!$discounted->isDiscount) {
            // e.g. a fixed price that does not undercut the marked-up price.
            return $markedUp;
        }

        return new AdjustedPrice(
            finalPrice: $discounted->finalPrice,
            isDiscount: true,
            isMarkup: $markedUp->isMarkup,
            discountPercentForDisplay: $discounted->discountPercentForDisplay,
            // The marked-up price is what the client sees struck through.
            originalPriceForDisplay: $markedUp->finalPrice,
        );
    }

    public function apply(float $basePrice, ?ResolvedDiscount $resolved): AdjustedPrice
    {
        if ($resolved === null) {
            return $this->unchanged($basePrice);
        }

        if ($resolved->fixedPrice !== null) {
            $finalPrice = round(min($basePrice, $resolved->fixedPrice), 2);
            if ($finalPrice >= $basePrice || $basePrice <= 0) {
                return $this->unchanged($basePrice);
            }

            return new AdjustedPrice(
                finalPrice: $finalPrice,
                isDiscount: true,
                isMarkup: false,
                discountPercentForDisplay: round(($basePrice - $finalPrice) / $basePrice * 100, 2),
                originalPriceForDisplay: $basePrice,
            );
        }

        if ($resolved->percent == 0.0) {
            return $this->unchanged($basePrice);
        }

        // round() is symmetric, so a negative percent gives exactly -round(base x |percent|).
        // The outer round only drops float noise (10.05 - 3.02 = 7.030000000000001);
        // every production price has at most two decimals.
        $finalPrice = round($basePrice + round($basePrice * $resolved->percent / 100, 2), 2);

        if ($resolved->percent < 0) {
            return new AdjustedPrice(
                finalPrice: $finalPrice,
                isDiscount: true,
                isMarkup: false,
                discountPercentForDisplay: abs($resolved->percent),
                originalPriceForDisplay: $basePrice,
            );
        }

        return new AdjustedPrice(
            finalPrice: $finalPrice,
            isDiscount: false,
            isMarkup: true,
            discountPercentForDisplay: 0.0,
            originalPriceForDisplay: $finalPrice,
        );
    }

    private function unchanged(float $basePrice): AdjustedPrice
    {
        return new AdjustedPrice(
            finalPrice: $basePrice,
            isDiscount: false,
            isMarkup: false,
            discountPercentForDisplay: 0.0,
            originalPriceForDisplay: $basePrice,
        );
    }
}
