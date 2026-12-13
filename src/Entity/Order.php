<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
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
use ApiPlatform\OpenApi\Model;
use ApiPlatform\OpenApi\Model\Operation;
use App\Filter\ErpAttentionFilter;
use App\Filter\OrderSearchFilter;
use App\Controller\OrderCheckoutController;
use App\Controller\OrderPdfController;
use App\Repository\OrderRepository;
use App\State\OrderDraftProvider;
use App\State\Processor\OrderDraftProcessor;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Table(name: '`order`')]
#[ORM\Index(name: "idx_order_status", columns: ["status"])]
#[ORM\Index(name: "idx_order_created_at", columns: ["created_at"])]
#[ORM\Index(name: "idx_order_user_id", columns: ["user_id"])]
#[ORM\Index(name: "idx_order_number", columns: ["order_number"])]
#[ORM\Index(name: "idx_order_draft_saved", columns: ["is_draft", "last_saved_at"])]
#[ORM\Index(name: "idx_order_shipping_address_id", columns: ["shipping_address_id"])]
#[ORM\Index(name: "idx_order_erp_status", columns: ["erp_status"])]
#[ORM\Index(name: "idx_order_erp_reference", columns: ["erp_reference"])]
#[ORM\Index(name: "idx_order_total_amount", columns: ["total_amount"])]
#[ORM\Index(name: "idx_order_is_archived", columns: ["is_archived"])]
#[ORM\Index(name: "idx_order_checkout_reference", columns: ["checkout_reference"])]
#[ORM\Index(name: "idx_order_user_cart_key", columns: ["user_id", "cart_key"])]
#[ApiResource(
    operations: [
        new Get(normalizationContext: ['groups' => ['order:read', 'order:item', 'order_item:read']]),
        new GetCollection(
            paginationItemsPerPage: 30,
            paginationClientItemsPerPage: true,
            normalizationContext: ['groups' => ['order:read', 'order:collection']]
        ),
        new GetCollection(
            uriTemplate: '/orders/export/excel',
            controller: 'App\Controller\OrderExcelController::exportToExcel',
            openapi: new Model\Operation(
                tags: ['Order'],
                responses: [
                    '200' => new Model\Response(
                        description: 'Downloads all orders and order items in Excel format',
                        content: new \ArrayObject(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['schema' => ['type' => 'string', 'format' => 'binary']]])
                    )
                ],
                summary: 'Export all orders to Excel',
                description: 'Downloads all orders and order items in Excel format'
            ),
            paginationEnabled: false,
        ),
        new Get(
            uriTemplate: '/orders/{id}/export/pdf',
            controller: OrderPdfController::class,
            openapi: new Model\Operation(
                tags: ['Order'],
                responses: [
                    '200' => new Model\Response(
                        description: 'Downloads order details in PDF format',
                        content: new \ArrayObject(['application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']]])
                    )
                ],
                summary: 'Export order to PDF',
                description: 'Downloads a single order with all details in PDF format'
            ),
            read: false,
            name: 'order_export_pdf'
        ),
        new Post(
            security: "is_granted('CAN_SHOP')",
            normalizationContext: ['groups' => ['order:read', 'order:item']],
            denormalizationContext: ['groups' => ['order:write']],
            processor: 'App\State\Processor\OrderPriceProcessor'
        ),
        // Writes on an existing order: the role gate plus tenant ownership
        // (OrderAccessVoter, on top of OrderClientExtension, which already 404s
        // foreign orders). What a non-admin may change is enforced in
        // OrderPriceProcessor::assertCustomerUpdateAllowed (drafts only; past draft
        // only the archive flag). A placed order is never re-priced and its lines are
        // locked, for administrators as well.
        new Patch(
            security: "is_granted('CAN_SHOP') and is_granted('OWN_ORDER', object)",
            normalizationContext: ['groups' => ['order:read', 'order:item']],
            denormalizationContext: ['groups' => ['order:write']],
            processor: 'App\State\Processor\OrderPriceProcessor'
        ),
        // Only drafts can be deleted by non-admins, and only by the user who created
        // the draft (OrderVisibility: drafts are personal): a submitted order is a
        // business record Starlinger is processing (and debited on the purchase limit).
        new Delete(
            security: "is_granted('ROLE_ADMIN') or ((is_granted('ROLE_CLIENT') or is_granted('ROLE_CLIENT_ADMIN')) and is_granted('OWN_ORDER', object) and object.isDraft())"
        ),

        // Multi-client checkout: one order per (managed) client, all-or-nothing.
        // Custom JSON payload (not an Order), so the body is read by the controller
        // and the batch is built/persisted by App\Service\OrderCheckoutService.
        new Post(
            uriTemplate: '/orders/checkout',
            name: 'order_checkout',
            controller: OrderCheckoutController::class,
            security: "is_granted('CAN_SHOP')",
            inputFormats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
            outputFormats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
            read: false,
            deserialize: false,
            validate: false,
            write: false,
            serialize: false,
            openapi: new Model\Operation(
                tags: ['Order'],
                summary: 'Checkout a (mixed-client) cart: one order per client, atomically',
                description: 'Creates ONE order per `groups[]` entry in a single transaction. A client agent groups its cart '
                    . 'per managed client (`onBehalfOfClient`; `null` = the caller\'s own company) and picks that client\'s '
                    . 'delivery address per group. Every order is priced, taxed and checked against the purchase limit of '
                    . 'its client exactly like `POST /orders`; if any group fails (limit exceeded, foreign address, not an '
                    . 'authorised agent) nothing is created. All orders of the call share a `checkoutReference`; order '
                    . 'notifications are sent once the whole batch is committed.',
                requestBody: new Model\RequestBody(
                    description: 'The cart, grouped per client',
                    content: new \ArrayObject([
                        'application/ld+json' => ['schema' => OrderCheckoutController::OPENAPI_REQUEST_SCHEMA],
                        'application/json' => ['schema' => OrderCheckoutController::OPENAPI_REQUEST_SCHEMA],
                    ]),
                    required: true
                ),
                responses: [
                    '201' => new Model\Response(
                        description: 'All orders created',
                        content: new \ArrayObject([
                            'application/json' => ['schema' => OrderCheckoutController::OPENAPI_RESPONSE_SCHEMA],
                            'application/ld+json' => ['schema' => OrderCheckoutController::OPENAPI_RESPONSE_SCHEMA],
                        ])
                    ),
                    '200' => new Model\Response(
                        description: 'This cart (`cartKey`) was placed before by the same user: its orders, nothing new was created',
                        content: new \ArrayObject([
                            'application/json' => ['schema' => OrderCheckoutController::OPENAPI_RESPONSE_SCHEMA],
                            'application/ld+json' => ['schema' => OrderCheckoutController::OPENAPI_RESPONSE_SCHEMA],
                        ])
                    ),
                    '400' => new Model\Response(description: 'Invalid payload, address not belonging to the group\'s client, a missing or unavailable delivery or payment type, duplicate client, or a purchase limit exceeded (`detail` explains which); nothing was created'),
                    '403' => new Model\Response(description: 'Caller may not act on behalf of one of the clients; nothing was created'),
                    '409' => new Model\Response(description: 'An order costs something else than the `expectedTotal` the checkout showed: `groups` lists what each changed order costs now '
                        . '(`index`, `expectedTotal`, `itemsTotal`, `deliveryCost`, `total`, `items`). Or the same cart is being placed by another request right now. Nothing was created, no budget debited'),
                    '422' => new Model\Response(description: 'Products that can no longer be ordered (deleted, inactive, out of stock), all of them in `unavailableProducts` '
                        . '(`productId`, `partNo`, `name`); or an order limit exceeded. Nothing was created'),
                ]
            )
        ),

        // Draft operations
        new GetCollection(
            uriTemplate: '/drafts',
            openapi: new Operation(
                summary: 'Retrieves the collection of draft Orders for the current user',
                description: 'Returns all draft orders belonging to the authenticated user'
            ),
            paginationItemsPerPage: 30,
            paginationClientItemsPerPage: true,
            normalizationContext: ['groups' => ['order:read', 'order_item:read']],
            provider: OrderDraftProvider::class
        ),
        new Post(
            uriTemplate: '/orders/{id}/save-draft',
            openapi: new Operation(
                summary: 'Saves an order as draft',
                description: 'Saves or updates the order as a draft'
            ),
            security: "is_granted('CAN_SHOP')",
            denormalizationContext: ['groups' => ['order:write']],
            read: false,
            processor: OrderDraftProcessor::class
        ),
        new Post(
            uriTemplate: '/orders/{id}/submit',
            openapi: new Operation(
                summary: 'Submits an order from draft',
                description: 'Converts a draft order to a pending order'
            ),
            security: "is_granted('CAN_SHOP')",
            denormalizationContext: ['groups' => ['order:write']],
            read: false,
            processor: OrderDraftProcessor::class
        )
    ],
    normalizationContext: ['groups' => ['order:read']],
    denormalizationContext: ['groups' => ['order:write']]
)]
#[ApiFilter(OrderFilter::class, properties: ['id', 'orderNumber', 'createdAt', 'status', 'totalAmount'])]
#[ApiFilter(SearchFilter::class, properties: [
    'user.email' => 'exact',
    'status' => 'exact',
    'user.client.code' => 'exact',
    // The company the order belongs to (prefer this over the user's current company).
    'client.code' => 'exact',
    // The same by id: a company may have no abas customer number.
    'client.id' => 'exact',
    'orderNumber' => 'partial',
    'checkoutReference' => 'exact'
])]
#[ApiFilter(DateFilter::class, properties: ['createdAt'])]
#[ApiFilter(BooleanFilter::class, properties: ['isDraft'])]
#[ApiFilter(OrderSearchFilter::class)]
#[ApiFilter(ErpAttentionFilter::class)]
class Order
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_NEW = 'new';
    public const STATUS_IN_PROCESS = 'in_process';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_CANCELED = 'canceled';
    public const STATUS_REVERSAL = 'reversal';
    public const STATUS_WAITING_FOR_PAYMENT = 'waiting_for_payment';
    public const STATUS_READY_FOR_SHIPMENT = 'ready_for_shipment';
    public const STATUS_SHIPPED = 'shipped';
    /** Payment registered. A status of its own, not a flag. */
    public const STATUS_PAID = 'paid';

    /** ERP handoff (erpStatus): waiting for the worker to send it. */
    public const ERP_PENDING = 'pending';
    /** A worker or an admin is sending it right now (claimed, see ErpOrderSender). */
    public const ERP_SENDING = 'sending';
    /** "log" mode: the message was built and logged, deliberately not sent. */
    public const ERP_LOGGED = 'logged';
    /** Not delivered to the middleware, or refused before sending; erpError says why. */
    public const ERP_FAILED = 'failed';
    /** Queued by the middleware; abas has not answered yet. */
    public const ERP_SENT = 'sent';
    /** abas created the order (result callback, abasReference set). */
    public const ERP_ACCEPTED = 'accepted';
    /** abas refused the order (result callback, erpError holds code and message). */
    public const ERP_REJECTED = 'rejected';
    /** abas's order confirmation (PDF) arrived. */
    public const ERP_CONFIRMED = 'confirmed';

    /**
     * All valid order statuses. Used by the Assert\Choice on $status so a client
     * can never persist an arbitrary/garbage status string.
     *
     * @return string[]
     */
    public static function getValidStatuses(): array
    {
        return [
            self::STATUS_DRAFT,
            self::STATUS_NEW,
            self::STATUS_IN_PROCESS,
            self::STATUS_DELIVERED,
            self::STATUS_CANCELED,
            self::STATUS_REVERSAL,
            self::STATUS_WAITING_FOR_PAYMENT,
            self::STATUS_READY_FOR_SHIPMENT,
            self::STATUS_SHIPPED,
            self::STATUS_PAID,
        ];
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['order:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 50)]
    #[Groups(['order:read'])]
    private ?string $orderNumber = null;

    #[ORM\Column(length: 50)]
    #[Assert\Length(max: 50)]
    #[Groups(['order:read', 'order:write'])]
    #[Assert\Choice(callback: 'getValidStatuses', message: 'Invalid order status.')]
    private string $status = self::STATUS_DRAFT;

    #[ORM\Column(type: "float")]
    #[Groups(['order:read'])]
    private float $totalAmount = 0;

    #[ORM\Column(type: "float", options: ['default' => 0])]
    #[Groups(['order:read'])]
    private float $subtotalBeforeDiscount = 0;

    #[ORM\Column(type: "float", options: ['default' => 0])]
    #[Groups(['order:read'])]
    private float $totalDiscount = 0;

    #[ORM\Column(type: "float", options: ['default' => 0])]
    #[Groups(['order:read'])]
    private float $totalTax = 0;

    /**
     * ISO 4217 code of the order's currency. All legacy orders are EUR at rate 1.0.
     */
    #[ORM\Column(length: 3, options: ['default' => 'EUR'])]
    #[Groups(['order:read'])]
    private string $currency = 'EUR';

    #[ORM\Column(type: "float", options: ['default' => 1])]
    #[Groups(['order:read'])]
    private float $currencyRate = 1.0;

    /**
     * The customer's own reference for this order (PO number etc.), entered at
     * checkout. Distinct from $erpReference.
     */
    #[ORM\Column(length: 100, nullable: true)]
    #[Groups(['order:read', 'order:write'])]
    #[Assert\Length(max: 100)]
    private ?string $customerReference = null;

    /**
     * Groups the orders created by one `POST /orders/checkout` call (a client
     * agent's mixed cart becomes one order per managed client). Server-set,
     * e.g. "CHK-20261018-A1B2C3"; null for orders placed any other way.
     */
    #[ORM\Column(length: 40, nullable: true)]
    #[Groups(['order:read'])]
    private ?string $checkoutReference = null;

    /**
     * The webshop cart this order was placed from (a UUID the cart gets when its
     * content changes). Every order of one checkout carries it; a repeated checkout of
     * the same cart by the same user returns those orders instead of placing new ones
     * (a lost response, a second tab). Server-side only; null for drafts and orders
     * placed any other way.
     */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $cartKey = null;

    /**
     * Order reference in Starlinger's ERP (legacy order_entity.remote_code).
     * Read-only via the API: set by the legacy import today, by the ERP handoff
     * once one exists.
     */
    #[ORM\Column(length: 100, nullable: true)]
    #[Groups(['order:read'])]
    private ?string $erpReference = null;

    #[ORM\Column(type: "datetime", nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $erpSentAt = null;

    /**
     * Where the order stands towards abas (ERP middleware handoff). Null for
     * orders that never entered the handoff (drafts, imported legacy orders).
     * Admins only: serialized for them (the order list shows it); the error text
     * and the exchange log come from GET /orders/{id}/erp.
     */
    #[ORM\Column(length: 20, nullable: true)]
    #[Groups(['order:read'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    private ?string $erpStatus = null;

    #[ORM\Column(options: ['default' => 0])]
    #[Groups(['order:read'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    private int $erpAttempts = 0;

    /**
     * When the current send claimed the order ("sending"). A claim older than
     * ErpOrderSender::STALE_CLAIM_MINUTES is a send that never finished; an admin may
     * then send again. Set by the claim's own SQL, not through the API.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?DateTimeInterface $erpClaimedAt = null;

    /** Last send failure or abas rejection (error code + message). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $erpError = null;

    /** abas's own reference from the result callback, e.g. "(12345678,3,0)". */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $abasReference = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?DateTimeInterface $erpResultAt = null;

    /** When abas's order confirmation (PDF) arrived. */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?DateTimeInterface $erpConfirmedAt = null;

    /**
     * Net delivery charge, sent to abas as the delivery line (article =
     * delivery type's remote code). Fixed when the order is placed, as in the
     * old shop, so later price-list changes don't alter a placed order; orders
     * placed without a shipping country get it at the first abas hand-off.
     */
    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['order:read'])]
    private ?float $deliveryCost = null;

    /** @var Collection<int, OrderDocument> */
    #[ORM\OneToMany(targetEntity: OrderDocument::class, mappedBy: 'order', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $documents;

    /**
     * Not persisted. Absolute URL of this order in the webshop, filled by
     * DeepLinkListener (postLoad/postPersist) from CLIENT_APP_URL so API
     * consumers such as the Customer Portal can link straight into RECO.
     */
    #[ApiProperty(writable: false, description: 'Absolute link that opens this order in the RECO webshop (the webshop asks for a login if needed).', example: 'https://webshop.example.com/customer/orders/291')]
    #[Groups(['order:read'])]
    private ?string $deepLink = null;

    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['order:item', 'order:write'])]
    private ?string $notes = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['order:read', 'order:write'])]
    private ?string $shippingAddress = null;

    #[ORM\Column(name: 'shipping_address_id', type: 'integer', nullable: true)]
    #[Groups(['order:read', 'order:write'])]
    private ?int $shippingAddressId = null;

    /**
     * The country of the delivery address when the order was placed. It decided the
     * tax and decides the delivery charge, so a later change or deletion of the address
     * row changes neither.
     */
    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'shipping_country_id', nullable: true, onDelete: 'SET NULL')]
    private ?Country $shippingCountry = null;

    /**
     * The delivery address as it was when the order was placed (see addressSnapshot());
     * the DHL booking starts from it. Null for drafts and for orders placed without one.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $shippingAddressSnapshot = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['order:read', 'order:write'])]
    private ?string $billingAddress = null;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "create")]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $createdAt;

    #[ORM\Column(type: "datetime")]
    #[Gedmo\Timestampable(on: "update")]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $updatedAt;

    #[ORM\Column(type: "boolean")]
    #[Groups(['order:read', 'order:write'])]
    private bool $isDraft = true;

    #[ORM\Column(type: "datetime", nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $lastSavedAt = null;

    /**
     * @var Collection<int, OrderItem>
     */
    // fetch EXTRA_LAZY so getItemsCount() on list responses issues a COUNT(*)
    // instead of hydrating the collection. Full items only serialize on item
    // views / write responses (order:item group).
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'orderRef', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    #[Groups(['order:item', 'order:write'])]
    #[ApiProperty(readableLink: true, writableLink: true)]
    #[Assert\Valid]
    private Collection $items;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['order:read', 'order:write'])]
    #[ApiProperty(readableLink: true, writableLink: true)]
    private ?User $user = null;

    /**
     * The client this order is placed on behalf of, when created by a client agent.
     * Null for ordinary orders. Authorisation is enforced in OrderPriceProcessor via
     * ClientAgentAuthorization.
     */
    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['order:read', 'order:write'])]
    private ?Client $onBehalfOfClient = null;

    /**
     * The company the order belongs to: the customer an agent ordered for, otherwise
     * the placing user's company. Fixed once the order is placed (it follows the user
     * and onBehalfOfClient only while it is a draft), so moving a user to another
     * company moves none of their orders. Who may see the order, whose budget it is
     * charged to and which customer abas bills all follow this column.
     */
    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: true)]
    #[Groups(['order:read'])]
    private ?Client $client = null;

    /**
     * The company of the user who placed the order: on an agent's order the agent's own
     * company, which keeps seeing the order while it still manages the customer.
     */
    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'placed_by_client_id', nullable: true)]
    private ?Client $placedByClient = null;

    /**
     * @var Collection<int, OrderLog>
     */
    #[ORM\OneToMany(targetEntity: OrderLog::class, mappedBy: 'order', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    #[Groups(['order:item'])]
    private Collection $logs;

    // Tracking fields (for dispatched status)
    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    #[Groups(['order:read', 'order:write'])]
    private ?string $trackingNumber = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    #[Groups(['order:read', 'order:write'])]
    private ?string $trackingCarrier = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    #[Groups(['order:read', 'order:write'])]
    private ?string $trackingUrl = null;

    #[ORM\Column(type: "datetime", nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $dispatchedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['order:read'])]
    private ?User $dispatchedBy = null;

    /**
     * When the payment was registered (the order entered STATUS_PAID). Kept as a
     * fact of its own because the status moves on afterwards (paid -> in process
     * -> shipped ...): the client's open payments are the unpaid, non-cancelled
     * orders, i.e. those with paidAt NULL. Read-only; set by OrderPriceProcessor.
     */
    #[ORM\Column(type: "datetime", nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $paidAt = null;

    /**
     * @var Collection<int, OrderInfoRequest>
     */
    #[ORM\OneToMany(targetEntity: OrderInfoRequest::class, mappedBy: 'order', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $infoRequests;

    /**
     * @var Collection<int, TrackingEvent>
     */
    #[ORM\OneToMany(targetEntity: TrackingEvent::class, mappedBy: 'orderRef', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['occurredAt' => 'DESC'])]
    #[Groups(['order:item'])]
    private Collection $trackingEvents;

    // Cancellation fields (for canceled status)
    #[ORM\Column(type: "text", nullable: true)]
    #[Groups(['order:item', 'order:write'])]
    private ?string $cancellationReason = null;

    #[ORM\Column(type: "datetime", nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTimeInterface $cancelledAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['order:read'])]
    private ?User $cancelledBy = null;

    #[ORM\ManyToOne(targetEntity: PaymentType::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['order:read', 'order:write'])]
    private ?PaymentType $paymentType = null;

    #[ORM\ManyToOne(targetEntity: DeliveryType::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['order:read', 'order:write'])]
    private ?DeliveryType $deliveryType = null;

    #[ORM\Column(type: "boolean", options: ["default" => false])]
    #[Groups(['order:read', 'order:write'])]
    #[SerializedName('isArchived')]
    #[ApiFilter(BooleanFilter::class)]
    private bool $isArchived = false;

    public function __construct()
    {
        $this->items = new ArrayCollection();
        $this->orderNumber = $this->generateOrderNumber();
        $this->lastSavedAt = new \DateTime();
        $this->logs = new ArrayCollection();
        $this->infoRequests = new ArrayCollection();
        $this->trackingEvents = new ArrayCollection();
        $this->documents = new ArrayCollection();
    }

    private function generateOrderNumber(): string
    {
        return 'ORD-' . strtoupper(substr(uniqid(), -8));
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

    public function getOrderNumber(): ?string
    {
        return $this->orderNumber;
    }

    public function setOrderNumber(string $orderNumber): static
    {
        $this->orderNumber = $orderNumber;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        // Update isDraft flag based on status
        if ($status === self::STATUS_DRAFT) {
            $this->isDraft = true;
        } elseif ($this->isDraft && $status !== self::STATUS_DRAFT) {
            $this->isDraft = false;
        }

        return $this;
    }

    public function getTotalAmount(): float
    {
        return $this->totalAmount;
    }

    public function setTotalAmount(float $totalAmount): static
    {
        $this->totalAmount = $totalAmount;
        return $this;
    }

    public function calculateTotalAmount(): static
    {
        $total = 0;
        $subtotalBeforeDiscount = 0;
        $totalTax = 0;

        foreach ($this->items as $item) {
            $total += $item->getSubtotal();
            $originalPrice = $item->getOriginalUnitPrice() ?? $item->getUnitPrice();
            $subtotalBeforeDiscount += $originalPrice * $item->getQuantity();
            $totalTax += $item->getTaxAmount();
        }

        // Sums of cent amounts are rounded again: float addition drifts (3 x 0.10).
        $this->totalAmount = round($total, 2);
        $this->subtotalBeforeDiscount = round($subtotalBeforeDiscount, 2);
        $this->totalDiscount = round(max(0, $subtotalBeforeDiscount - $total), 2);
        $this->totalTax = round($totalTax, 2);

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;
        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCurrencyRate(): float
    {
        return $this->currencyRate;
    }

    public function setCurrencyRate(float $currencyRate): static
    {
        $this->currencyRate = $currencyRate;

        return $this;
    }

    public function getCustomerReference(): ?string
    {
        return $this->customerReference;
    }

    public function setCustomerReference(?string $customerReference): static
    {
        $this->customerReference = $customerReference !== null ? (trim($customerReference) ?: null) : null;

        return $this;
    }

    public function getCheckoutReference(): ?string
    {
        return $this->checkoutReference;
    }

    public function setCheckoutReference(?string $checkoutReference): static
    {
        $this->checkoutReference = $checkoutReference;

        return $this;
    }

    public function getCartKey(): ?string
    {
        return $this->cartKey;
    }

    public function setCartKey(?string $cartKey): static
    {
        $this->cartKey = $cartKey;

        return $this;
    }

    public function getErpReference(): ?string
    {
        return $this->erpReference;
    }

    public function setErpReference(?string $erpReference): static
    {
        $this->erpReference = $erpReference;

        return $this;
    }

    public function getErpSentAt(): ?DateTimeInterface
    {
        return $this->erpSentAt;
    }

    public function getErpClaimedAt(): ?DateTimeInterface
    {
        return $this->erpClaimedAt;
    }

    public function setErpSentAt(?DateTimeInterface $erpSentAt): static
    {
        $this->erpSentAt = $erpSentAt;

        return $this;
    }

    public function getErpStatus(): ?string
    {
        return $this->erpStatus;
    }

    public function setErpStatus(?string $erpStatus): static
    {
        $this->erpStatus = $erpStatus;

        return $this;
    }

    public function getErpAttempts(): int
    {
        return $this->erpAttempts;
    }

    public function setErpAttempts(int $erpAttempts): static
    {
        $this->erpAttempts = $erpAttempts;

        return $this;
    }

    public function getErpError(): ?string
    {
        return $this->erpError;
    }

    public function setErpError(?string $erpError): static
    {
        $this->erpError = $erpError;

        return $this;
    }

    public function getAbasReference(): ?string
    {
        return $this->abasReference;
    }

    public function setAbasReference(?string $abasReference): static
    {
        $this->abasReference = $abasReference;

        return $this;
    }

    public function getErpResultAt(): ?DateTimeInterface
    {
        return $this->erpResultAt;
    }

    public function setErpResultAt(?DateTimeInterface $erpResultAt): static
    {
        $this->erpResultAt = $erpResultAt;

        return $this;
    }

    public function getErpConfirmedAt(): ?DateTimeInterface
    {
        return $this->erpConfirmedAt;
    }

    public function setErpConfirmedAt(?DateTimeInterface $erpConfirmedAt): static
    {
        $this->erpConfirmedAt = $erpConfirmedAt;

        return $this;
    }

    public function getDeliveryCost(): ?float
    {
        return $this->deliveryCost;
    }

    public function setDeliveryCost(?float $deliveryCost): static
    {
        $this->deliveryCost = $deliveryCost;

        return $this;
    }

    /** @return Collection<int, OrderDocument> */
    public function getDocuments(): Collection
    {
        return $this->documents;
    }

    public function addDocument(OrderDocument $document): static
    {
        if (!$this->documents->contains($document)) {
            $this->documents->add($document);
            $document->setOrder($this);
        }

        return $this;
    }

    /**
     * Documents the customer and the admin can download (abas order
     * confirmations). File names on disk stay internal.
     *
     * @return list<array{id: int|null, type: string, createdAt: string|null, url: string}>
     */
    #[Groups(['order:read'])]
    #[SerializedName('documents')]
    public function getDocumentList(): array
    {
        $list = [];
        foreach ($this->documents as $document) {
            $list[] = [
                'id' => $document->getId(),
                'type' => $document->getType(),
                'createdAt' => $document->getCreatedAt()?->format(DATE_ATOM),
                'url' => sprintf('/api/v1/orders/%d/documents/%d', $this->id, $document->getId()),
            ];
        }

        return $list;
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

    public function getShippingAddress(): ?string
    {
        return $this->shippingAddress;
    }

    public function setShippingAddress(?string $shippingAddress): static
    {
        $this->shippingAddress = $shippingAddress;
        return $this;
    }

    public function getShippingAddressId(): ?int
    {
        return $this->shippingAddressId;
    }

    public function setShippingAddressId(?int $shippingAddressId): static
    {
        $this->shippingAddressId = $shippingAddressId;
        return $this;
    }

    public function getBillingAddress(): ?string
    {
        return $this->billingAddress;
    }

    public function setBillingAddress(?string $billingAddress): static
    {
        $this->billingAddress = $billingAddress;
        return $this;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeInterface $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeInterface $updatedAt): static
    {
        $this->updatedAt = $updatedAt;
        return $this;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    /**
     * Number of line items. Serialized on list responses in place of the full
     * items collection; EXTRA_LAZY makes this a COUNT(*) when uninitialized.
     */
    #[Groups(['order:read'])]
    public function getItemsCount(): int
    {
        return $this->items->count();
    }

    /**
     * Distinct names of the managed clients this order was placed for (agent
     * "on behalf of" orders): the order-level client plus any per-line clients
     * from mixed carts. Empty array for ordinary orders. Serialized on list
     * responses so order lists can label agent orders without loading items.
     *
     * @return string[]
     */
    #[Groups(['order:read'])]
    public function getOnBehalfOfClientNames(): array
    {
        $names = [];
        if ($this->onBehalfOfClient !== null) {
            $names[$this->onBehalfOfClient->getName()] = true;
        }
        foreach ($this->items as $item) {
            $client = $item->getOnBehalfOfClient();
            if ($client !== null) {
                $names[$client->getName()] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Sum of item quantities ("parts ordered" in the frontends). Iterating
     * initializes the collection but does not join products, which is far cheaper
     * than serializing the full item tree on every list row.
     */
    #[Groups(['order:read'])]
    public function getTotalQuantity(): int
    {
        $total = 0;
        foreach ($this->items as $item) {
            $total += (int) $item->getQuantity();
        }

        return $total;
    }

    public function addItem(OrderItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setOrderRef($this);
            $this->calculateTotalAmount();
        }

        return $this;
    }

    public function removeItem(OrderItem $item): static
    {
        if ($this->items->removeElement($item)) {
            // set the owning side to null (unless already changed)
            if ($item->getOrderRef() === $this) {
                $item->setOrderRef(null);
            }
            $this->calculateTotalAmount();
        }

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;
        return $this;
    }

    /**
     * Check if the order is in draft state
     */
    public function isDraft(): bool
    {
        return $this->isDraft;
    }

    /**
     * Set the draft status of the order
     */
    public function setIsDraft(bool $isDraft): static
    {
        $this->isDraft = $isDraft;

        // Update status based on draft state
        if ($isDraft && $this->status !== self::STATUS_CANCELED) {
            $this->status = self::STATUS_DRAFT;
        } elseif (!$isDraft && $this->status === self::STATUS_DRAFT) {
            $this->status = self::STATUS_NEW;
        }

        return $this;
    }

    /**
     * Get the last time this draft was saved
     */
    public function getLastSavedAt(): ?DateTimeInterface
    {
        return $this->lastSavedAt;
    }

    /**
     * Set the last saved time
     */
    public function setLastSavedAt(?DateTimeInterface $lastSavedAt): static
    {
        $this->lastSavedAt = $lastSavedAt;
        return $this;
    }

    /**
     * Save the current state as a draft
     */
    public function saveDraft(): static
    {
        $this->lastSavedAt = new \DateTime();
        $this->isDraft = true;
        $this->status = self::STATUS_DRAFT;

        return $this;
    }

    /**
     * Submit the draft order, converting it to a pending order
     */
    public function submitOrder(): static
    {
        if ($this->isDraft) {
            $this->isDraft = false;
            $this->status = self::STATUS_NEW;
        }

        return $this;
    }

    /**
     * Check if the order can be submitted (has required fields)
     */
    public function canBeSubmitted(): bool
    {
        if ($this->items->isEmpty()) {
            return false;
        }

        if (empty($this->shippingAddress)) {
            return false;
        }

        if ($this->user === null) {
            return false;
        }

        return true;
    }

    /**
     * Get validation errors preventing submission
     * @return array<string> List of validation errors
     */
    public function getSubmissionErrors(): array
    {
        $errors = [];

        if ($this->items->isEmpty()) {
            $errors[] = 'Order must have at least one item';
        }

        if (empty($this->shippingAddress)) {
            $errors[] = 'Shipping address is required';
        }

        if ($this->user === null) {
            $errors[] = 'User must be set for the order';
        }

        return $errors;
    }

    /**
     * @return Collection<int, OrderLog>
     */
    public function getLogs(): Collection
    {
        return $this->logs;
    }

    public function addLog(OrderLog $log): static
    {
        if (!$this->logs->contains($log)) {
            $this->logs->add($log);
            $log->setOrder($this);
        }

        return $this;
    }

    public function removeLog(OrderLog $log): static
    {
        if ($this->logs->removeElement($log)) {
            // set the owning side to null (unless already changed)
            if ($log->getOrder() === $this) {
                $log->setOrder(null);
            }
        }

        return $this;
    }

    // Tracking getters and setters

    public function getTrackingNumber(): ?string
    {
        return $this->trackingNumber;
    }

    public function setTrackingNumber(?string $trackingNumber): static
    {
        $this->trackingNumber = $trackingNumber;
        return $this;
    }

    public function getTrackingCarrier(): ?string
    {
        return $this->trackingCarrier;
    }

    public function setTrackingCarrier(?string $trackingCarrier): static
    {
        $this->trackingCarrier = $trackingCarrier;
        return $this;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function setTrackingUrl(?string $trackingUrl): static
    {
        $this->trackingUrl = $trackingUrl;
        return $this;
    }

    public function getDispatchedAt(): ?DateTimeInterface
    {
        return $this->dispatchedAt;
    }

    public function setDispatchedAt(?DateTimeInterface $dispatchedAt): static
    {
        $this->dispatchedAt = $dispatchedAt;
        return $this;
    }

    public function getDispatchedBy(): ?User
    {
        return $this->dispatchedBy;
    }

    public function setDispatchedBy(?User $dispatchedBy): static
    {
        $this->dispatchedBy = $dispatchedBy;
        return $this;
    }

    public function getPaidAt(): ?DateTimeInterface
    {
        return $this->paidAt;
    }

    public function setPaidAt(?DateTimeInterface $paidAt): static
    {
        $this->paidAt = $paidAt;
        return $this;
    }

    /** Open payment = submitted, not paid, not cancelled/reversed. Drafts never count. */
    public function isOpenPayment(): bool
    {
        return !$this->isDraft
            && $this->paidAt === null
            && !in_array($this->status, [self::STATUS_DRAFT, self::STATUS_CANCELED, self::STATUS_REVERSAL], true);
    }

    // Cancellation getters and setters

    public function getCancellationReason(): ?string
    {
        return $this->cancellationReason;
    }

    public function setCancellationReason(?string $cancellationReason): static
    {
        $this->cancellationReason = $cancellationReason;
        return $this;
    }

    public function getCancelledAt(): ?DateTimeInterface
    {
        return $this->cancelledAt;
    }

    public function setCancelledAt(?DateTimeInterface $cancelledAt): static
    {
        $this->cancelledAt = $cancelledAt;
        return $this;
    }

    public function getCancelledBy(): ?User
    {
        return $this->cancelledBy;
    }

    public function setCancelledBy(?User $cancelledBy): static
    {
        $this->cancelledBy = $cancelledBy;
        return $this;
    }

    /**
     * @return Collection<int, OrderInfoRequest>
     */
    public function getInfoRequests(): Collection
    {
        return $this->infoRequests;
    }

    /**
     * @return Collection<int, TrackingEvent>
     */
    public function getTrackingEvents(): Collection
    {
        return $this->trackingEvents;
    }

    public function addTrackingEvent(TrackingEvent $event): static
    {
        if (!$this->trackingEvents->contains($event)) {
            $this->trackingEvents->add($event);
            $event->setOrderRef($this);
        }
        return $this;
    }

    public function removeTrackingEvent(TrackingEvent $event): static
    {
        $this->trackingEvents->removeElement($event);
        return $this;
    }

    public function addInfoRequest(OrderInfoRequest $infoRequest): static
    {
        if (!$this->infoRequests->contains($infoRequest)) {
            $this->infoRequests->add($infoRequest);
            $infoRequest->setOrder($this);
        }
        return $this;
    }

    public function removeInfoRequest(OrderInfoRequest $infoRequest): static
    {
        if ($this->infoRequests->removeElement($infoRequest)) {
            if ($infoRequest->getOrder() === $this) {
                $infoRequest->setOrder(null);
            }
        }
        return $this;
    }

    public function getSubtotalBeforeDiscount(): float
    {
        return $this->subtotalBeforeDiscount;
    }

    public function setSubtotalBeforeDiscount(float $subtotalBeforeDiscount): static
    {
        $this->subtotalBeforeDiscount = $subtotalBeforeDiscount;
        return $this;
    }

    public function getTotalDiscount(): float
    {
        return $this->totalDiscount;
    }

    public function setTotalDiscount(float $totalDiscount): static
    {
        $this->totalDiscount = $totalDiscount;
        return $this;
    }

    public function getTotalTax(): float
    {
        return $this->totalTax;
    }

    public function setTotalTax(float $totalTax): static
    {
        $this->totalTax = $totalTax;
        return $this;
    }

    public function getPaymentType(): ?PaymentType
    {
        return $this->paymentType;
    }

    public function setPaymentType(?PaymentType $paymentType): static
    {
        $this->paymentType = $paymentType;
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

    /**
     * Generate tracking URL based on carrier
     */
    public function generateTrackingUrl(): ?string
    {
        if (!$this->trackingNumber || !$this->trackingCarrier) {
            return null;
        }

        $urls = [
            'dhl' => 'https://www.dhl.com/en/express/tracking.html?AWB=' . $this->trackingNumber,
            'ups' => 'https://www.ups.com/track?tracknum=' . $this->trackingNumber,
            'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=' . $this->trackingNumber,
            'dpd' => 'https://tracking.dpd.de/status/en_US/parcel/' . $this->trackingNumber,
            'gls' => 'https://gls-group.eu/track/' . $this->trackingNumber,
        ];

        return $urls[strtolower($this->trackingCarrier)] ?? null;
    }

    public function getIsArchived(): bool
    {
        return $this->isArchived;
    }

    public function setIsArchived(bool $isArchived): static
    {
        $this->isArchived = $isArchived;
        return $this;
    }

    public function getOnBehalfOfClient(): ?Client
    {
        return $this->onBehalfOfClient;
    }

    public function setOnBehalfOfClient(?Client $onBehalfOfClient): static
    {
        $this->onBehalfOfClient = $onBehalfOfClient;
        return $this;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function getShippingCountry(): ?Country
    {
        return $this->shippingCountry;
    }

    /** @return array<string, mixed>|null */
    public function getShippingAddressSnapshot(): ?array
    {
        return $this->shippingAddressSnapshot;
    }

    /**
     * Keeps the delivery address the order is placed with: its country (tax, delivery
     * charge) and its fields (DHL booking). Called when the order is placed.
     */
    public function snapshotShippingAddress(?Address $address): static
    {
        $this->shippingCountry = $address?->getCountry();
        $this->shippingAddressSnapshot = $address !== null ? self::addressSnapshot($address) : null;

        return $this;
    }

    /** @return array{addressId: ?int, name: ?string, street: ?string, postalCode: ?string, city: ?string, countryCode: ?string, countryName: ?string, email: ?string, phone: ?string} */
    public static function addressSnapshot(Address $address): array
    {
        return [
            'addressId' => $address->getId(),
            'name' => $address->getName(),
            'street' => $address->getStreet(),
            'postalCode' => $address->getPostalCode(),
            'city' => $address->getCity(),
            'countryCode' => $address->getCountry()?->getCode(),
            'countryName' => $address->getCountry()?->getName(),
            'email' => $address->getEmail(),
            'phone' => $address->getPhone(),
        ];
    }

    public function getPlacedByClient(): ?Client
    {
        return $this->placedByClient;
    }

    /**
     * Sets the owning and the placing company. The order belongs to the customer named
     * on it, else the one customer all its lines are for, else the placing user's
     * company (the same rule the open payments use, OpenPayments). OrderPriceProcessor
     * calls it while the order is a draft or is being placed; afterwards both stay.
     */
    public function assignCompanies(): static
    {
        $this->client = $this->onBehalfOfClient ?? $this->onlyLineClient() ?? $this->user?->getClient();
        $this->placedByClient = $this->user?->getClient();

        return $this;
    }

    /** The customer every line names, when all lines name the same one; else null. */
    private function onlyLineClient(): ?Client
    {
        $only = null;
        foreach ($this->items as $item) {
            $client = $item->getOnBehalfOfClient();
            if ($client === null || ($only !== null && $only !== $client && $only->getId() !== $client->getId())) {
                return null;
            }
            $only = $client;
        }

        return $only;
    }

    /** Orders created outside the API (checkout batches, fixtures) get their companies too. */
    #[ORM\PrePersist]
    public function assignCompaniesOnCreate(): void
    {
        if ($this->client === null && $this->placedByClient === null) {
            $this->assignCompanies();
        }
    }
}
