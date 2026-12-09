<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\Address;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Exception\CartChangedException;
use App\Exception\ProductsUnavailableException;
use App\Message\OrderCreatedMessage;
use App\Message\OrderStatusChangedMessage;
use App\Security\ClientAgentAuthorization;
use App\Service\DeliveryCostCalculator;
use App\Service\DiscountResolver;
use App\Service\OrderQuantityLimit;
use App\Service\PriceAdjuster;
use App\Service\PriceCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Component\Workflow\Exception\TransitionException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Custom processor that ensures client-specific prices are applied to order items
 * and handles order creation workflow with Symfony Workflow component
 */
final class OrderPriceProcessor implements ProcessorInterface
{
    /**
     * Context flag: skip dispatching OrderCreatedMessage after persisting. Set by
     * batch callers (OrderCheckoutService) that wrap several orders in one DB
     * transaction and dispatch the messages themselves once it has committed.
     */
    public const CONTEXT_DEFER_MESSAGES = 'defer_order_messages';

    /**
     * Context value: the total the customer was shown for this order (net lines +
     * delivery, see CartChangedException::shownTotal). Set by the checkout. An order
     * being placed that costs anything else now is refused with a 409 before any money
     * moves.
     */
    public const CONTEXT_EXPECTED_TOTAL = 'expected_order_total';

