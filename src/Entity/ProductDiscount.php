<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\ProductDiscountRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Gedmo\Mapping\Annotation as Gedmo;
use App\Validator\Cents;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_discount:read']]
        ),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_discount:read']],
            denormalizationContext: ['groups' => ['product_discount:write']]
        ),
        new Get(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_discount:read']]
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_discount:read']],
            denormalizationContext: ['groups' => ['product_discount:write']]
        ),
        new Delete(security: "is_granted('ROLE_ADMIN')")
    ],
    normalizationContext: ['groups' => ['product_discount:read']],
    denormalizationContext: ['groups' => ['product_discount:write']]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'productId' => 'exact',
    'discountId' => 'exact'
])]
#[ORM\Entity(repositoryClass: ProductDiscountRepository::class)]
#[ORM\Table(name: 'product_discount')]
#[ORM\Index(name: 'idx_product_discount_product', columns: ['product_id'])]
#[ORM\Index(name: 'idx_product_discount_discount', columns: ['discount_id'])]
class ProductDiscount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['product_discount:read'])]
    private ?int $id = null;

    #[ORM\Column(name: 'product_id', type: 'integer', nullable: true)]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?int $productId = null;

    #[ORM\Column(name: 'discount_id', type: 'integer', nullable: true)]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?int $discountId = null;

    /**
     * Fixed price override for this product: the client pays min(base price, this).
     */
    #[ORM\Column(name: 'discount_price_base', type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
        new Cents(),
    ])]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?string $discountPriceBase = null;

    #[ORM\Column(name: 'discount_price_retail', type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?string $discountPriceRetail = null;

    /**
     * Per-link signed percentage overriding the parent Discount's adjustmentPercent
     * for this product (negative = discount, positive = markup). Null/0 = use the
     * parent's value. Ignored when discountPriceBase is set.
     */
    #[ORM\Column(type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\Range(min: -100, max: 999),
    ])]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?string $rebate = null;

    #[ORM\Column(type: 'integer', nullable: true, options: ['unsigned' => true])]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?int $type = null;

    #[ORM\Column(name: 'applied_to', length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['product_discount:read', 'product_discount:write'])]
    private ?string $appliedTo = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['product_discount:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['product_discount:read'])]
    private ?\DateTimeInterface $updatedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): static
    {
        $this->id = $id;
        return $this;
    }

    public function getProductId(): ?int
    {
        return $this->productId;
    }

    public function setProductId(?int $productId): static
    {
        $this->productId = $productId;
        return $this;
    }

    public function getDiscountId(): ?int
    {
        return $this->discountId;
    }

    public function setDiscountId(?int $discountId): static
    {
        $this->discountId = $discountId;
        return $this;
    }

    public function getDiscountPriceBase(): ?string
    {
        return $this->discountPriceBase;
    }

    public function setDiscountPriceBase(?string $discountPriceBase): static
    {
        $this->discountPriceBase = $discountPriceBase;
        return $this;
    }

    public function getDiscountPriceRetail(): ?string
    {
        return $this->discountPriceRetail;
    }

    public function setDiscountPriceRetail(?string $discountPriceRetail): static
    {
        $this->discountPriceRetail = $discountPriceRetail;
        return $this;
    }

    public function getRebate(): ?string
    {
        return $this->rebate;
    }

    public function setRebate(?string $rebate): static
    {
        $this->rebate = $rebate;
        return $this;
    }

    public function getType(): ?int
    {
        return $this->type;
    }

    public function setType(?int $type): static
    {
        $this->type = $type;
        return $this;
    }

    public function getAppliedTo(): ?string
    {
        return $this->appliedTo;
    }

    public function setAppliedTo(?string $appliedTo): static
    {
        $this->appliedTo = $appliedTo;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }
}
