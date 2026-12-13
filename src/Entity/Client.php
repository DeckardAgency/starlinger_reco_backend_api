<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use App\Filter\ClientSearchFilter;
use App\Filter\MissingDeliveryAddressFilter;
use App\State\Processor\ClientDeleteProcessor;
use App\State\Processor\ClientUsersProcessor;
use Doctrine\ORM\Mapping as ORM;
use App\Repository\ClientRepository;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

#[ApiResource(
    operations: [
        new GetCollection(
            normalizationContext: ['groups' => ['client:read']]
        ),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['client:read']],
            denormalizationContext: ['groups' => ['client:write']],
            validationContext: ['groups' => ['Default', 'client:create']]
        ),
        new Get(
            security: "is_granted('ROLE_ADMIN') or object == user.getClient()",
            normalizationContext: ['groups' => ['client:read', 'client:read:details']]
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['client:read']],
            denormalizationContext: ['groups' => ['client:write']],
            processor: ClientUsersProcessor::class
        ),
        new Delete(security: "is_granted('ROLE_ADMIN')", processor: ClientDeleteProcessor::class)
    ],
    normalizationContext: ['groups' => ['client:read']],
    denormalizationContext: ['groups' => ['client:write']]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'name' => 'partial',
    'code' => 'partial',
    'email' => 'partial'
])]
#[ApiFilter(BooleanFilter::class, properties: ['isArchived', 'isActive', 'isClientAgent'])]
#[ApiFilter(OrderFilter::class, properties: ['id', 'name', 'code', 'vatNumber', 'email', 'isActive', 'purchaseLimit', 'amountSpent'])]
#[ApiFilter(ClientSearchFilter::class)]
#[ApiFilter(MissingDeliveryAddressFilter::class)]
#[ORM\Entity(repositoryClass: ClientRepository::class)]
#[UniqueEntity('code', message: 'This client code is already used.')]
#[ORM\Table]
#[ORM\Index(name: "idx_client_code", columns: ["code"])]
#[ORM\Index(name: "idx_client_name", columns: ["name"])]
#[ORM\Index(name: "idx_client_email", columns: ["email"])]
class Client
{
    public const MAX_ORDER_CONFIRMATION_COPIES = 10;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['client:read', 'user:read', 'order:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\Length(max: 255)]
    #[Assert\NotBlank]
    #[Groups(['client:read', 'client:write', 'user:read', 'order:read'])]
    private ?string $name = null;

    /**
     * The abas customer number. A new company needs one; companies imported from the old
     * shop without one keep it empty (NULL, never invented), and the ERP handoff refuses
     * their orders (ErpOrderPayloadBuilder).
     */
    #[ORM\Column(length: 50, unique: true, nullable: true)]
    #[Assert\NotBlank(groups: ['client:create'])]
    #[Assert\Length(min: 2, max: 50)]
    #[Groups(['client:read', 'client:write', 'user:read', 'order:read'])]
    private ?string $code = null;

    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $description = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $address = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $phoneNumber = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Assert\Email]
    #[Groups(['client:read', 'client:write'])]
    private ?string $email = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $vatNumber = null;