    /** Statuses that end an order early; such an order is not an open payment. */
    private const CLOSED_STATUSES = [Order::STATUS_CANCELED, Order::STATUS_REVERSAL];

    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private PriceCalculator $priceCalculator,
        private DiscountResolver $discountResolver,
        private PriceAdjuster $priceAdjuster,
        private LoggerInterface $logger,
        private Security $security,
        private MessageBusInterface $messageBus,
        private WorkflowInterface $orderStateMachine,
        private ClientAgentAuthorization $agentAuth,
        private ValidatorInterface $validator,
        private DeliveryCostCalculator $deliveryCostCalculator,
        private OrderQuantityLimit $orderQuantityLimit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof Order) {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        $this->assertItemsBelongToThisOrder($data);

        $authenticatedUser = $this->security->getUser();
        $modifiedBy = null;

        if ($authenticatedUser instanceof User) {
            $modifiedBy = [
                'id' => $authenticatedUser->getId(),
                'email' => $authenticatedUser->getEmail(),
                'firstName' => $authenticatedUser->getFirstName(),
                'lastName' => $authenticatedUser->getLastName(),
                'fullName' => $authenticatedUser->getFullName()
            ];
        }

        $isDraftSubmission = str_contains($operation->getUriTemplate() ?? '', '/submit');

        // Capture the original status before processing
        $originalOrder = null;
        $isNewOrder = false;

        if ($data->getId()) {
            $uow = $this->entityManager->getUnitOfWork();
            $originalOrder = $uow->getOriginalEntityData($data);

            // If no original data, try to fetch from database
            if (!$originalOrder) {
                $existingOrder = $this->entityManager->getRepository(Order::class)->find($data->getId());
                if ($existingOrder) {
                    $originalOrder = [
                        'status' => $existingOrder->getStatus(),
                        'isDraft' => $existingOrder->isDraft(),
                        'paidAt' => $existingOrder->getPaidAt(),
                    ];
                }
            }
        } else {
            $isNewOrder = true;
        }

        // Non-admins may only do to an existing order what the webshop offers.
        if (!$isNewOrder && !$this->security->isGranted('ROLE_ADMIN')) {
            $this->assertCustomerUpdateAllowed($data, $originalOrder ?? []);

            // Past draft, the only thing left to change is the archive flag: persist
            // it as-is. Running the pricing pipeline here would re-price a submitted
            // order at today's prices on every (un)archive.
            if (($originalOrder['status'] ?? null) !== Order::STATUS_DRAFT) {
                return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
            }
        }

        $this->logger->info('Processing order for price calculation', [
            'order_id' => $data->getId(),
            'order_number' => $data->getOrderNumber(),
            'user' => $data->getUser()?->getEmail(),
            'items_count' => $data->getItems()->count(),
            'operation' => $operation->getName(),
            'is_new_order' => $isNewOrder,
            'current_status' => $data->getStatus(),
            'original_status' => $originalOrder['status'] ?? null,
            'modified_by' => $modifiedBy
        ]);

        // Bind the order to the authenticated user. Non-admins may never create an
        // order on behalf of another user (which would attribute it to another tenant);
        // only admins may set an explicit user, defaulting to themselves.
        if ($operation->getMethod() === 'POST') {
            $authUser = $this->security->getUser();
            if (!$this->security->isGranted('ROLE_ADMIN')) {
                if ($authUser instanceof User) {
                    $data->setUser($authUser);
                }
                // A customer may only create a draft or a freshly-submitted order.
                // Never trust a client-supplied status on create: an arbitrary
                // downstream status (delivered, shipped and the like) would skip the workflow,
                // payment states and notifications while still debiting the limit.
                $data->setStatus($data->isDraft() ? Order::STATUS_DRAFT : Order::STATUS_NEW);
            } elseif ($data->getUser() === null && $authUser instanceof User) {
                $data->setUser($authUser);
            }
        }

        // Client-agent delegation: validate any onBehalfOfClient (order-level AND
        // per-item) for authorised agents, otherwise strip every reference so a
        // non-agent can never persist a delegation.
        if ($authenticatedUser instanceof User) {
            if ($this->agentAuth->mayActOnBehalf($authenticatedUser)) {
                $this->agentAuth->assertCanActFor($authenticatedUser, $data->getOnBehalfOfClient());
                $this->agentAuth->assertCanActForItems($authenticatedUser, $data->getItems());
            } else {
                $this->agentAuth->stripOnBehalfOf($data, $data->getItems());
            }
        }

        // Tracking fields are admin/carrier data (they drive DHL polling and the customer's
        // tracking link): a customer write must not change them. They share the
        // order:write group with customer-editable fields, so restore them here.
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            $stored = $isNewOrder ? [] : $this->storedTrackingFields($data, $originalOrder ?? []);
            $data->setTrackingNumber($stored['trackingNumber'] ?? null);
            $data->setTrackingCarrier($stored['trackingCarrier'] ?? null);
            $data->setTrackingUrl($stored['trackingUrl'] ?? null);
        }

        // A placed order keeps the lines, prices and tax it was accepted with: abas has
        // them and the budget was debited with them. Pricing runs only while the order
        // is a draft or is being placed, for administrators as well.
        $isPlaced = !$isNewOrder && ($originalOrder['status'] ?? null) !== Order::STATUS_DRAFT;
        if ($isPlaced && $this->linesChanged($data)) {
            throw new AccessDeniedHttpException('The items of a placed order can no longer be changed.');
        }

        // The company an order belongs to follows its user and onBehalfOfClient while it
        // is a draft and is fixed once it is placed: a placed order never moves.
        if ($isPlaced) {
            if (array_key_exists('user', $originalOrder ?? []) && $originalOrder['user'] !== $data->getUser()) {
                $this->assertContactOfTheOrdersCompany($data);
            }
        } else {
            $data->assignCompanies();
        }

        // Reject non-draft orders with no items
        if (!$data->isDraft() && $data->getItems()->isEmpty()) {
            throw new BadRequestHttpException('Cannot create an order with no items.');
        }

        // The order becomes a real order with this request: created as new, a
        // draft submitted through /submit, or a draft whose isDraft/status is
        // patched. Availability rules, the budget debit and the "order created"
        // notification all hang on this one flag.
        $becomesSubmitted = !$data->isDraft()
            && !in_array($data->getStatus(), self::CLOSED_STATUSES, true)
            && ($isNewOrder || $isDraftSubmission || ($originalOrder['status'] ?? null) === Order::STATUS_DRAFT);
        if ($becomesSubmitted && !$this->security->isGranted('ROLE_ADMIN')) {
            if ($authenticatedUser instanceof User) {
                $this->assertAgentOrdersForCustomers($data, $authenticatedUser);
            }
            $this->assertItemsAvailable($data);
            $this->assertReadyToPlace($data);
        }

        // Drafts and the order being placed get today's prices. A placed order is a
        // frozen copy, as in the old shop (product decisions of 7 and 9 Dec 2026): no
        // later save re-prices it, so the amount credited back on payment or
        // cancellation is the amount debited.
        if (!$isPlaced) {
            // Ensure all order items have the correct client-specific prices
            $deliveryAddress = $this->updateOrderItemPrices($data);

            // The order keeps the address it is placed with (tax country, delivery
            // charge, DHL booking); later edits of the address row do not reach it.
            if ($becomesSubmitted) {
                $data->snapshotShippingAddress($deliveryAddress);
            }

            // Order limits bind carts and submissions; an order already in processing
            // keeps the quantities it was accepted with.
            $this->assertQuantitiesWithinLimits($data);

            $data->calculateTotalAmount();

            $this->logger->info('Order prices calculated', [
                'order_id' => $data->getId(),
                'total_amount' => $data->getTotalAmount()
            ]);
        }

        // A draft placed now gets today as its order date: in the old shop an order
        // exists from the moment it is placed, and the 14-day order limit counts from it.
        if ($becomesSubmitted && !$isNewOrder) {
            $data->setCreatedAt(new \DateTime());
        }

        // The old shop's 14-day order limit per company. Staff orders are exempt,
        // like the other cart rules.
        if ($becomesSubmitted && !$this->security->isGranted('ROLE_ADMIN')) {
            $this->assertWithinOrderWindow($data);
        }

        // The delivery charge is fixed when the order is placed, as in the old shop
        // (product decision, 7 Dec 2026), from the same calculation the checkout
        // showed and the country of the address the order is placed with (snapshot
        // above). Null when there is no shipping country; the abas hand-off then
        // calculates it as a fallback.
        if ($becomesSubmitted) {
            $data->setDeliveryCost($this->deliveryCostCalculator->forOrder($data));
        }

        // Tracking carrier and URL follow the tracking number on every save, not
        // just on the dispatch transition, so tracking still works when the number
        // is entered after the order is marked shipped.
        if (!empty($data->getTrackingNumber())) {
            // DeliveryType stores carriers uppercase ("DHL"); order tracking uses lowercase ("dhl")
            if (empty($data->getTrackingCarrier()) && $data->getDeliveryType()?->getCarrierCode()) {
                $data->setTrackingCarrier(strtolower($data->getDeliveryType()->getCarrierCode()));
            }
            if (empty($data->getTrackingUrl())) {
                $generatedUrl = $data->generateTrackingUrl();
                if ($generatedUrl) {
                    $data->setTrackingUrl($generatedUrl);
                }
            }
        }

        // Handle workflow transitions for status changes
        if ($originalOrder && !$isNewOrder) {
            $oldStatus = $originalOrder['status'] ?? null;
            $newStatus = $data->getStatus();

            // Statuses follow Starlinger's process (abas, warehouse, DHL) and are moved
            // by staff or those integrations, never by customers: a customer may only
            // place (submit) a draft. Checked before any status-specific validation.
            if ($oldStatus !== $newStatus
                && !$this->security->isGranted('ROLE_ADMIN')
                && !($oldStatus === Order::STATUS_DRAFT && $newStatus === Order::STATUS_NEW)) {
                $data->setStatus((string) $oldStatus);
                throw new AccessDeniedHttpException('Only Starlinger staff can change the status of an order.');
            }

            // Validate and set fields for shipped status
            if ($newStatus === Order::STATUS_SHIPPED && $oldStatus !== Order::STATUS_SHIPPED) {
                $this->validateAndSetDispatchedFields($data, $authenticatedUser);
            }

            // Validate and set fields for canceled status
            if ($newStatus === Order::STATUS_CANCELED && $oldStatus !== Order::STATUS_CANCELED) {
                $this->validateAndSetCanceledFields($data, $authenticatedUser);
            }

            $this->handleWorkflowTransition($data, $originalOrder);

            // Payment registered (via the transition or an admin force-set): record
            // the fact once; the status moves on afterwards but paidAt stays.
            if ($data->getStatus() === Order::STATUS_PAID && $data->getPaidAt() === null) {
                $data->setPaidAt(new \DateTime());
            }
        }

        // The customer is charged what the checkout showed, or nothing: priced now, the
        // order must cost the total the checkout sent (it may have shown prices loaded
        // into the cart days ago). Checked before the budget debit and the insert.
        if ($becomesSubmitted && isset($context[self::CONTEXT_EXPECTED_TOTAL])) {
            $expected = (float) $context[self::CONTEXT_EXPECTED_TOTAL];
            if (abs(CartChangedException::shownTotal($data) - $expected) > CartChangedException::TOLERANCE) {
                throw CartChangedException::forOrder($data, $expected);
            }
        }

        // API Platform validated the request before this processor replaced the address
        // text and the prices: validate the result again before any money moves, so a
        // too-long composed address answers 422 instead of debiting the budget and then
        // failing the insert.
        $violations = $this->validator->validate($data);
        if (count($violations) > 0) {
            throw new ValidationException($violations);
        }

        // Purchase limit enforcement + client spending ledger (amountSpent), in one
        // transaction with the insert: a failed persist rolls the debit back.
        $result = $this->entityManager->getConnection()->transactional(
            function () use ($data, $originalOrder, $isNewOrder, $becomesSubmitted, $operation, $uriVariables, $context) {
                $this->enforcePurchaseLimitAndTrackSpending($data, $originalOrder, $isNewOrder, $becomesSubmitted);

                return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
            }
        );

        // Dispatch messages after persistence, unless a batch caller (checkout)
        // asked to defer it until its surrounding transaction commits.
        if (empty($context[self::CONTEXT_DEFER_MESSAGES])) {
            if ($becomesSubmitted) {
                $this->dispatchOrderCreated($data, $modifiedBy, $isNewOrder ? 'create' : 'draft_submission');
            }
        } else {
            $this->logger->info('Order message dispatch deferred to the caller', [
                'order_id' => $data->getId(),
                'operation' => $operation->getName(),
            ]);
        }

        return $result;
    }

    /**
     * Queues the "order created" notification (confirmation, admin and finance
     * e-mails, order log). Called once per order, when it becomes a real order;
     * status changes of existing orders are announced by OrderWorkflowSubscriber.
     * A dispatch failure is logged, not raised: the order is already stored.
     *
     * @param array<string, mixed>|null $modifiedBy
     */
    public function dispatchOrderCreated(Order $order, ?array $modifiedBy, string $operation): void
    {
        try {
            $message = new OrderCreatedMessage((int) $order->getId());
            $message->addMetadata('modifiedBy', $modifiedBy);
            $message->addMetadata('operation', $operation);

            $this->messageBus->dispatch($message);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to dispatch OrderCreatedMessage', [
                'order_id' => $order->getId(),
                'operation' => $operation,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A line may not exceed its product's order limit (Product.quoteItemLimit).
     * The general ceiling is a constraint on OrderItem.quantity.
     */
    private function assertQuantitiesWithinLimits(Order $order): void
    {
        $violations = new ConstraintViolationList();
        foreach ($order->getItems()->getValues() as $index => $item) {
            $limit = $item->getProduct()?->getQuoteItemLimit();
            if ($limit !== null && $limit > 0 && $item->getQuantity() > $limit) {
                $violations->add(new ConstraintViolation(
                    sprintf('The maximum order quantity for %s is %d.', $item->getProduct()->getPartNo() ?: $item->getProduct()->getName(), $limit),
                    null,
                    [],
                    $order,
                    sprintf('items[%d].quantity', $index),
                    $item->getQuantity()
                ));
            }
        }

        if (count($violations) > 0) {
            throw new ValidationException($violations);
        }
    }

    private function assertWithinOrderWindow(Order $order): void
    {
        $violations = new ConstraintViolationList();
        foreach ($this->orderQuantityLimit->violations($order) as $violation) {
            $violations->add(new ConstraintViolation(
                $violation['message'],
                null,
                [],
                $order,
                sprintf('items[%d].quantity', $violation['index']),
                $violation['quantity']
            ));
        }

        if (count($violations) > 0) {
            throw new ValidationException($violations);
        }
    }

    /**
     * Update all order item prices based on client-specific pricing.
     *
     * @return Address|null the delivery address the tax was taken from
     */
    private function updateOrderItemPrices(Order $order): ?Address
    {
        // The order's company (Order::assignCompanies): for agent on-behalf-of orders
        // the managed client. It applies to the whole order (and tax/shipping); each
        // item may additionally override with its own onBehalfOfClient (mixed-client carts).
        $orderClient = $order->getClient();

        // Prefetch client-specific prices in one query per involved client instead
        // of one findCustomPrice query per item inside the loop below. Grouping
        // mirrors the per-line client resolution (item onBehalfOfClient ?? orderClient).
        $productsByClientId = [];
        $clientsById = [];
        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            $itemClient = $item->getOnBehalfOfClient() ?? $orderClient;
            if ($product === null || $itemClient === null || $itemClient->getId() === null) {
                continue;
            }
            $clientsById[$itemClient->getId()] = $itemClient;
            $productsByClientId[$itemClient->getId()][] = $product;
        }
        foreach ($productsByClientId as $clientId => $products) {
            $this->priceCalculator->prefetchClientPrices($clientsById[$clientId], $products);
        }

        foreach ($order->getItems() as $item) {
            /** @var OrderItem $item */
            $product = $item->getProduct();

            // The client whose pricing applies to THIS line.
            $itemClient = $item->getOnBehalfOfClient() ?? $orderClient;

            if (!$product) {
                $this->logger->warning('Order item without product', [
                    'item_id' => $item->getId()
                ]);
                continue;
            }

            // Ensure the item has the order reference set
            if ($item->getOrderRef() === null) {
                $item->setOrderRef($order);
            }

            // Round quantity up to match product's qtyStep when set
            $qtyStep = $product->getQtyStep();
            if ($qtyStep !== null && $qtyStep > 1) {
                $currentQty = $item->getQuantity();
                $remainder = $currentQty % $qtyStep;
                if ($remainder !== 0) {
                    $adjustedQty = $currentQty + ($qtyStep - $remainder);
                    // Like the webshop: never round past the product's order limit.
                    $limit = $product->getQuoteItemLimit();
                    if ($limit !== null && $limit > 0 && $currentQty <= $limit) {
                        $adjustedQty = min($adjustedQty, $limit);
                    }
                    $item->setQuantity($adjustedQty);
                    $this->logger->info('Rounded order item quantity up to match qtyStep', [
                        'product' => $product->getPartNo(),
                        'original' => $currentQty,
                        'adjusted' => $adjustedQty,
                        'step' => $qtyStep,
                    ]);
                }
            }

            // Base price: the client-specific price when one is valid, else the catalog price.
            $basePrice = $product->getPrice();
            $isCustomPrice = false;

            if ($itemClient) {
                $clientProductPrice = $this->priceCalculator->getClientProductPrice($itemClient, $product);

                if ($clientProductPrice && $clientProductPrice->isValid()) {
                    $basePrice = $clientProductPrice->getEffectivePrice();
                    $isCustomPrice = true;

                    $this->logger->debug('Applying client-specific price', [
                        'client' => $itemClient->getCode(),
                        'product' => $product->getName(),
                        'standard_price' => $product->getPrice(),
                        'client_price' => $basePrice,
                        'discount_percentage' => $clientProductPrice->getDiscountPercentage()
                    ]);
                }
            }

            // Apply the campaign adjustments (markup and/or discount) on top of the base price.
            $adjusted = $this->priceAdjuster->applyAdjustments(
                $basePrice,
                $this->discountResolver->resolveAdjustments($product, $itemClient)
            );
            $unitPrice = $adjusted->finalPrice;

            // Snapshot. A markup is the client's price, so the marked-up price is the
            // "original": a markup alone records no discount and the order's
            // subtotalBeforeDiscount/totalDiscount stay clean; a discount on top shows
            // up against the marked-up price, exactly what the shop displays.
            // Otherwise the catalog price is the reference, so a client-specific price
            // and/or a discount both show up as the line's discount.
            $originalPrice = $adjusted->isMarkup ? $adjusted->originalPriceForDisplay : $product->getPrice();
            $item->setOriginalUnitPrice($originalPrice);
            $item->setUnitPrice($unitPrice);
            $item->setIsCustomPrice($isCustomPrice);

            if ($originalPrice > 0 && $unitPrice < $originalPrice) {
                $item->setDiscountPercent(round(($originalPrice - $unitPrice) / $originalPrice * 100, 2));
            } else {
                $item->setDiscountPercent(0);
            }

            $item->setQuantity($item->getQuantity()); // setQuantity() recalculates the subtotal (tax is applied below)
        }

        // Determine fallback tax rate from shipping address country.
        // Prefer the explicitly selected shipping address (order.shippingAddressId);
        // fall back to the client's first active delivery address for legacy/empty cases.
        $countryTaxPercent = 0;
        $resolvedAddress = null;

        if ($order->getShippingAddressId() !== null) {
            $candidate = $this->entityManager->find(Address::class, $order->getShippingAddressId());
            // Only accept the address if it belongs to the order's (on-behalf) client (security)
            if ($candidate && $orderClient && $candidate->getClient()?->getId() === $orderClient->getId()) {
                $resolvedAddress = $candidate;
                // Keep the order's shippingAddress text in sync with the resolved address
                $order->setShippingAddress($candidate->getFullAddress());
            } else {
                $this->logger->warning('Shipping address does not belong to client; ignoring', [
                    'order_id' => $order->getId(),
                    'shipping_address_id' => $order->getShippingAddressId(),
                    'client_id' => $orderClient?->getId(),
                ]);
                $order->setShippingAddressId(null);
            }
        }

        if ($resolvedAddress === null && $orderClient) {
            foreach ($orderClient->getAddresses() as $address) {
                if ($address->getIsDelivery() && $address->getIsActive() && $address->getCountry()) {
                    $resolvedAddress = $address;
                    break;
                }
            }
        }

        if ($resolvedAddress !== null && $resolvedAddress->getCountry()) {
            $countryTax = $resolvedAddress->getCountry()->getTaxType()?->getPercent();
            if ($countryTax !== null) {
                $countryTaxPercent = (float) $countryTax;
            }
        }

        // Apply the same country-derived tax rate to all items
        foreach ($order->getItems() as $item) {
            $item->setTaxPercent($countryTaxPercent);
        }

        return $resolvedAddress;
    }

    /**
     * Client purchase limit + spending ledger.
     *
     * On submission (draft becomes a real order, or an order is created directly),
     * the order total is checked against the client's purchase limit (cumulative:
     * amountSpent + this order) and then added to amountSpent. Orders that are
     * canceled or reversed credit their total back. Admins may exceed the limit
     * (logged); customers get a clear rejection.
     */
    private function enforcePurchaseLimitAndTrackSpending(
        Order $order,
        ?array $originalOrder,
        bool $isNewOrder,
        bool $becomesSubmitted
    ): void {
        // Resolve which client(s) this order's spend is charged to. For an agent
        // "on behalf of" order the spend belongs to the MANAGED client(s), matching
        // how pricing resolves the order client (getOnBehalfOfClient ?? user client).
        // Mixed-client carts (per-item onBehalfOfClient) are split per client.
        $amountsByClient = $this->resolveClientAmounts($order);
        if (empty($amountsByClient)) {
            return;
        }

        $oldStatus = $originalOrder['status'] ?? null;
        $newStatus = $order->getStatus();
        $finalStates = self::CLOSED_STATUSES;
        // Was the payment already registered before this request? A paid order no
        // longer counts against the budget, so neither paying it "again" nor
        // cancelling/reversing it afterwards may credit anything.
        $wasPaid = ($originalOrder['paidAt'] ?? null) !== null;

        if ($becomesSubmitted) {
            $this->debitPurchaseLimits($amountsByClient, $order);
            return;
        }

        if ($isNewOrder || $wasPaid || $oldStatus === null || $oldStatus === Order::STATUS_DRAFT) {
            return;
        }

        if (in_array($oldStatus, $finalStates, true)) {
            // A canceled or reversed order was credited back. Reopened as an unpaid
            // active order it is an open payment again.
            $reopened = !in_array($newStatus, [...$finalStates, Order::STATUS_DRAFT], true);
            if ($reopened && $order->getPaidAt() === null) {
                $this->debitPurchaseLimits($amountsByClient, $order);
            }
            return;
        }

        // Payment registered with this request: the order stops being an open
        // payment, so the client gets the amount back on its budget.
        $justPaid = $order->getPaidAt() !== null;
        // Canceling/reversing an unpaid active order credits each client's portion back.
        $closedUnpaid = in_array($newStatus, $finalStates, true);

        if ($justPaid || $closedUnpaid) {
            foreach ($amountsByClient as $entry) {
                $this->creditSpending($entry['client'], $entry['amount']);
            }
        }
    }

    /**
     * What a non-admin may change on an existing order, which is exactly what the webshop does:
     *
     *  - a draft: edit it (items, addresses, references ...) and submit it, i.e. the
     *    status may stay `draft` or become `new`; nothing else;
     *  - any order past draft: only (un)archive it (`isArchived`). Status, items,
     *    prices, addresses and every other field are frozen: status changes, payment
     *    registration, shipping and cancellation are Starlinger's (admin) actions.
     *
     * The owning user can never be reassigned.
     *
     * @param array<string, mixed> $originalOrder the order's persisted state
     */
    private function assertCustomerUpdateAllowed(Order $order, array $originalOrder): void
    {
        $oldStatus = $originalOrder['status'] ?? null;
        $newStatus = $order->getStatus();

        if (array_key_exists('user', $originalOrder) && $originalOrder['user'] !== $order->getUser()) {
            throw new AccessDeniedHttpException('You are not allowed to reassign an order to another user.');
        }

        if ($oldStatus === Order::STATUS_DRAFT) {
            if (!in_array($newStatus, [Order::STATUS_DRAFT, Order::STATUS_NEW], true)) {
                throw new AccessDeniedHttpException(sprintf(
                    'You are not allowed to change the order status from "%s" to "%s".',
                    (string) $oldStatus,
                    $newStatus
                ));
            }

            return;
        }

        if ($newStatus !== $oldStatus) {
            throw new AccessDeniedHttpException(sprintf(
                'You are not allowed to change the order status from "%s" to "%s".',
                (string) $oldStatus,
                $newStatus
            ));
        }

        $changed = array_diff($this->changedFields($order), ['isArchived']);
        if ($this->linesChanged($order)) {
            $changed[] = 'items';
        }

        if ($changed !== []) {
            throw new AccessDeniedHttpException(sprintf(
                'This order has already been submitted and can no longer be changed (%s).',
                implode(', ', array_unique($changed))
            ));
        }
    }

    /**
     * An administrator may correct the contact of a placed order, but only to a user of
     * the company it belongs to or of the company that placed it: the order never moves
     * to another company (its prices, budget debit and abas customer are that company's).
     */
    private function assertContactOfTheOrdersCompany(Order $order): void
    {
        $contactCompany = $order->getUser()?->getClient()?->getId();
        $companies = array_filter([$order->getClient()?->getId(), $order->getPlacedByClient()?->getId()]);
        if ($contactCompany === null || !in_array($contactCompany, $companies, true)) {
            throw new BadRequestHttpException('The contact of a placed order must be a user of its company; the order cannot be moved to another company.');
        }
    }

    /** Whether this request adds, removes or changes a line of an existing order. */
    private function linesChanged(Order $order): bool
    {
        $items = $order->getItems();
        if (!$items instanceof PersistentCollection) {
            return true;
        }
        if ($items->isDirty()) {
            return true;
        }
        if (!$items->isInitialized()) {
            return false; // the request did not touch the lines
        }
        foreach ($items as $item) {
            if ($this->changedFields($item) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * An `items` entry may name an existing line (IRI, nested "@id" or "id"); API
     * Platform then loads it and Order::addItem moves it into this order. That would
     * change another order behind the rules above, which look only at the order being
     * written: a placed order would lose a line while its totals, budget debit and abas
     * payload stay as they are. A line therefore never leaves the order it belongs to,
     * for admins too.
     */
    private function assertItemsBelongToThisOrder(Order $order): void
    {
        $items = $order->getItems();
        if ($items instanceof PersistentCollection && !$items->isInitialized()) {
            return; // the request did not touch the lines
        }

        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach ($items as $item) {
            if (!$unitOfWork->isInIdentityMap($item)) {
                continue; // a new line
            }
            $persistedOrder = $unitOfWork->getOriginalEntityData($item)['orderRef'] ?? null;
            if ($persistedOrder !== null && $persistedOrder !== $order) {
                throw new AccessDeniedHttpException('An order line of another order cannot be moved into this order.');
            }
        }
    }

    /**
     * Mapped fields and to-one associations of a managed entity whose current value
     * differs from the persisted one.
     *
     * @return string[]
     */
    private function changedFields(object $entity): array
    {
        $original = $this->entityManager->getUnitOfWork()->getOriginalEntityData($entity);
        if ($original === []) {
            return ['*']; // not loaded from the database: a new object
        }

        $metadata = $this->entityManager->getClassMetadata($entity::class);
        $fields = $metadata->getFieldNames();
        foreach ($metadata->getAssociationNames() as $association) {
            if ($metadata->isSingleValuedAssociation($association)) {
                $fields[] = $association;
            }
        }

        $changed = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $original)) {
                continue;
            }
            $before = $original[$field];
            $after = $metadata->getFieldValue($entity, $field);
            $same = $before === $after
                || ($before instanceof \DateTimeInterface && $after instanceof \DateTimeInterface && $before == $after);
            if (!$same) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * Agent companies never buy for themselves: every line of an order placed by a
     * user of an agent company must be on behalf of a managed customer. (Who may be
     * delegated to is checked by ClientAgentAuthorization.)
     */
    private function assertAgentOrdersForCustomers(Order $order, User $user): void
    {
        if ($user->getClient()?->getIsClientAgent() !== true) {
            return;
        }
        foreach ($order->getItems() as $item) {
            if (($item->getOnBehalfOfClient() ?? $order->getOnBehalfOfClient()) === null) {
                throw new BadRequestHttpException(
                    'Agent companies order on behalf of their customers. Please select a customer for every item.'
                );
            }
        }
    }

    /**
     * What the checkout asks for before an order can be placed, required here for every
     * way of placing it (POST /orders, a submitted draft, /orders/checkout): an active
     * delivery address of the company the order is for, and an available delivery and
     * payment type. Without them no delivery charge would reach abas. Admins are exempt
     * (phone orders, corrections).
     */
    private function assertReadyToPlace(Order $order): void
    {
        $company = $order->getClient();
        $addressId = $order->getShippingAddressId();
        if ($addressId === null) {
            throw new BadRequestHttpException('Please choose a delivery address for the order.');
        }
        $address = $this->entityManager->find(Address::class, $addressId);
        if ($address === null || $company === null || $address->getClient()?->getId() !== $company->getId()
            || !$address->getIsDelivery() || !$address->getIsActive()) {
            throw new BadRequestHttpException('The delivery address is not an active delivery address of the company the order is for.');
        }

        if ($order->getDeliveryType() === null || !$order->getDeliveryType()->getIsActive()) {
            throw new BadRequestHttpException('Please choose an available delivery type.');
        }
        if ($order->getPaymentType() === null || !$order->getPaymentType()->getIsActive()) {
            throw new BadRequestHttpException('Please choose an available payment type.');
        }
    }

    /**
     * Inactive products are hidden from the shop and out-of-stock products are shown
     * but not purchasable: neither may be ordered through the API either. Admins are
     * exempt (phone orders, corrections). Every such line is named in one answer, so
     * the webshop can drop them all at once, as the old shop does.
     */
    private function assertItemsAvailable(Order $order): void
    {
        $unavailable = [];
        foreach ($order->getItems() as $item) {
            $product = $item->getProduct();
            if ($product !== null && (!$product->getIsActive() || !$product->getInStock())) {
                $unavailable[] = ProductsUnavailableException::describe($product);
            }
        }

        if ($unavailable !== []) {
            throw new ProductsUnavailableException($unavailable);
        }
    }

    /**
     * Split the order total across the client(s) it is placed for, keyed by client id.
     * Each item's subtotal is attributed to its effective client (per-item
     * onBehalfOfClient, else the order's company, Order::$client, which a later move
     * of the user does not change). The per-client amounts sum to the order total
     * (which is sum(item.subtotal)), so this is consistent with the limit check.
     *
     * @return array<int, array{client: \App\Entity\Client, amount: float}>
     */
    private function resolveClientAmounts(Order $order): array
    {
        $orderClient = $order->getClient();

        $amounts = [];
        foreach ($order->getItems() as $item) {
            $itemClient = $item->getOnBehalfOfClient() ?? $orderClient;
            if ($itemClient === null) {
                continue;
            }
            $clientId = $itemClient->getId();
            if (!isset($amounts[$clientId])) {
                $amounts[$clientId] = ['client' => $itemClient, 'amount' => 0.0];
            }
            $amounts[$clientId]['amount'] = round($amounts[$clientId]['amount'] + (float) $item->getSubtotal(), 2);
        }

        // The delivery charge is part of the open payment, as in the old shop
        // (product decision, 8 Dec 2026). It is owed by the order's company
        // (Order::assignCompanies: the customer named on the order, else the one
        // customer all lines are for, else the placing user's company), which a later
        // move of the user does not change. Fixed at placement, so debit and credit match.
        $delivery = (float) ($order->getDeliveryCost() ?? 0);
        if ($delivery > 0) {
            $deliveryClient = $order->getClient();
            if ($deliveryClient !== null && $deliveryClient->getId() !== null) {
                $id = $deliveryClient->getId();
                $amounts[$id] ??= ['client' => $deliveryClient, 'amount' => 0.0];
                $amounts[$id]['amount'] = round($amounts[$id]['amount'] + $delivery, 2);
            }
        }

        return $amounts;
    }

    /**
     * Atomically enforce each client's purchase limit and debit the spending ledger.
     *
     * All per-client debits run in ONE transaction: if any client would exceed its
     * limit the whole order is rejected and every debit rolls back, so a mixed-client
     * order never leaves some clients charged and others not. Each debit is a single
     * conditional UPDATE, so concurrent submissions for the same client can't both
     * pass the limit (the row update is serialized). The caller runs it in one
     * transaction with the persist, so a failed insert leaves no debit behind.
     *
     * @param array<int, array{client: \App\Entity\Client, amount: float}> $amountsByClient
     */
    private function debitPurchaseLimits(array $amountsByClient, Order $order): void
    {
        $toCharge = array_filter($amountsByClient, static fn (array $e): bool => $e['amount'] > 0);
        if (empty($toCharge)) {
            return; // Nothing to charge; always within limit.
        }

        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        $conn = $this->entityManager->getConnection();

        $conn->transactional(function ($conn) use ($toCharge, $isAdmin, $order): void {
            foreach ($toCharge as $entry) {
                /** @var \App\Entity\Client $client */
                $client = $entry['client'];
                $amount = $entry['amount'];
                $clientId = $client->getId();

                if ($isAdmin) {
                    // Admins may exceed the limit; still update the ledger atomically.
                    // COALESCE so a NULL amount_spent (fresh client) starts from 0.
                    $conn->executeStatement(
                        'UPDATE client SET amount_spent = COALESCE(amount_spent, 0) + :inc WHERE id = :id',
                        ['inc' => $amount, 'id' => $clientId]
                    );
                    $limit = (float) ($client->getPurchaseLimit() ?? 0);
                    $spent = (float) ($client->getAmountSpent() ?? 0);
                    if ($limit > 0 && ($spent + $amount) > $limit) {
                        $this->logger->warning('Purchase limit exceeded by admin-placed order', [
                            'order_id' => $order->getId(),
                            'client_id' => $clientId,
                            'limit' => $limit,
                            'spent' => $spent,
                            'amount' => $amount,
                        ]);
                    }
                    continue;
                }

                // Race-free check-and-debit: only updates if this client stays within
                // its limit (NULL/0 purchase_limit means unlimited). A 0-row result
                // means the limit would be exceeded -> throw, rolling back the whole tx.
                $affected = (int) $conn->executeStatement(
                    'UPDATE client SET amount_spent = COALESCE(amount_spent, 0) + :inc
                     WHERE id = :id
                       AND (purchase_limit IS NULL OR purchase_limit = 0
                            OR COALESCE(amount_spent, 0) + :chk <= purchase_limit)',
                    ['inc' => $amount, 'chk' => $amount, 'id' => $clientId]
                );
                if ($affected === 0) {
                    $limit = (float) ($client->getPurchaseLimit() ?? 0);
                    $spent = (float) ($client->getAmountSpent() ?? 0);
                    throw new BadRequestHttpException(sprintf(
                        'This order (€%.2f for %s) would exceed that client\'s purchase limit of €%.2f (already spent: €%.2f). Please contact Starlinger.',
                        $amount,
                        $client->getName(),
                        $limit,
                        $spent
                    ));
                }
            }
        });

        // Sync the in-memory entities with the committed DB values.
        foreach ($toCharge as $entry) {
            $this->entityManager->refresh($entry['client']);
        }
    }

    /**
     * Credit an amount back to a client's spending ledger (cancel/reversal), atomically.
     */
    private function creditSpending(\App\Entity\Client $client, float $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE client SET amount_spent = GREATEST(0, COALESCE(amount_spent, 0) - :dec) WHERE id = :id',
            ['dec' => $amount, 'id' => $client->getId()]
        );
        $this->entityManager->refresh($client);
    }

    /**
     * Handle workflow transitions when status changes
     */
    private function handleWorkflowTransition(Order $order, array $originalOrder): void
    {
        $oldStatus = $originalOrder['status'] ?? null;
        $newStatus = $order->getStatus();

        if ($oldStatus === $newStatus) {
            return;
        }

        $this->logger->info('Handling workflow transition for order', [
            'order_id' => $order->getId(),
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'current_marking' => $this->orderStateMachine->getMarking($order)->getPlaces()
        ]);

        try {
            // Temporarily reset status to old status so workflow can track the transition
            $order->setStatus($oldStatus);

            $transition = $this->determineOrderTransition($oldStatus, $newStatus);

            $this->logger->info('Attempting workflow transition', [
                'transition' => $transition,
                'can_apply' => $transition ? $this->orderStateMachine->can($order, $transition) : false,
                'enabled_transitions' => array_map(
                    fn($t) => $t->getName(),
                    $this->orderStateMachine->getEnabledTransitions($order)
                )
            ]);

            if ($transition && $this->orderStateMachine->can($order, $transition)) {
                $this->orderStateMachine->apply($order, $transition);

                $this->logger->info('Workflow transition applied successfully', [
                    'order_id' => $order->getId(),
                    'transition' => $transition,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'final_status' => $order->getStatus()
                ]);
            } else {
                // A transition that exists but is refused by a guard is a business
                // rule, not a missing path: it must not be bypassed by a force-set.
                if ($transition) {
                    foreach ($this->orderStateMachine->buildTransitionBlockerList($order, $transition) as $blocker) {
                        if ($blocker->getCode() !== TransitionBlocker::BLOCKED_BY_MARKING) {
                            throw new BadRequestHttpException($blocker->getMessage());
                        }
                    }
                }

                // No direct workflow transition available. Only admins may force an
                // arbitrary status; non-admins must go through a valid transition.
                if (!$this->security->isGranted('ROLE_ADMIN')) {
                    $order->setStatus($oldStatus);
                    throw new BadRequestHttpException(sprintf(
                        'You are not allowed to change the order status from "%s" to "%s".',
                        (string) $oldStatus,
                        (string) $newStatus
                    ));
                }

                $order->setStatus($newStatus);

                $this->logger->info('Status set directly by admin (no workflow transition)', [
                    'order_id' => $order->getId(),
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus
                ]);

                // Workflow transitions notify via OrderWorkflowSubscriber; a force-set
                // bypasses the workflow, so the status-change message (and its emails) is
                // dispatched here. Without it, admin status jumps would notify nobody.
                $message = new OrderStatusChangedMessage(
                    (int) $order->getId(),
                    (string) $oldStatus,
                    (string) $newStatus
                );
                $currentUser = $this->security->getUser();
                if ($currentUser instanceof User) {
                    $message->setModifiedBy([
                        'id' => $currentUser->getId(),
                        'email' => $currentUser->getEmail(),
                        'fullName' => $currentUser->getFullName(),
                        'firstName' => $currentUser->getFirstName(),
                        'lastName' => $currentUser->getLastName(),
                    ]);
                }
                $this->messageBus->dispatch($message);
            }
        } catch (TransitionException $e) {
            $this->logger->error('Workflow transition failed', [
                'order_id' => $order->getId(),
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'error' => $e->getMessage()
            ]);

            throw $e;
        }
    }

    /**
     * Determine which workflow transition to apply based on status change
     */
    /**
     * Tracking fields as currently stored: from the unit of work's original data
     * when Doctrine has it, otherwise straight from the database.
     *
     * @return array{trackingNumber?: ?string, trackingCarrier?: ?string, trackingUrl?: ?string}
     */
    private function storedTrackingFields(Order $order, array $originalOrder): array
    {
        if (array_key_exists('trackingNumber', $originalOrder)) {
            return $originalOrder;
        }

        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT tracking_number, tracking_carrier, tracking_url FROM `order` WHERE id = ?',
            [$order->getId()]
        );

        return $row ? [
            'trackingNumber' => $row['tracking_number'],
            'trackingCarrier' => $row['tracking_carrier'],
            'trackingUrl' => $row['tracking_url'],
        ] : [];
    }

    private function determineOrderTransition(string $oldStatus, string $newStatus): ?string
    {
        $transitionMap = [
            Order::STATUS_DRAFT => [
                Order::STATUS_NEW => 'submit',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_NEW => [
                Order::STATUS_IN_PROCESS => 'start_processing',
                Order::STATUS_WAITING_FOR_PAYMENT => 'await_payment',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_IN_PROCESS => [
                Order::STATUS_WAITING_FOR_PAYMENT => 'await_payment',
                Order::STATUS_READY_FOR_SHIPMENT => 'ready_to_ship',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_WAITING_FOR_PAYMENT => [
                Order::STATUS_PAID => 'payment_received',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_PAID => [
                Order::STATUS_IN_PROCESS => 'start_processing',
                Order::STATUS_READY_FOR_SHIPMENT => 'ready_to_ship',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_READY_FOR_SHIPMENT => [
                Order::STATUS_SHIPPED => 'ship',
                Order::STATUS_WAITING_FOR_PAYMENT => 'await_payment',
                Order::STATUS_CANCELED => 'cancel',
            ],
            Order::STATUS_SHIPPED => [
                Order::STATUS_DELIVERED => 'deliver',
                Order::STATUS_WAITING_FOR_PAYMENT => 'await_payment',
                Order::STATUS_REVERSAL => 'reverse',
            ],
            Order::STATUS_DELIVERED => [
                Order::STATUS_PAID => 'payment_received',
                Order::STATUS_WAITING_FOR_PAYMENT => 'await_payment',
                Order::STATUS_REVERSAL => 'reverse',
            ],
        ];

        return $transitionMap[$oldStatus][$newStatus] ?? null;
    }

    /**
     * Validate and set fields when order is dispatched
     */
    private function validateAndSetDispatchedFields(Order $order, ?User $authenticatedUser): void
    {
        // Shipping without a tracking number is allowed (pickup, hand delivery,
        // label arrives later) but logged: the parcel can't be tracked via DHL
        // and the customer gets no carrier updates until a number is added.
        if (empty($order->getTrackingNumber())) {
            $this->logger->warning('Order dispatched without tracking number', [
                'order_id' => $order->getId(),
                'order_number' => $order->getOrderNumber(),
                'dispatched_by' => $authenticatedUser?->getEmail(),
            ]);

            $order->setDispatchedAt(new \DateTime());
            if ($authenticatedUser instanceof User) {
                $order->setDispatchedBy($authenticatedUser);
            }
            return;
        }

        // Auto-fill carrier from delivery type if not explicitly set
        if (empty($order->getTrackingCarrier()) && $order->getDeliveryType()?->getCarrierCode()) {
            $order->setTrackingCarrier(strtolower($order->getDeliveryType()->getCarrierCode()));
        }

        if (empty($order->getTrackingCarrier())) {
            throw new BadRequestHttpException(
                'Tracking carrier is required when dispatching an order. Set it on the delivery type or pass trackingCarrier explicitly.'
            );
        }

        // Validate carrier is one of the allowed values
        $allowedCarriers = ['dhl', 'ups', 'fedex', 'dpd', 'gls', 'other'];
        if (!in_array(strtolower($order->getTrackingCarrier()), $allowedCarriers)) {
            throw new BadRequestHttpException(
                sprintf('Invalid tracking carrier. Allowed values: %s', implode(', ', $allowedCarriers))
            );
        }

        // Auto-generate tracking URL if not provided
        if (empty($order->getTrackingUrl())) {
            $generatedUrl = $order->generateTrackingUrl();
            if ($generatedUrl) {
                $order->setTrackingUrl($generatedUrl);
            }
        }

        // Set dispatched timestamp and user
        $order->setDispatchedAt(new \DateTime());
        if ($authenticatedUser instanceof User) {
            $order->setDispatchedBy($authenticatedUser);
        }

        $this->logger->info('Order dispatched with tracking info', [
            'order_id' => $order->getId(),
            'tracking_number' => $order->getTrackingNumber(),
            'tracking_carrier' => $order->getTrackingCarrier(),
            'tracking_url' => $order->getTrackingUrl(),
            'dispatched_by' => $authenticatedUser?->getEmail()
        ]);
    }

    /**
     * Validate and set fields when order is canceled
     */
    private function validateAndSetCanceledFields(Order $order, ?User $authenticatedUser): void
    {
        if (empty($order->getCancellationReason())) {
            throw new BadRequestHttpException('Cancellation reason is required when canceling an order.');
        }

        // Set canceled timestamp and user
        $order->setCancelledAt(new \DateTime());
        if ($authenticatedUser instanceof User) {
            $order->setCancelledBy($authenticatedUser);
        }

        $this->logger->info('Order canceled', [
            'order_id' => $order->getId(),
            'cancellation_reason' => $order->getCancellationReason(),
            'cancelled_by' => $authenticatedUser?->getEmail()
        ]);
    }
}
