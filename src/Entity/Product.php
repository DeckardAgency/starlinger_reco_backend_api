<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\Filter\ProductSearchFilter;
use App\Repository\ProductRepository;
use App\State\Provider\RandomProductProvider;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use App\Validator\Cents;
use Symfony\Component\Validator\Constraints as Assert;
use Gedmo\Mapping\Annotation as Gedmo;
use ApiPlatform\OpenApi\Model;

#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table]
#[ORM\Index(name: "idx_product_part_no", columns: ["part_no"])]
#[ORM\Index(name: "idx_product_name", columns: ["name"])]
#[ORM\Index(name: "idx_product_slug", columns: ["slug"])]
#[ORM\Index(name: "idx_product_product_group_id", columns: ["product_group_id"])]
#[ApiResource(
    operations: [
        // Declared before `/products/{id}` so the literal segment is routed here.
        new GetCollection(
            uriTemplate: '/products/random',
            name: 'products_random',
            provider: RandomProductProvider::class,
            paginationEnabled: false,
            normalizationContext: ['groups' => ['product:read', 'media_item:read']],
            openapi: new Model\Operation(
                tags: ['Product'],
                summary: 'Random parts in stock',
                description: 'A random selection of active parts that are in stock (default 5, max 20). Not paginated: the collection holds exactly the returned parts.',
                parameters: [
                    new Model\Parameter(
                        name: 'limit',
                        in: 'query',
                        description: 'How many parts to return (1 to 20)',
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5]
                    ),
                    new Model\Parameter(
                        name: 'forClient',
                        in: 'query',
                        description: self::FOR_CLIENT_PARAMETER_DESCRIPTION,
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 1]
                    ),
                ],
            ),
        ),
        new Get(
            normalizationContext: ['groups' => ['product:read', 'product:item', 'media_item:read']],
            openapi: new Model\Operation(
                parameters: [
                    new Model\Parameter(
                        name: 'forClient',
                        in: 'query',
                        description: self::FOR_CLIENT_PARAMETER_DESCRIPTION,
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 1]
                    ),
                ],
            ),
        ),
        new GetCollection(
            // The old shop's "Latest first": available parts first, then newest (ProductSearchFilter keeps it after its rank).
            order: ['inStock' => 'DESC', 'createdAt' => 'DESC', 'id' => 'DESC'],
            paginationItemsPerPage: 30,
            paginationClientItemsPerPage: true,
            normalizationContext: ['groups' => ['product:read', 'media_item:read']],
            openapi: new Model\Operation(
                parameters: [
                    new Model\Parameter(
                        name: 'forClient',
                        in: 'query',
                        description: self::FOR_CLIENT_PARAMETER_DESCRIPTION,
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 1]
                    ),
                ],
            ),
        ),
        new GetCollection(
            uriTemplate: '/products/export/excel',
            controller: 'App\Controller\ProductExcelController::exportToExcel',
            openapi: new Model\Operation(
                tags: ['Product'],
                responses: [
                    '200' => new Model\Response(
                        description: 'Excel file with products',
                        content: new \ArrayObject(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['schema' => ['type' => 'string', 'format' => 'binary']]])
                    )
                ],
                summary: 'Export all products to Excel',
                description: 'Downloads all products in Excel format'
            ),
            paginationEnabled: false,
            name: 'export_excel'
        ),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product:read', 'product:item', 'media_item:read']],
            denormalizationContext: ['groups' => ['product:write', 'media_item:write']]
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product:read', 'product:item', 'media_item:read']],
            denormalizationContext: ['groups' => ['product:write', 'media_item:write']]
        ),
        new Delete(security: "is_granted('ROLE_ADMIN')")
    ],
    normalizationContext: ['groups' => ['product:read', 'media_item:read']],
    denormalizationContext: ['groups' => ['product:write', 'media_item:write']]
)]
#[ApiFilter(OrderFilter::class, properties: ['id', 'name', 'createdAt', 'partNo', 'shortDescription', 'qty', 'qtyStep', 'price', 'inStock'])]
#[ApiFilter(SearchFilter::class, properties: [
    'id' => 'exact',
    'slug' => 'exact',
    'name' => 'partial',
    'partNo' => 'partial',
    'shortDescription' => 'partial',
    'productGroupId' => 'exact',
])]
#[ApiFilter(PropertyFilter::class)]
#[ApiFilter(BooleanFilter::class, properties: ['inStock'])]
#[ApiFilter(ProductSearchFilter::class)]
class Product
{
    /**
     * `?forClient=<id>` on product reads, see App\Service\PricingClientResolver.
     */
    private const FOR_CLIENT_PARAMETER_DESCRIPTION = 'Price the parts as this client sees them (its discounts and markups), '
        . 'e.g. a client agent shopping on behalf of a managed client. Admins may name any client, client agents only '
        . 'clients their company manages (otherwise 403); unknown id: 404. Default: the caller\'s own company.';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['product:read', 'product:list', 'order_item:read', 'order:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['product:read', 'product:write', 'order_item:read', 'order:read'])]
    private ?string $name = null;

    #[ORM\Column(length: 255)]
    #[Gedmo\Slug(fields: ["name"])]
    #[Groups(['product:read'])]
    private ?string $slug = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['product:read', 'product:write', 'order_item:read', 'order:read'])]
    private ?string $partNo = null;

    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['product:read', 'product:write', 'order_item:read'])]
    private ?string $shortDescription = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $unit = null;

    #[ORM\Column(type: "float")]
    #[Assert\NotNull]
    #[Assert\PositiveOrZero]
    #[Cents]
    #[Groups(['product:read', 'product:write', 'order_item:read', 'order:read'])]
    private ?float $price = 0;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['product:read', 'product:write', 'order_item:read', 'order:read'])]
    private ?string $weight = null;

    // Customs data for DHL Express exports outside the EU (commercial invoice line)
    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Regex(pattern: '/^[0-9]{6,10}$/', message: 'HS code is 6-10 digits, without dots or spaces.')]
    #[Groups(['product:read', 'product:write'])]
    private ?string $hsCode = null;

    /** ISO 3166-1 alpha-2 country of manufacture, e.g. AT. */
    #[ORM\Column(length: 2, nullable: true)]
    #[Assert\Regex(pattern: '/^[A-Z]{2}$/', message: 'Country of origin is a 2-letter ISO code, e.g. AT.')]
    #[Groups(['product:read', 'product:write'])]
    private ?string $countryOfOrigin = null;

    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $technicalDescription = null;

    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['product:item', 'product:write'])]
    private ?string $machineText = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $statistic = null;

    #[ORM\Column(name: 'is_active', type: 'boolean', options: ['default' => true])]
    #[Groups(['product:read', 'product:write'])]
    #[SerializedName('isActive')]
    private bool $isActive = true;

    /**
     * Availability flag ("parts in stock" for integrations). There is no stock
     * data (the legacy shop has the schema but never used it), so this defaults
     * to true and is maintained by hand until an ERP feed owns it.
     */
    #[ORM\Column(name: 'in_stock', type: 'boolean', options: ['default' => true])]
    #[Groups(['product:read', 'product:write'])]
    #[SerializedName('inStock')]
    private bool $inStock = true;

    /**
     * Not persisted. Absolute URL of this part in the webshop, filled by
     * DeepLinkListener (postLoad/postPersist) from CLIENT_APP_URL.
     */
    #[ApiProperty(writable: false, description: 'Absolute link that opens this part in the RECO webshop (the webshop asks for a login if needed).', example: 'https://webshop.example.com/customer/shop/products/112357')]
    #[Groups(['product:read'])]
    private ?string $deepLink = null;

    #[ORM\Column(name: 'product_type', length: 10, nullable: true)]
    #[Assert\Length(max: 10)]
    #[Assert\Choice(choices: ['VT', 'ET'], message: 'Product type must be VT or ET.')]
    #[Groups(['product:read', 'product:write'])]
    private ?string $productType = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Assert\Range(min: 0, max: 2147483647)]
    #[Groups(['product:read', 'product:write'])]
    private ?int $qty = null;

    #[ORM\Column(name: 'qty_step', type: 'integer', nullable: true)]
    #[Assert\Range(min: 0, max: 2147483647)]
    #[Groups(['product:read', 'product:write'])]
    private ?int $qtyStep = null;

    #[ORM\Column(name: 'quote_item_limit', type: 'integer', nullable: true)]
    #[Assert\Range(min: 0, max: 2147483647)]
    #[Groups(['product:read', 'product:write'])]
    private ?int $quoteItemLimit = null;

    #[ORM\Column(name: 'fixed_qty', type: 'integer', nullable: true)]
    #[Assert\Range(min: 0, max: 2147483647)]
    #[Groups(['product:read', 'product:write'])]
    private ?int $fixedQty = null;

    #[ORM\Column(name: 'product_group_id', type: 'integer', nullable: true)]
    #[Groups(['product:read', 'product:write'])]
    private ?int $productGroupId = null;

    #[ORM\Column(name: 'catalog_code', length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $catalogCode = null;

    /**
     * More words the shop search looks in (ProductSearchFilter): the old shop's
     * English meta description, which it searched too. Filled by the import only;
     * not part of the API (no serialization group).
     */
    #[ORM\Column(name: 'search_text', type: 'text', nullable: true)]
    private ?string $searchText = null;

    #[ORM\Column(length: 10, nullable: true, options: ['default' => 'EUR'])]
    #[Assert\Length(max: 10)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $currency = 'EUR';

    #[ORM\ManyToOne(targetEntity: MediaItem::class, cascade: ['persist'], inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['product:read', 'product:write'])]
    #[ApiProperty(writableLink: true)]
    private ?MediaItem $featuredImage = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['product:read'])]
    private ?DateTimeInterface $createdAt;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['product:read'])]
    private ?DateTimeInterface $updatedAt;

    /**
     * @var Collection<int, MediaItem>
     */
    #[ORM\OneToMany(targetEntity: MediaItem::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    // product:item (not product:read) so this collection is serialized only on the single-item
    // GET and write responses. The list GetCollection uses product:read and must stay light
    // (the shop grid renders the scalar `image` field and lazy-loads detail on click).
    #[Groups(['product:item', 'product:write'])]
    #[ApiProperty(writableLink: true)]
    private Collection $imageGallery;

    /**
     * @var Collection<int, MediaItem>
     */
    #[ORM\OneToMany(targetEntity: MediaItem::class, mappedBy: 'productDocument', cascade: ['persist', 'remove'], orphanRemoval: true)]
    // product:item (not product:read): serialized only on single-item GET / write responses,
    // kept out of the list payload. See imageGallery above.
    #[Groups(['product:item', 'product:write'])]
    #[ApiProperty(writableLink: true)]
    private Collection $documents;

    /**
     * @var Collection<int, ClientProductPrice>
     */
    #[ORM\OneToMany(targetEntity: ClientProductPrice::class, mappedBy: 'product', cascade: ['remove'], orphanRemoval: true)]
    private Collection $clientProductPrices;

    public function __construct()
    {
        $this->imageGallery = new ArrayCollection();
        $this->documents = new ArrayCollection();
        $this->clientProductPrices = new ArrayCollection();
    }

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

    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;
        return $this;
    }

    public function getPartNo(): ?string
    {
        return $this->partNo;
    }

    public function setPartNo(?string $partNo): static
    {
        $this->partNo = $partNo;
        return $this;
    }

    public function getShortDescription(): ?string
    {
        return $this->shortDescription;
    }

    public function setShortDescription(?string $shortDescription): static
    {
        $this->shortDescription = $shortDescription;
        return $this;
    }

    public function getUnit(): ?string
    {
        return $this->unit;
    }

    public function setUnit(?string $unit): static
    {
        $this->unit = $unit;
        return $this;
    }

    public function getPrice(): ?float
    {
        return $this->price;
    }

    public function setPrice(float $price): static
    {
        $this->price = $price;
        return $this;
    }

    public function getWeight(): ?string
    {
        return $this->weight;
    }

    public function setWeight(?string $weight): static
    {
        $this->weight = $weight;
        return $this;
    }

    /**
     * Weight in kg as a number. The column is free text from the legacy import
     * (e.g. "0.5", "1,2"); unit-less values are treated as kg.
     */
    public function getWeightKg(): ?float
    {
        if ($this->weight === null || trim($this->weight) === '') {
            return null;
        }
        $normalized = str_replace(',', '.', preg_replace('/[^0-9.,]/', '', $this->weight));

        return is_numeric($normalized) && (float) $normalized > 0 ? (float) $normalized : null;
    }

    public function getHsCode(): ?string
    {
        return $this->hsCode;
    }

    public function setHsCode(?string $hsCode): static
    {
        $hsCode = $hsCode !== null ? preg_replace('/[^0-9]/', '', $hsCode) : null;
        $this->hsCode = $hsCode !== '' ? $hsCode : null;
        return $this;
    }

    public function getCountryOfOrigin(): ?string
    {
        return $this->countryOfOrigin;
    }

    public function setCountryOfOrigin(?string $countryOfOrigin): static
    {
        $countryOfOrigin = $countryOfOrigin !== null ? strtoupper(trim($countryOfOrigin)) : null;
        $this->countryOfOrigin = $countryOfOrigin !== '' ? $countryOfOrigin : null;
        return $this;
    }

    public function getTechnicalDescription(): ?string
    {
        return $this->technicalDescription;
    }

    public function setTechnicalDescription(?string $technicalDescription): static
    {
        $this->technicalDescription = $technicalDescription;
        return $this;
    }

    public function getMachineText(): ?string
    {
        return $this->machineText;
    }

    public function setMachineText(?string $machineText): static
    {
        $this->machineText = $machineText;

        return $this;
    }

    public function getStatistic(): ?string
    {
        return $this->statistic;
    }

    public function setStatistic(?string $statistic): static
    {
        $this->statistic = $statistic;

        return $this;
    }

    public function getFeaturedImage(): ?MediaItem
    {
        return $this->featuredImage;
    }

    public function setFeaturedImage(?MediaItem $featuredImage): static
    {
        $this->featuredImage = $featuredImage;
        return $this;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function getInStock(): bool
    {
        return $this->inStock;
    }

    public function setInStock(bool $inStock): static
    {
        $this->inStock = $inStock;

        return $this;
    }

    public function getDeepLink(): ?string
    {
        return $this->deepLink;
    }

    public function setDeepLink(?string $deepLink): static
    {
        $this->deepLink = $deepLink;

        return $this;
    }

    public function getProductType(): ?string
    {
        return $this->productType;
    }

    public function setProductType(?string $productType): static
    {
        $this->productType = $productType;
        return $this;
    }


    public function getQty(): ?int
    {
        return $this->qty;
    }

    public function setQty(?int $qty): static
    {
        $this->qty = $qty;
        return $this;
    }

    public function getQtyStep(): ?int
    {
        return $this->qtyStep;
    }

    public function setQtyStep(?int $qtyStep): static
    {
        $this->qtyStep = $qtyStep;
        return $this;
    }

    public function getQuoteItemLimit(): ?int
    {
        return $this->quoteItemLimit;
    }

    public function setQuoteItemLimit(?int $quoteItemLimit): static
    {
        $this->quoteItemLimit = $quoteItemLimit;
        return $this;
    }

    public function getFixedQty(): ?int
    {
        return $this->fixedQty;
    }

    public function setFixedQty(?int $fixedQty): static
    {
        $this->fixedQty = $fixedQty;
        return $this;
    }

    public function getProductGroupId(): ?int
    {
        return $this->productGroupId;
    }

    public function setProductGroupId(?int $productGroupId): static
    {
        $this->productGroupId = $productGroupId;
        return $this;
    }

    public function getCatalogCode(): ?string
    {
        return $this->catalogCode;
    }

    public function setCatalogCode(?string $catalogCode): static
    {
        $this->catalogCode = $catalogCode;
        return $this;
    }

    public function getSearchText(): ?string
    {
        return $this->searchText;
    }

    public function setSearchText(?string $searchText): static
    {
        $this->searchText = $searchText;

        return $this;
    }


    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(?string $currency): static
    {
        $this->currency = $currency;
        return $this;
    }


    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeInterface $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeInterface $updatedAt): static
    {
        $this->updatedAt = $updatedAt;
        return $this;
    }

    /**
     * @return Collection<int, MediaItem>
     */
    public function getImageGallery(): Collection
    {
        return $this->imageGallery;
    }

    public function addImageGallery(MediaItem $imageGallery): static
    {
        if (!$this->imageGallery->contains($imageGallery)) {
            $this->imageGallery->add($imageGallery);
            $imageGallery->setProduct($this);
        }

        return $this;
    }

    public function removeImageGallery(MediaItem $imageGallery): static
    {
        if ($this->imageGallery->removeElement($imageGallery)) {
            // set the owning side to null (unless already changed)
            if ($imageGallery->getProduct() === $this) {
                $imageGallery->setProduct(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, MediaItem>
     */
    public function getDocuments(): Collection
    {
        return $this->documents;
    }

    public function addDocument(MediaItem $document): static
    {
        if (!$this->documents->contains($document)) {
            $this->documents->add($document);
            $document->setProductDocument($this);
        }

        return $this;
    }

    public function removeDocument(MediaItem $document): static
    {
        if ($this->documents->removeElement($document)) {
            // set the owning side to null (unless already changed)
            if ($document->getProductDocument() === $this) {
                $document->setProductDocument(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, ClientProductPrice>
     */
    public function getClientProductPrices(): Collection
    {
        return $this->clientProductPrices;
    }

    public function addClientProductPrice(ClientProductPrice $clientProductPrice): static
    {
        if (!$this->clientProductPrices->contains($clientProductPrice)) {
            $this->clientProductPrices->add($clientProductPrice);
            $clientProductPrice->setProduct($this);
        }

        return $this;
    }

    public function removeClientProductPrice(ClientProductPrice $clientProductPrice): static
    {
        if ($this->clientProductPrices->removeElement($clientProductPrice)) {
            if ($clientProductPrice->getProduct() === $this) {
                $clientProductPrice->setProduct(null);
            }
        }

        return $this;
    }
}
