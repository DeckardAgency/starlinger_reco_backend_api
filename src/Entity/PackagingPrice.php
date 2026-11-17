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
use App\Repository\PackagingPriceRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;

use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['packaging_price:read']]
        ),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['packaging_price:read']],
            denormalizationContext: ['groups' => ['packaging_price:write']]
        ),
        new Get(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['packaging_price:read']]
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['packaging_price:read']],
            denormalizationContext: ['groups' => ['packaging_price:write']]
        ),
        new Delete(security: "is_granted('ROLE_ADMIN')")
    ],
    normalizationContext: ['groups' => ['packaging_price:read']],
    denormalizationContext: ['groups' => ['packaging_price:write']]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'name' => 'partial'
])]
#[ApiFilter(NumericFilter::class, properties: ['sizeFrom', 'sizeTo', 'priceBase'])]
#[ApiFilter(OrderFilter::class, properties: ['name', 'sizeFrom', 'sizeTo', 'priceBase'])]
#[ORM\Entity(repositoryClass: PackagingPriceRepository::class)]
#[ORM\Table]
class PackagingPrice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['packaging_price:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['packaging_price:read', 'packaging_price:write'])]
    private ?string $name = null;

    #[ORM\Column(type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Groups(['packaging_price:read', 'packaging_price:write'])]
    private ?string $sizeFrom = null;

    #[ORM\Column(type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Groups(['packaging_price:read', 'packaging_price:write'])]
    private ?string $sizeTo = null;

    #[ORM\Column(type: 'decimal', precision: 12, scale: 4)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(100000000),
    ])]
    #[Assert\NotNull]
    #[Groups(['packaging_price:read', 'packaging_price:write'])]
    private ?string $priceBase = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['packaging_price:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['packaging_price:read'])]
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
