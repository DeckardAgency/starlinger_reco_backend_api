<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\NumericFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\DeliveryPriceRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;

use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['delivery_price:read']]
        ),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['delivery_price:read']],
            denormalizationContext: ['groups' => ['delivery_price:write']]
        ),
        new Get(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['delivery_price:read']]
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['delivery_price:read']],
            denormalizationContext: ['groups' => ['delivery_price:write']]
        ),
        new Delete(security: "is_granted('ROLE_ADMIN')")
    ],
    normalizationContext: ['groups' => ['delivery_price:read']],
    denormalizationContext: ['groups' => ['delivery_price:write']]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'name' => 'partial',
    'deliveryType.id' => 'exact'
])]
#[ApiFilter(NumericFilter::class, properties: ['dhlZone', 'sizeFrom', 'sizeTo'])]
#[ApiFilter(OrderFilter::class, properties: ['name', 'dhlZone', 'sizeFrom', 'sizeTo', 'priceBase', 'stepStartsAt', 'forEveryNextSize', 'priceBaseStep'])]
#[ORM\Entity(repositoryClass: DeliveryPriceRepository::class)]
#[ORM\Table]
#[ORM\Index(name: 'idx_delivery_price_lookup', columns: ['delivery_type_id', 'dhl_zone', 'size_from'])]
class DeliveryPrice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['delivery_price:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $name = null;

    #[ORM\ManyToOne(targetEntity: DeliveryType::class, inversedBy: 'prices')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?DeliveryType $deliveryType = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?int $dhlZone = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $postalCodeFrom = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $postalCodeTo = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $excludePostalCodes = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(1000000),
    ])]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $sizeFrom = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(1000000),
    ])]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $sizeTo = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Assert\NotNull]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $priceBase = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?int $deliveryDays = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(1000000),
    ])]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $stepStartsAt = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(1000000),
    ])]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $forEveryNextSize = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Groups(['delivery_price:read', 'delivery_price:write'])]
    private ?string $priceBaseStep = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['delivery_price:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['delivery_price:read'])]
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

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getDeliveryType(): ?DeliveryType
    {
        return $this->deliveryType;
    }

    public function setDeliveryType(?DeliveryType $deliveryType): static
    {
        $this->deliveryType = $deliveryType;
        return $this;
    }

    public function getDhlZone(): ?int
    {
        return $this->dhlZone;
    }

    public function setDhlZone(?int $dhlZone): static
    {
        $this->dhlZone = $dhlZone;
        return $this;
    }

    public function getPostalCodeFrom(): ?string
    {
        return $this->postalCodeFrom;
    }

    public function setPostalCodeFrom(?string $postalCodeFrom): static
    {
        $this->postalCodeFrom = $postalCodeFrom;
        return $this;
    }

    public function getPostalCodeTo(): ?string
    {
        return $this->postalCodeTo;
    }

    public function setPostalCodeTo(?string $postalCodeTo): static
    {
        $this->postalCodeTo = $postalCodeTo;
        return $this;
    }

    public function getExcludePostalCodes(): ?string
    {
        return $this->excludePostalCodes;
    }

    public function setExcludePostalCodes(?string $excludePostalCodes): static
    {
        $this->excludePostalCodes = $excludePostalCodes;
        return $this;
    }

    public function getSizeFrom(): ?string
    {
        return $this->sizeFrom;
    }

    public function setSizeFrom(?string $sizeFrom): static
    {
        $this->sizeFrom = $sizeFrom;
        return $this;
    }

    public function getSizeTo(): ?string
    {
        return $this->sizeTo;
    }

    public function setSizeTo(?string $sizeTo): static
    {
        $this->sizeTo = $sizeTo;
        return $this;
    }

    public function getPriceBase(): ?string
    {
        return $this->priceBase;
    }

    public function setPriceBase(string $priceBase): static
    {
        $this->priceBase = $priceBase;
        return $this;
    }

    public function getDeliveryDays(): ?int
    {
        return $this->deliveryDays;
    }

    public function setDeliveryDays(?int $deliveryDays): static
    {
        $this->deliveryDays = $deliveryDays;
        return $this;
    }

    public function getStepStartsAt(): ?string
    {
        return $this->stepStartsAt;
    }

    public function setStepStartsAt(?string $stepStartsAt): static
    {
        $this->stepStartsAt = $stepStartsAt;
        return $this;
    }

    public function getForEveryNextSize(): ?string
    {
        return $this->forEveryNextSize;
    }

    public function setForEveryNextSize(?string $forEveryNextSize): static
    {
        $this->forEveryNextSize = $forEveryNextSize;
        return $this;
    }

    public function getPriceBaseStep(): ?string
    {
        return $this->priceBaseStep;
    }

    public function setPriceBaseStep(?string $priceBaseStep): static
    {
        $this->priceBaseStep = $priceBaseStep;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeInterface $updatedAt): static
    {
        $this->updatedAt = $updatedAt;
        return $this;
    }
}
