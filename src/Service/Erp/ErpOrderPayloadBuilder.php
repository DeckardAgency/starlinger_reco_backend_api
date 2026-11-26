<?php

namespace App\Service\Erp;

use App\Entity\Order;

/**
 * Builds the order message for the ERP middleware exactly like the old webshop
 * (StarlingerBusinessBundle CupoManager::getOrderArray), because abas accepts
 * that shape today. Checked against the old shop's logged messages with
 * `app:erp:compare-legacy`.
 *
 * Field notes from the old code and its production logs:
 * - customerID: the customer company's abas number (client code; for an agent's
 *   order the company ordered for).
 * - portalRefID = shopOrderNbr: the webshop order number (4000xxx), abas stores
 *   it as "Webshop Order Number".
 * - division RC, clerk LEI, area manager JOV: fixed values in the old shop.
 * - price per line: line total net (quantity × net unit price), as text with
 *   two decimals; weight: unit weight in kg.
 * - delivery: an extra line with the delivery type's remote code (e.g. "233")
 *   and the net delivery charge, only when it is above zero.
 */
class ErpOrderPayloadBuilder
{
    public const DIVISION = 'RC';
    public const SB_SHORT = 'LEI';
    public const SB_MAIL = 'service.lei@starlinger.com';
    public const AM_SHORT = 'JOV';
    public const AM_MAIL = 'service.jov@starlinger.com';

    public function __construct(
        private readonly string $adminAppUrl,
    ) {
    }

    /**
     * @return array{headData: array<string, string>, articlesSelected: list<array<string, mixed>>}
     */
    public function build(Order $order, ?float $deliveryCost = null): array
    {
        $deliveryCost ??= $order->getDeliveryCost();

        $articles = [];
        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            $articles[] = [
                'articleNbr' => (string) $product?->getPartNo(),
                'portArtRefID' => '',
                'pcs' => $item->getQuantity(),
                'unit' => '',
                'name' => (string) $product?->getName(),
                'pos' => 1,
                'price' => number_format($item->getQuantity() * $item->getUnitPrice(), 2, '.', ''),
                'weight' => $product?->getWeightKg() ?? 0.0,
            ];
        }

        if ($deliveryCost !== null && $deliveryCost > 0) {
            $articles[] = [
                'articleNbr' => (string) $order->getDeliveryType()?->getRemoteCode(),
                'portArtRefID' => '',
                'pcs' => 1,
                'unit' => '',
                'name' => 'Delivery',
                'pos' => 1,
                'price' => round($deliveryCost, 2),
                'weight' => 0.0,
            ];
        }

        return [
            'headData' => [
                'customerID' => (string) self::customerCode($order),
                'portalRefID' => (string) $order->getOrderNumber(),
                'shopOrderNbr' => (string) $order->getOrderNumber(),
                'orderRefType' => 'Webshop',
                'division' => self::DIVISION,
                'SBShort' => self::SB_SHORT,
                'SBMail' => self::SB_MAIL,
                'TSShort' => '',
                'TSMail' => '',
                'AMShort' => self::AM_SHORT,
                'AMMail' => self::AM_MAIL,
                'userBackLink' => rtrim($this->adminAppUrl, '/') . '/admin/shop-orders/' . $order->getId() . '/edit',
            ],
            'articlesSelected' => $articles,
        ];
    }

    /**
     * What would make abas reject the order for certain; sending is refused
     * until it is fixed. Unknown customer numbers can only be caught by abas.
     *
     * @return list<string>
     */
    public function problems(Order $order, ?float $deliveryCost = null): array
    {
        $deliveryCost ??= $order->getDeliveryCost();
        $problems = [];

        if (!ctype_digit((string) $order->getOrderNumber())) {
            $problems[] = sprintf('Order number "%s" is not a webshop number yet.', $order->getOrderNumber());
        }
        if (trim((string) self::customerCode($order)) === '') {
            $problems[] = 'The customer company has no abas customer number (client code).';
        }
        if ($order->getItems()->isEmpty()) {
            $problems[] = 'The order has no items.';
        }
        foreach ($order->getItems() as $item) {
            if (trim((string) $item->getProduct()?->getPartNo()) === '') {
                $problems[] = sprintf('Product "%s" has no article number.', $item->getProduct()?->getName() ?? '#' . $item->getId());
            }
        }
        if ($deliveryCost !== null && $deliveryCost > 0 && trim((string) $order->getDeliveryType()?->getRemoteCode()) === '') {
            $problems[] = 'The delivery type has no abas article number (remote code) for the delivery line.';
        }

        return $problems;
    }

    public static function customerCode(Order $order): ?string
    {
        $client = $order->getOnBehalfOfClient() ?? $order->getUser()?->getClient();

        return $client?->getCode();
    }
}
