<?php

namespace App\Exception;

use App\Entity\Product;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * 422: products of the order can no longer be ordered (deleted, inactive or out of
 * stock). Names ALL of them at once, so the webshop can take every such line out of
 * the cart in one go, as the old shop drops them, instead of failing on one line
 * after the other.
 *
 * Body: `detail` plus `unavailableProducts: [{productId, partNo, name}]`.
 */
final class ProductsUnavailableException extends UnprocessableEntityHttpException implements StructuredProblemInterface
{
    /** @var list<array{productId: int, partNo: ?string, name: ?string}> */
    private readonly array $products;

    /**
     * @param list<array{productId: int, partNo: ?string, name: ?string}> $products
     */
    public function __construct(array $products)
    {
        // One entry per product: an agent's cart may hold the same product for several customers.
        $unique = [];
        foreach ($products as $product) {
            $unique[$product['productId']] ??= $product;
        }
        $this->products = array_values($unique);

        $labels = array_map(
            static fn (array $p): string => $p['partNo'] ?: ($p['name'] ?: '#' . $p['productId']),
            $this->products
        );
        parent::__construct(sprintf('These products are no longer available: %s.', implode(', ', $labels)));
    }

    /** @return array{productId: int, partNo: ?string, name: ?string} */
    public static function describe(Product $product): array
    {
        return [
            'productId' => (int) $product->getId(),
            'partNo' => $product->getPartNo(),
            'name' => $product->getName(),
        ];
    }

    /** @return list<array{productId: int, partNo: ?string, name: ?string}> */
    public function getProducts(): array
    {
        return $this->products;
    }

    public function getProblemExtensions(): array
    {
        return ['unavailableProducts' => $this->products];
    }
}
