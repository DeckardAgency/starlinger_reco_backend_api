<?php

namespace App\Serializer;

use App\Entity\Product;
use App\Service\DiscountResolver;
use App\Service\PriceAdjuster;
use App\Service\PriceCalculator;
use App\Service\PricingClientResolver;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Adds the current client's price to every serialized Product, priced exactly
 * like an order line (OrderPriceProcessor::updateOrderItemPrices): the client's
 * own price when one is valid, else the catalogue price, then markup and/or
 * discount. Fields: `hasDiscount`, `campaignDiscountPercent` (positive, rendered
 * as "-X%"), `discountedPrice`, `discountSource`, `hasCustomerPrice`.
 *
 * The old shop shows a customer's own price as "Your price" next to the
 * "Regular price" (product decision, 7 Dec 2026: show it like the old shop),
 * so a lower customer price is reported like a discount against the catalogue
 * price. A markup replaces `price` with the raised price; a discount for the
 * same client is then shown against that raised price. Math lives in PriceAdjuster.
 *
 * "Current client" is the user's own company, or the client named by
 * `?forClient=<id>` (client agents / admins); see PricingClientResolver, which
 * also throws the 400/403/404 for a bad or unauthorised value.
 */
class ProductDiscountNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const ALREADY_CALLED_KEY = 'product_discount_normalizer_already_called';

    public function __construct(
        private DiscountResolver $discountResolver,
        private PriceAdjuster $priceAdjuster,
        private PricingClientResolver $pricingClientResolver,
        private PriceCalculator $priceCalculator,
    ) {}

    public function normalize(mixed $object, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $context[self::ALREADY_CALLED_KEY . spl_object_id($object)] = true;

        /** @var array $data */
        $data = $this->normalizer->normalize($object, $format, $context);

        /** @var Product $object */
        $client = $this->pricingClientResolver->resolve();

        $catalogPrice = (float) ($data['price'] ?? $object->getPrice());
        $basePrice = $catalogPrice;
        $customerPrice = null;
        if ($client !== null) {
            $this->priceCalculator->prefetchAllClientPrices($client);
            $customerPrice = $this->priceCalculator->getClientProductPrice($client, $object);
            if ($customerPrice !== null) {
                $basePrice = $customerPrice->getEffectivePrice();
            }
        }

        $adjustments = $this->discountResolver->resolveAdjustments($object, $client);
        $adjusted = $this->priceAdjuster->applyAdjustments($basePrice, $adjustments);

        // The reference ("Regular price") is what the order line records as its
        // original price: the marked-up price for a markup, else the catalogue price.
        $reference = $adjusted->isMarkup ? $adjusted->originalPriceForDisplay : $catalogPrice;
        $final = $adjusted->finalPrice;

        if (array_key_exists('price', $data)) {
            // A markup is simply the client's (regular) price. A customer price above
            // the catalogue price is charged as is, so it is the price shown.
            if ($adjusted->isMarkup || $final > $reference) {
                $data['price'] = max($reference, $final);
            }
        }

        $data['hasCustomerPrice'] = $customerPrice !== null;
        if ($final < $reference) {
            // Shown as: regular price, "-X%", the client's price.
            $data['hasDiscount'] = true;
            $data['campaignDiscountPercent'] = $customerPrice === null && $adjusted->isDiscount
                ? $adjusted->discountPercentForDisplay
                : round(($reference - $final) / $reference * 100, 2);
            $data['discountedPrice'] = $final;
            $data['discountSource'] = $adjustments->discount?->source ?? 'customer_price';
        } else {
            $data['hasDiscount'] = false;
            $data['campaignDiscountPercent'] = 0;
            $data['discountedPrice'] = null;
            $data['discountSource'] = null;
        }

        return $data;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if (!$data instanceof Product) {
            return false;
        }

        if (isset($context[self::ALREADY_CALLED_KEY . spl_object_id($data)])) {
            return false;
        }

        return true;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            Product::class => false,
        ];
    }
}
