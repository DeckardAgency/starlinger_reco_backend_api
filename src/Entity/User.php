<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Filter\NoClientFilter;
use App\Filter\NoRoleFilter;
use App\Filter\UserSearchFilter;
use App\Repository\UserRepository;
use App\State\Processor\UserDeleteProcessor;
use App\State\Processor\UserPasswordHasher;
use App\Validator\ActiveUserLimit;
use App\Validator\UniqueLoginIdentifier;
use App\Validator\PasswordPolicy;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use App\Security\Roles;

#[ApiResource(
    operations: [
        // The user list is for those who manage users: Starlinger admins, and client
        // admins for their own company (ClientOwnershipExtension scopes it). Everybody
        // else reads only their own record (GET /users/{own id}, or /api/me).
        new GetCollection(security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CLIENT_ADMIN')"),
        new Post(
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CLIENT_ADMIN')",
            validationContext: ['groups' => ['Default', 'user:create']],
            processor: UserPasswordHasher::class
        ),
        new Get(security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CLIENT_ADMIN') or object == user"),
        new Patch(
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CLIENT_ADMIN') or object == user",
            processor: UserPasswordHasher::class
        ),
        // A client admin reaches every account of its company, but never one that holds
        // ROLE_ADMIN (an administrator attached to the company): only admins delete those.
        new Delete(
            security: "is_granted('ROLE_ADMIN') or (is_granted('ROLE_CLIENT_ADMIN') and 'ROLE_ADMIN' not in object.getRoles())",
            processor: UserDeleteProcessor::class
        ),
    ],
    normalizationContext: ['groups' => ['user:read']],
    denormalizationContext: ['groups' => ['user:create', 'user:update']],
)]
#[ApiFilter(SearchFilter::class, properties: ['email' => 'exact', 'client.code' => 'exact', 'client.id' => 'exact', 'roles' => 'partial'])]
#[ApiFilter(OrderFilter::class, properties: ['id', 'email', 'firstName', 'lastName', 'username'])]
#[ApiFilter(NoClientFilter::class)]
#[ApiFilter(NoRoleFilter::class)]
#[ApiFilter(UserSearchFilter::class)]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[UniqueEntity('email')]
#[UniqueEntity('username', message: 'This username is already taken.')]
#[UniqueLoginIdentifier]
#[ActiveUserLimit]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['user:read', 'order:read', 'client:read:details'])]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\Length(max: 180)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Groups(['user:read', 'user:create', 'user:update', 'order:read', 'client:read:details'])]
    private ?string $email = null;

    // Unique because it doubles as a login identifier (see UserRepository::loadUserByIdentifier)
    #[ORM\Column(length: 180, nullable: true, unique: true)]
    #[Assert\Length(max: 180)]
    #[Groups(['user:read', 'user:create', 'user:update'])]
    private ?string $username = null;

    #[ORM\Column]
    #[Assert\Choice(choices: Roles::ASSIGNABLE, multiple: true, multipleMessage: 'Unknown role.')]
    #[Groups(['user:read', 'user:create', 'user:update'])]
    private array $roles = [];

    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private ?string $password = null;

    /**
     * @var string|null The plain password - not stored in a database
     */
    // Required on create for every account that logs in. A finance-only account never
    // logs in: it is created without one and gets a random password (UserPasswordHasher).
    #[Assert\When(expression: 'this.mayLogIn()', constraints: [new Assert\NotBlank()], groups: ['user:create'])]
    #[PasswordPolicy]
    #[Groups(['user:create', 'user:update'])]
    private ?string $plainPassword = null;

    /**
     * @var string|null Write-only, never stored: the caller's current password. Required
     *                  when a user changes their OWN password (see UserPasswordHasher).
     */
    #[Groups(['user:update'])]
    private ?string $currentPassword = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 2, max: 100)]
    #[Groups(['user:read', 'user:create', 'user:update', 'order:read', 'client:read:details'])]
    private ?string $firstName = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 2, max: 100)]
    #[Groups(['user:read', 'user:create', 'user:update', 'order:read', 'client:read:details'])]
    private ?string $lastName = null;

    /** As written, with spaces and separators (the old shop's go up to 17 characters); 50 like address and warehouse phones. */
    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['user:read', 'user:create', 'user:update'])]
    private ?string $phoneNumber = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['user:read', 'user:create', 'user:update'])]
    private ?string $address = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['user:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['user:read'])]
    private ?\DateTimeInterface $updatedAt = null;

    /**
     * @var Collection<int, Order>
     */
    #[ORM\OneToMany(targetEntity: Order::class, mappedBy: 'user', orphanRemoval: false)]
    private Collection $orders;

    #[ORM\ManyToOne(targetEntity: Client::class, inversedBy: 'users')]
    #[Groups(['user:read', 'user:create', 'user:update', 'order:read'])]
    private ?Client $client = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    #[Groups(['user:read', 'user:create', 'user:update'])]
    private bool $isActive = true;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $failedLoginAttempts = 0;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $lockedUntil = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $lastFailedLoginAt = null;

    /**
     * The last successful login with a password (a token refresh does not count).
     * Written by AuthenticationSubscriber; for the access review of unused accounts.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    #[Groups(['user:read'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    private ?\DateTimeInterface $lastLoginAt = null;

    public function __construct()
    {
        $this->orders = new ArrayCollection();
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

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): static
    {
        // Empty string would collide under the unique index; store NULL instead
        $this->username = ($username !== null && trim($username) !== '') ? trim($username) : null;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /** Whether this account may log in at all (Roles::mayLogIn); finance-only accounts may not. */
    public function mayLogIn(): bool
    {
        return Roles::mayLogIn($this->getRoles());
    }

    /**
     * A user needs at least one functional role (see Roles::FUNCTIONAL): with ROLE_USER
     * alone the account can do nothing (it cannot even log in). Rejecting such an
     * account at write time covers every entry point (admin API, client admins,
     * invitations).
     */
    #[Assert\Callback]
    public function validateFunctionalRole(ExecutionContextInterface $context): void
    {
        if (!Roles::hasFunctional($this->roles)) {
            $context->buildViolation('The user needs a role (Client, Client Admin, Client Agent, Finance or Admin).')
                ->atPath('roles')
                ->addViolation();
        }
    }

    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * @see UserInterface
     */
    public function eraseCredentials(): void
    {
        // If you store any temporary, sensitive data on the user, clear it here
        $this->plainPassword = null;
        $this->currentPassword = null;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): self
    {
        $this->plainPassword = $plainPassword;

        return $this;
    }

    public function getCurrentPassword(): ?string
    {
        return $this->currentPassword;
    }

    public function setCurrentPassword(?string $currentPassword): self
    {
        $this->currentPassword = $currentPassword;

        return $this;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function getFullName(): string
    {
        return $this->firstName . ' ' . $this->lastName;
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

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): static
    {
        $this->address = $address;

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
     * @return Collection<int, Order>
     */
    public function getOrders(): Collection
    {
        return $this->orders;
    }

    public function addOrder(Order $order): static
    {
        if (!$this->orders->contains($order)) {
            $this->orders->add($order);
            $order->setUser($this);
        }

        return $this;
    }

    public function removeOrder(Order $order): static
    {
        if ($this->orders->removeElement($order)) {
            // set the owning side to null (unless already changed)
            if ($order->getUser() === $this) {
                $order->setUser(null);
            }
        }

        return $this;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(?Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    /**
     * Check if the user has a client
     */
    public function hasClient(): bool
    {
        return $this->client !== null;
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

    public function getFailedLoginAttempts(): int
    {
        return $this->failedLoginAttempts;
    }

    public function setFailedLoginAttempts(int $failedLoginAttempts): static
    {
        $this->failedLoginAttempts = $failedLoginAttempts;
        return $this;
    }

    public function incrementFailedLoginAttempts(): static
    {
        $this->failedLoginAttempts++;
        $this->lastFailedLoginAt = new \DateTime();
        return $this;
    }

    public function resetFailedLoginAttempts(): static
    {
        $this->failedLoginAttempts = 0;
        $this->lastFailedLoginAt = null;
        $this->lockedUntil = null;
        return $this;
    }

    public function getLockedUntil(): ?\DateTimeInterface
    {
        return $this->lockedUntil;
    }

    public function setLockedUntil(?\DateTimeInterface $lockedUntil): static
    {
        $this->lockedUntil = $lockedUntil;
        return $this;
    }

    public function getLastFailedLoginAt(): ?\DateTimeInterface
    {
        return $this->lastFailedLoginAt;
    }

    public function getLastLoginAt(): ?\DateTimeInterface
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(?\DateTimeInterface $lastLoginAt): static
    {
        $this->lastLoginAt = $lastLoginAt;

        return $this;
    }

    public function setLastFailedLoginAt(?\DateTimeInterface $lastFailedLoginAt): static
    {
        $this->lastFailedLoginAt = $lastFailedLoginAt;
        return $this;
    }

    /**
     * Check if the user account is currently locked
     */
    public function isLocked(): bool
    {
        return $this->lockedUntil !== null && $this->lockedUntil > new \DateTime();
    }

    /**
     * Lock the account for a specified duration
     */
    public function lockAccount(int $minutes = 30): static
    {
        $this->lockedUntil = new \DateTime(sprintf('+%d minutes', $minutes));
        return $this;
    }

    /**
     * Get remaining lock time in minutes (returns 0 if not locked)
     */
    public function getRemainingLockMinutes(): int
    {
        if (!$this->isLocked()) {
            return 0;
        }

        $now = new \DateTime();
        $diff = $this->lockedUntil->getTimestamp() - $now->getTimestamp();
        return max(0, (int)ceil($diff / 60));
    }
}