    #[ORM\Column(type: "decimal", precision: 12, scale: 2, nullable: true)]
    #[Assert\Sequentially([
        new Assert\Type(type: 'numeric', message: 'This value should be a number.'),
        new Assert\PositiveOrZero(),
        new Assert\LessThan(10000000000),
    ])]
    #[Groups(['client:read', 'client:write'])]
    private ?string $purchaseLimit = null;

    #[ORM\Column(type: "decimal", precision: 12, scale: 2, nullable: true)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $amountSpent = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $otherPhone = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Assert\Email]
    #[Groups(['client:read', 'client:write'])]
    private ?string $otherEmail = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $fax = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['client:read', 'client:write'])]
    private ?string $web = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['client:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['client:read'])]
    private ?\DateTimeInterface $updatedAt = null;

    /**
     * The company's users, in the company record only for those who manage users
     * (Starlinger admins, the company's client admins), like GET /users.
     *
     * @var Collection<int, User>
     */
    #[ORM\OneToMany(targetEntity: User::class, mappedBy: 'client')]
    #[Groups(['client:read:details'])]
    #[ApiProperty(readableLink: true, writableLink: false, security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CLIENT_ADMIN')")]
    private Collection $users;

    /**
     * @var Collection<int, ClientProductPrice>
     */
    #[ORM\OneToMany(targetEntity: ClientProductPrice::class, mappedBy: 'client', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups(['client:read:details', 'client:write'])]
    private Collection $productPrices;

    /**
     * Maximum number of active users allowed for this client
     * Null means unlimited active users
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['client:read', 'client:write', 'user:read'])]
    #[Assert\PositiveOrZero]
    private ?int $maxActiveUsers = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    #[Groups(['client:read', 'client:write', 'user:read', 'order:read'])]
    private bool $isActive = true;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['client:read', 'client:write', 'user:read', 'order:read'])]
    private bool $isArchived = false;

    /**
     * @var Collection<int, Address>
     */
    #[ORM\OneToMany(targetEntity: Address::class, mappedBy: 'client', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups(['client:read:details'])]
    #[ApiProperty(readableLink: true, writableLink: true)]
    private Collection $addresses;

    /**
     * Whether this client acts as an agent that can place orders on behalf of other clients
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['client:read', 'client:write', 'user:read'])]
    private bool $isClientAgent = false;

    /**
     * Pays no VAT (the old shop's tax type "PDV0", 0 %): orders for this company carry
     * 0 % on every line and on the delivery charge (Vat). Set by administrators only
     * (Post and Patch are admin operations).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['client:read', 'client:write'])]
    #[SerializedName('vatExempt')]
    private bool $vatExempt = false;

    /**
     * Addresses in CC of every order confirmation of this company (the old shop: its
     * contacts flagged "order confirmation CC"). Status e-mails go to the person who
     * ordered only. Other people's addresses, so administrators only: the property
     * security keeps them out of what the company's own users, client agents
     * (ManagedClientsController) and the webshop get, and ignores them on their writes.
     *
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    #[Groups(['client:read', 'client:write'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    #[Assert\Count(max: self::MAX_ORDER_CONFIRMATION_COPIES, maxMessage: 'At most {{ limit }} addresses.')]
    #[Assert\All([
        new Assert\Type('string'),
        new Assert\NotBlank(),
        new Assert\Length(max: 255),
        new Assert\Email(message: 'This value is not a valid email address: {{ value }}'),
    ])]
    #[SerializedName('orderConfirmationCc')]
    private array $orderConfirmationCc = [];

    /**
     * Addresses in BCC of every order confirmation of this company, not visible to the
     * customer (the old shop: the contacts' support person). Administrators only, as
     * orderConfirmationCc. The office copy (ORDER_CONFIRMATION_BCC) comes on top.
     *
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    #[Groups(['client:read', 'client:write'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    #[Assert\Count(max: self::MAX_ORDER_CONFIRMATION_COPIES, maxMessage: 'At most {{ limit }} addresses.')]
    #[Assert\All([
        new Assert\Type('string'),
        new Assert\NotBlank(),
        new Assert\Length(max: 255),
        new Assert\Email(message: 'This value is not a valid email address: {{ value }}'),
    ])]
    #[SerializedName('orderConfirmationBcc')]
    private array $orderConfirmationBcc = [];

    /**
     * Clients managed by this agent company (only relevant when isClientAgent = true)
     * @var Collection<int, Client>
     */
    #[ORM\ManyToMany(targetEntity: Client::class, inversedBy: 'managedByAgents')]
    #[ORM\JoinTable(name: 'client_agent_managed_clients',
        joinColumns: [new ORM\JoinColumn(name: 'agent_client_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'managed_client_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    )]
    #[Groups(['client:read:details', 'client:write'])]
    #[ApiProperty(readableLink: false, writableLink: false)]
    private Collection $managedClients;

    /**
     * Agent companies that manage this client (inverse side)
     * @var Collection<int, Client>
     */
    #[ORM\ManyToMany(targetEntity: Client::class, mappedBy: 'managedClients')]
    private Collection $managedByAgents;

    public function __construct()
    {
        $this->users = new ArrayCollection();
        $this->productPrices = new ArrayCollection();
        $this->addresses = new ArrayCollection();
        $this->managedClients = new ArrayCollection();
        $this->managedByAgents = new ArrayCollection();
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

    public function getCode(): ?string
    {
        return $this->code;
    }

    /** Empty means "no abas number": stored as NULL (the unique index allows many NULLs, not many ''). */
    public function setCode(?string $code): static
    {
        $this->code = $code === null || trim($code) === '' ? null : $code;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): static
    {
        $this->address = $address;
        return $this;
    }

    public function getPhoneNumber(): ?string
    {
        return $this->phoneNumber;
    }

    public function setPhoneNumber(?string $phoneNumber): static
    {
        $this->phoneNumber = $phoneNumber;
        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;
        return $this;
    }

    public function getVatNumber(): ?string
    {
        return $this->vatNumber;
    }

    public function setVatNumber(?string $vatNumber): static
    {
        $this->vatNumber = $vatNumber;
        return $this;
    }

    public function getPurchaseLimit(): ?string
    {
        return $this->purchaseLimit;
    }

    public function setPurchaseLimit(?string $purchaseLimit): static
    {
        $this->purchaseLimit = $purchaseLimit;
        return $this;
    }

    public function getAmountSpent(): ?string
    {
        return $this->amountSpent;
    }

    public function setAmountSpent(?string $amountSpent): static
    {
        $this->amountSpent = $amountSpent;
        return $this;
    }

    public function getOtherPhone(): ?string
    {
        return $this->otherPhone;
    }

    public function setOtherPhone(?string $otherPhone): static
    {
        $this->otherPhone = $otherPhone;
        return $this;
    }

    public function getOtherEmail(): ?string
    {
        return $this->otherEmail;
    }

    public function setOtherEmail(?string $otherEmail): static
    {
        $this->otherEmail = $otherEmail;
        return $this;
    }

    public function getFax(): ?string
    {
        return $this->fax;
    }

    public function setFax(?string $fax): static
    {
        $this->fax = $fax;
        return $this;
    }

    public function getWeb(): ?string
    {
        return $this->web;
    }

    public function setWeb(?string $web): static
    {
        $this->web = $web;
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

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function addUser(User $user): static
    {
        if (!$this->users->contains($user)) {
            $this->users->add($user);
            $user->setClient($this);
        }
        return $this;
    }

    public function removeUser(User $user): static
    {
        if ($this->users->removeElement($user)) {
            if ($user->getClient() === $this) {
                $user->setClient(null);
            }
        }
        return $this;
    }

    /**
     * @return Collection<int, ClientProductPrice>
     */
    public function getProductPrices(): Collection
    {
        return $this->productPrices;
    }

    public function addProductPrice(ClientProductPrice $productPrice): static
    {
        if (!$this->productPrices->contains($productPrice)) {
            $this->productPrices->add($productPrice);
            $productPrice->setClient($this);
        }
        return $this;
    }

    public function removeProductPrice(ClientProductPrice $productPrice): static
    {
        if ($this->productPrices->removeElement($productPrice)) {
            if ($productPrice->getClient() === $this) {
                $productPrice->setClient(null);
            }
        }
        return $this;
    }

    public function getProductPrice(Product $product): ?ClientProductPrice
    {
        foreach ($this->productPrices as $productPrice) {
            if ($productPrice->getProduct()->getId() === $product->getId()) {
                return $productPrice;
            }
        }
        return null;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        // If setting to active, ensure it's not archived
        if ($isActive && $this->isArchived) {
            $this->isArchived = false;
        }

        return $this;
    }

    public function getIsArchived(): bool
    {
        return $this->isArchived;
    }

    /**
     * Whether the company is switched on: active and not archived. A switched-off
     * company locks out its users (UserChecker), cannot be ordered for by an agent
     * (ClientAgentAuthorization) and takes no new users through an invitation.
     * Starlinger administrators are not affected.
     */
    public function allowsAccess(): bool
    {
        return $this->isActive && !$this->isArchived;
    }

    public function setIsArchived(bool $isArchived): static
    {
        $this->isArchived = $isArchived;

        // If setting to archived, ensure it's not active
        if ($isArchived && $this->isActive) {
            $this->isActive = false;
        }

        return $this;
    }

    public function getMaxActiveUsers(): ?int
    {
        return $this->maxActiveUsers;
    }

    public function setMaxActiveUsers(?int $maxActiveUsers): static
    {
        $this->maxActiveUsers = $maxActiveUsers;
        return $this;
    }

    /**
     * Count the number of currently active users for this client
     */
    public function countActiveUsers(): int
    {
        return $this->users->filter(fn(User $user) => $user->getIsActive())->count();
    }

    /**
     * Check if the client can have more active users
     */
    public function canAddActiveUser(): bool
    {
        if ($this->maxActiveUsers === null) {
            return true;
        }

        return $this->countActiveUsers() < $this->maxActiveUsers;
    }

    /**
     * @return Collection<int, Address>
     */
    public function getAddresses(): Collection
    {
        return $this->addresses;
    }

    /**
     * True when at least one active delivery address exists. Checkout needs a shipping
     * address, so users of a client without one cannot place orders. Both frontends
     * show this flag (admin client list and detail, webshop banner).
     */
    #[Groups(['client:read', 'client:read:details'])]
    #[SerializedName('hasActiveDeliveryAddress')]
    public function getHasActiveDeliveryAddress(): bool
    {
        foreach ($this->addresses as $address) {
            if ($address->getIsActive() && $address->getIsDelivery()) {
                return true;
            }
        }

        return false;
    }

    public function addAddress(Address $address): static
    {
        if (!$this->addresses->contains($address)) {
            $this->addresses->add($address);
            $address->setClient($this);
        }
        return $this;
    }

    public function removeAddress(Address $address): static
    {
        if ($this->addresses->removeElement($address)) {
            if ($address->getClient() === $this) {
                $address->setClient(null);
            }
        }
        return $this;
    }

    public function getIsClientAgent(): bool
    {
        return $this->isClientAgent;
    }

    public function getVatExempt(): bool
    {
        return $this->vatExempt;
    }

    public function setVatExempt(bool $vatExempt): static
    {
        $this->vatExempt = $vatExempt;

        return $this;
    }

    /** @return list<string> */
    public function getOrderConfirmationCc(): array
    {
        return $this->orderConfirmationCc;
    }

    /** @param array<mixed> $addresses trimmed, empty entries and duplicates (case-insensitive) dropped, case kept */
    public function setOrderConfirmationCc(array $addresses): static
    {
        $this->orderConfirmationCc = self::normalizeAddressList($addresses);

        return $this;
    }

    /** @return list<string> */
    public function getOrderConfirmationBcc(): array
    {
        return $this->orderConfirmationBcc;
    }

    /** @param array<mixed> $addresses as setOrderConfirmationCc */
    public function setOrderConfirmationBcc(array $addresses): static
    {
        $this->orderConfirmationBcc = self::normalizeAddressList($addresses);

        return $this;
    }

    /**
     * Trimmed, without empty entries, each address once (compared case-insensitively,
     * the first spelling kept). Anything that is no string is kept as it is, so the
     * validation rejects it instead of it disappearing.
     *
     * @param array<mixed> $addresses
     * @return list<mixed>
     */
    private static function normalizeAddressList(array $addresses): array
    {
        $list = [];
        $seen = [];
        foreach ($addresses as $address) {
            if (!is_string($address)) {
                $list[] = $address;
                continue;
            }
            $address = trim($address);
            $key = mb_strtolower($address);
            if ($address === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $list[] = $address;
        }

        return $list;
    }

    public function setIsClientAgent(bool $isClientAgent): static
    {
        $this->isClientAgent = $isClientAgent;
        return $this;
    }

    /**
     * @return Collection<int, Client>
     */
    public function getManagedClients(): Collection
    {
        return $this->managedClients;
    }

    public function addManagedClient(Client $client): static
    {
        if (!$this->managedClients->contains($client)) {
            $this->managedClients->add($client);
        }
        return $this;
    }

    public function removeManagedClient(Client $client): static
    {
        $this->managedClients->removeElement($client);
        return $this;
    }

    /**
     * @return Collection<int, Client>
     */
    public function getManagedByAgents(): Collection
    {
        return $this->managedByAgents;
    }

    #[Groups(['client:read'])]
    public function getManagedClientCount(): int
    {
        return $this->managedClients->count();
    }

    /**
     * Read-only {id, name, code} of every managed client, sorted by name, so the
     * admin can show the list without resolving each IRI. `managedClients` stays
     * the writable IRI list.
     *
     * @return list<array{id: int|null, name: string|null, code: string|null}>
     */
    #[Groups(['client:read:details'])]
    #[SerializedName('managedClientSummaries')]
    public function getManagedClientSummaries(): array
    {
        $clients = $this->managedClients->toArray();
        usort($clients, static fn (Client $a, Client $b): int => strcasecmp((string) $a->getName(), (string) $b->getName()));

        return array_map(
            static fn (Client $c): array => ['id' => $c->getId(), 'name' => $c->getName(), 'code' => $c->getCode()],
            $clients
        );
    }

    public function managesClient(Client $client): bool
    {
        return $this->managedClients->contains($client);
    }
}
