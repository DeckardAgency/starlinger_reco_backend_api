<?php

namespace App\Service;

use ApiPlatform\Metadata\Exception\ExceptionInterface as ApiPlatformException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Post;
use App\Entity\Address;
use App\Entity\Client;
use App\Entity\DeliveryType;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\PaymentType;
use App\Entity\Product;
use App\Entity\User;
use App\Exception\CartChangedException;
use App\Exception\ProductsUnavailableException;
use App\Security\ClientAgentAuthorization;
use App\State\Processor\OrderPriceProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * `POST /api/v1/orders/checkout`: turns one (possibly mixed-client) cart into
 * ONE order per client, all-or-nothing.
 *
 * A client agent's cart may hold lines for several managed clients, each to be
 * shipped to that client's own address. The payload groups the lines per client:
 *
 *   { isDraft, customerReference, notes, paymentType, deliveryType,
 *     groups: [ { onBehalfOfClient: IRI|null (null = own company),
 *                 shippingAddressId, billingAddressId|null,
 *                 items: [ { product: IRI, quantity } ] } ] }
 *
 * Each group becomes an Order whose order- and item-level onBehalfOfClient is
 * the group's client, and which runs through OrderPriceProcessor exactly like a
 * single `POST /orders`: user binding, agent authorisation, pricing, tax,
 * purchase-limit debit, persistence. The batch runs in ONE DB transaction, so a
 * failing group (limit exceeded, foreign address, not an authorised agent, and so on)
 * rolls back every order and every debit and the caller gets that group's error.
 * OrderCreatedMessages are dispatched only after the commit (the processor is
 * told to defer them). All orders of one call share a `checkoutReference`.
 *
 * What the webshop adds to a placement (not to drafts):
 *  - `cartKey` (UUID of the cart): one order per cart. A user's second checkout of
 *    the same cart (lost response, second tab) returns the orders placed from it
 *    instead of placing them again. Race-safe through a MySQL named lock on
 *    user + cart key held around the look-up and the creation;
 *  - `groups[].expectedTotal`, the total the checkout showed for that order (net
 *    lines + delivery): an order that costs anything else now is refused with a 409
 *    listing what it costs (CartChangedException), before any budget is debited.
 * Products that can no longer be ordered (deleted, inactive, out of stock) are named
 * all at once in one 422 (ProductsUnavailableException), across all groups.
 */
final class OrderCheckoutService
{
    /** Serialization groups of each order in the response (POST /orders response + line details). */
    public const NORMALIZATION_GROUPS = ['order:read', 'order:item', 'order_item:read'];

    private const REFERENCE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /** MySQL named lock per user and cart (GET_LOCK names are at most 64 characters). */
    private const CART_LOCK_PREFIX = 'reco_checkout_';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly IriConverterInterface $iriConverter,
        private readonly ClientAgentAuthorization $agentAuth,
        private readonly OrderPriceProcessor $orderPriceProcessor,
        private readonly ValidatorInterface $validator,
        private readonly NormalizerInterface $normalizer,
        private readonly LoggerInterface $logger,
        // API Platform's router matches an IRI as a GET, whatever the current request is.
        #[Autowire(service: 'api_platform.router')]
        private readonly RouterInterface $iriRouter,
        #[Autowire('%app.checkout_lock_wait_seconds%')]
        private readonly int $cartLockWaitSeconds = 10,
    ) {
    }

    /**
     * @param array<string, mixed> $payload the decoded request body
     *
     * @throws BadRequestHttpException      invalid payload, foreign address, duplicate client, limit exceeded
     * @throws AccessDeniedHttpException    caller may not act on behalf of a group's client
     * @throws ProductsUnavailableException products that can no longer be ordered (all of them)
     * @throws CartChangedException         an order costs something else than the checkout showed
     * @throws ConflictHttpException        the same cart is being placed by another request right now
     */
    public function checkout(array $payload): CheckoutResult
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $isDraft = $this->readBool($payload, 'isDraft');
        // Drafts are not deduplicated: saving one never charges anything.
        $cartKey = $isDraft ? null : $this->readCartKey($payload);

        if ($cartKey === null) {
            return $this->place($payload, $user, $isDraft, null);
        }

        // Look-up and creation under one lock per user and cart: a second request for
        // the same cart waits here until the first has committed, then finds its orders.
        $lock = $this->lockCart($user, $cartKey);
        try {
            $placed = $this->em->getRepository(Order::class)->findBy(['user' => $user, 'cartKey' => $cartKey], ['id' => 'ASC']);
            if ($placed !== []) {
                $this->logger->info('Checkout repeated: returning the orders already placed from this cart', [
                    'user' => $user->getEmail(),
                    'order_ids' => array_map(static fn (Order $o): ?int => $o->getId(), $placed),
                ]);

                return new CheckoutResult($this->responseBody((string) $placed[0]->getCheckoutReference(), $placed), false);
            }

            return $this->place($payload, $user, false, $cartKey);
        } finally {
            $this->unlockCart($lock);
        }
    }

    /**
     * Builds one order per group, then prices, debits and stores them all in one transaction.
     *
     * @param array<string, mixed> $payload
     */
    private function place(array $payload, User $user, bool $isDraft, ?string $cartKey): CheckoutResult
    {
        $customerReference = $this->readNullableString($payload, 'customerReference');
        $notes = $this->readNullableString($payload, 'notes');
        $paymentType = $this->resolveIri($payload['paymentType'] ?? null, PaymentType::class, 'paymentType');
        $deliveryType = $this->resolveIri($payload['deliveryType'] ?? null, DeliveryType::class, 'deliveryType');

        $groups = $payload['groups'] ?? null;
        if (!is_array($groups) || $groups === [] || !array_is_list($groups)) {
            throw new BadRequestHttpException('"groups" must be a non-empty array of {onBehalfOfClient, shippingAddressId, billingAddressId, items}.');
        }

        $checkoutReference = $this->generateCheckoutReference();

        // Build and validate every order BEFORE touching the database: cheap
        // failures (bad IRIs, foreign addresses, duplicate clients, forbidden
        // delegation) never start a transaction.
        $orders = [];
        $expectedTotals = [];
        $unavailable = [];
        $seenClients = [];
        foreach ($groups as $index => $group) {
            $label = sprintf('groups[%d]', $index);
            if (!is_array($group)) {
                throw new BadRequestHttpException($label . ' must be an object.');
            }

            $onBehalfOf = $this->resolveIri($group['onBehalfOfClient'] ?? null, Client::class, $label . '.onBehalfOfClient');
            // Explicit (not stripped like a stray field on POST /orders): grouping
            // per client is the whole point of this endpoint, so a caller who may
            // not delegate gets a 403 rather than an order for the wrong company.
            $this->agentAuth->assertCanActFor($user, $onBehalfOf);

            $client = $onBehalfOf ?? $user->getClient();
            if ($client === null) {
                throw new BadRequestHttpException($label . ': your account is not linked to a company; set onBehalfOfClient.');
            }
            // Agent companies never buy for themselves: a group without a customer
            // would be an order for the agent company (OrderPriceProcessor enforces
            // the same per item; this names the group).
            if ($onBehalfOf === null && $client->getIsClientAgent() && !$this->security->isGranted('ROLE_ADMIN')) {
                throw new BadRequestHttpException(
                    $label . ': agent companies order on behalf of their customers; set onBehalfOfClient to the customer.'
                );
            }
            if (isset($seenClients[$client->getId()])) {
                throw new BadRequestHttpException(sprintf(
                    '%s: client "%s" appears in more than one group; merge its items into one group.',
                    $label,
                    $client->getName()
                ));
            }
            $seenClients[$client->getId()] = true;

            // Status is set here as well as in the processor (which only forces it
            // for non-admins): an admin batch must not keep the entity default.
            $order = (new Order())
                ->setUser($user)
                ->setIsDraft($isDraft)
                ->setStatus($isDraft ? Order::STATUS_DRAFT : Order::STATUS_NEW)
                ->setOnBehalfOfClient($onBehalfOf)
                ->setCustomerReference($customerReference)
                ->setNotes($notes)
                ->setPaymentType($paymentType)
                ->setDeliveryType($deliveryType)
                ->setCheckoutReference($checkoutReference)
                ->setCartKey($cartKey);

            $this->applyAddresses($order, $group, $client, $isDraft, $label);
            array_push($unavailable, ...$this->addItems($order, $group['items'] ?? null, $onBehalfOf, $isDraft, $label));
            $this->assertValid($order, $label);

            $orders[] = $order;
            $expectedTotals[] = $isDraft ? null : $this->readExpectedTotal($group, $label);
        }

        // Every line that can no longer be ordered, of every group, in one answer.
        if ($unavailable !== []) {
            throw new ProductsUnavailableException($unavailable);
        }

        $this->persistAtomically($orders, $expectedTotals, $user);

        $this->dispatchCreatedMessages($orders, $user);

        return new CheckoutResult($this->responseBody($checkoutReference, $orders), true);
    }

    /**
     * @param Order[] $orders
     *
     * @return array{checkoutReference: string, orders: list<array<string, mixed>>}
     */
    private function responseBody(string $checkoutReference, array $orders): array
    {
        return [
            'checkoutReference' => $checkoutReference,
            'orders' => array_values(array_map(
                fn (Order $order): array => (array) $this->normalizer->normalize($order, 'jsonld', ['groups' => self::NORMALIZATION_GROUPS]),
                $orders
            )),
        ];
    }

    /**
     * Run every order through OrderPriceProcessor inside ONE transaction.
     *
     * The processor's own purchase-limit debit uses $conn->transactional() and
     * the ORM flush uses beginTransaction()/commit(); with `use_savepoints: true`
     * (config/packages/doctrine.yaml) both nest as SAVEPOINTs inside ours, so a
     * failure in group N rolls back groups 1..N-1 too (orders AND debits).
     *
     * An order that costs something else than the checkout showed stops before its
     * debit (CartChangedException); the other groups are still priced, so the answer
     * names every changed order and the customer reviews the cart once. Price changes
     * are reported before any other error of a later group: that error is about
     * amounts the customer has not seen yet.
     *
     * @param Order[]           $orders
     * @param array<?float>     $expectedTotals per order: the total the checkout showed, null = not checked
     */
    private function persistAtomically(array $orders, array $expectedTotals, User $user): void
    {
        // Synthetic POST so the processor binds the user, forces status
        // new/draft and dispatches nothing (deferred), as for POST /orders.
        $operation = new Post(uriTemplate: '/orders/checkout', name: 'order_checkout');

        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $changed = [];
            foreach ($orders as $index => $order) {
                $context = [OrderPriceProcessor::CONTEXT_DEFER_MESSAGES => true];
                if (($expectedTotals[$index] ?? null) !== null) {
                    $context[OrderPriceProcessor::CONTEXT_EXPECTED_TOTAL] = $expectedTotals[$index];
                }
                try {
                    $this->orderPriceProcessor->process($order, $operation, [], $context);
                } catch (CartChangedException $e) {
                    $changed[$index] = $e;
                } catch (\Throwable $e) {
                    if ($changed === []) {
                        throw $e;
                    }
                    break;
                }
            }
            if ($changed !== []) {
                throw CartChangedException::forGroups($changed);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->warning('Checkout rolled back; no order was created', [
                'user' => $user->getEmail(),
                'groups' => count($orders),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->logger->info('Checkout committed', [
            'user' => $user->getEmail(),
            'checkout_reference' => $orders[0]->getCheckoutReference(),
            'order_ids' => array_map(static fn (Order $o): ?int => $o->getId(), $orders),
        ]);
    }

    /**
     * MySQL named lock on user + cart, waiting up to app.checkout_lock_wait_seconds for
     * a checkout of the same cart that is still running. Chosen over a unique key:
     * the second request must not fail but answer with the first one's orders, and it
     * can only see them once the first has committed; a unique-key clash would surface
     * in the middle of the second request's flush (after its budget debit) and close
     * the EntityManager. The lock lives in the database every web server shares and is
     * freed by MySQL if the connection dies.
     *
     * @return string the lock's name, for unlockCart()
     */
    private function lockCart(User $user, string $cartKey): string
    {
        $name = self::CART_LOCK_PREFIX . $user->getId() . '_' . md5($cartKey);
        $acquired = $this->em->getConnection()->fetchOne(
            'SELECT GET_LOCK(:name, :wait)',
            ['name' => $name, 'wait' => $this->cartLockWaitSeconds]
        );
        if ($acquired === null || $acquired === false) {
            throw new \RuntimeException('The cart could not be locked for the checkout.');
        }
        if ((int) $acquired !== 1) {
            throw new ConflictHttpException('This order is already being placed. Please check your orders before you try again.');
        }

        return $name;
    }

    private function unlockCart(string $name): void
    {
        try {
            $this->em->getConnection()->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
        } catch (\Throwable $e) {
            // MySQL frees it with the connection at the latest.
            $this->logger->warning('Could not release the checkout lock', ['lock' => $name, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The notification OrderPriceProcessor would have queued per order, sent
     * only now that every order is committed.
     *
     * @param Order[] $orders
     */
    private function dispatchCreatedMessages(array $orders, User $user): void
    {
        $modifiedBy = [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'fullName' => $user->getFullName(),
        ];

        foreach ($orders as $order) {
            if ($order->isDraft()) {
                continue; // drafts never notify (same as the processor)
            }
            $this->orderPriceProcessor->dispatchOrderCreated($order, $modifiedBy, 'checkout');
        }
    }

    /**
     * Shipping: required unless draft; must be an active delivery address of the
     * group's client. Billing: optional; defaults to the client's first active
     * billing address (text stays null when it has none).
     *
     * @param array<string, mixed> $group
     */
    private function applyAddresses(Order $order, array $group, Client $client, bool $isDraft, string $label): void
    {
        $shippingId = $this->readNullableInt($group, 'shippingAddressId', $label);
        $billingId = $this->readNullableInt($group, 'billingAddressId', $label);

        if ($shippingId === null) {
            if (!$isDraft) {
                throw new BadRequestHttpException(sprintf('%s: shippingAddressId is required for client "%s".', $label, $client->getName()));
            }
        } else {
            $shipping = $this->em->find(Address::class, $shippingId);
            if ($shipping === null || !$this->belongsTo($shipping, $client) || !$shipping->getIsDelivery() || !$shipping->getIsActive()) {
                throw new BadRequestHttpException(sprintf(
                    '%s: shippingAddressId %d is not an active delivery address of client "%s".',
                    $label,
                    $shippingId,
                    $client->getName()
                ));
            }
            $order->setShippingAddressId($shipping->getId());
            $order->setShippingAddress($shipping->getFullAddress());
        }

        if ($billingId !== null) {
            $billing = $this->em->find(Address::class, $billingId);
            if ($billing === null || !$this->belongsTo($billing, $client) || !$billing->getIsBilling() || !$billing->getIsActive()) {
                throw new BadRequestHttpException(sprintf(
                    '%s: billingAddressId %d is not an active billing address of client "%s".',
                    $label,
                    $billingId,
                    $client->getName()
                ));
            }
        } else {
            $billing = $this->em->getRepository(Address::class)->findOneBy(
                ['client' => $client, 'isBilling' => true, 'isActive' => true],
                ['id' => 'ASC']
            );
        }
        if ($billing !== null) {
            $order->setBillingAddress($billing->getFullAddress());
        }
    }

    private function belongsTo(Address $address, Client $client): bool
    {
        return $address->getClient()?->getId() === $client->getId();
    }

    /**
     * Adds the group's lines. A line whose product can no longer be ordered is not
     * added but returned, so the caller can name every such line of the checkout at
     * once: deleted, inactive (hidden from the shop) or, when placing, out of stock.
     * Admins may order inactive and out-of-stock products, as on POST /orders.
     *
     * @param mixed $items the group's "items" value, expected list<{product: IRI, quantity: int}>
     *
     * @return list<array{productId: int, partNo: ?string, name: ?string}> the unavailable lines
     */
    private function addItems(Order $order, mixed $items, ?Client $onBehalfOf, bool $isDraft, string $label): array
    {
        if (!is_array($items) || $items === [] || !array_is_list($items)) {
            throw new BadRequestHttpException($label . '.items must be a non-empty array of {product, quantity}.');
        }

        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        $unavailable = [];
        foreach ($items as $i => $item) {
            $itemLabel = sprintf('%s.items[%d]', $label, $i);
            if (!is_array($item)) {
                throw new BadRequestHttpException($itemLabel . ' must be an object.');
            }

            [$productId, $product] = $this->resolveProduct($item['product'] ?? null, $itemLabel . '.product');

            $quantity = $item['quantity'] ?? null;
            if (!is_int($quantity)) {
                // Tolerate "2" / 2.0 (form inputs), reject anything else.
                if (!is_numeric($quantity) || (string) (int) $quantity !== ltrim((string) $quantity, '+')) {
                    throw new BadRequestHttpException($itemLabel . '.quantity must be a positive integer.');
                }
                $quantity = (int) $quantity;
            }
            if ($quantity < 1) {
                throw new BadRequestHttpException($itemLabel . '.quantity must be a positive integer.');
            }

            if ($product === null) {
                $unavailable[] = ['productId' => $productId, 'partNo' => null, 'name' => null];
                continue;
            }
            if (!$isAdmin && (!$product->getIsActive() || (!$isDraft && !$product->getInStock()))) {
                $unavailable[] = ProductsUnavailableException::describe($product);
                continue;
            }

            $orderItem = (new OrderItem())
                ->setProduct($product)
                ->setQuantity($quantity)
                ->setOnBehalfOfClient($onBehalfOf);
            $order->addItem($orderItem);
        }

        return $unavailable;
    }

    /**
     * A line's product, looked up by the id in its IRI. Not through the IRI converter:
     * that hides inactive products from customers ("Item not found"), and such a line
     * must be reported as no longer available instead.
     *
     * @return array{0: int, 1: ?Product} the product id and the product, null when it no longer exists
     */
    private function resolveProduct(mixed $iri, string $field): array
    {
        if ($iri === null || $iri === '') {
            throw new BadRequestHttpException($field . ' is required.');
        }
        if (!is_string($iri)) {
            throw new BadRequestHttpException(sprintf('%s must be an IRI string (e.g. "/api/v1/products/1").', $field));
        }

        try {
            $route = $this->iriRouter->match($iri);
        } catch (RoutingException $e) {
            throw new BadRequestHttpException(sprintf('%s: unknown resource "%s".', $field, $iri), $e);
        }

        $id = $route['id'] ?? null;
        if (($route['_api_resource_class'] ?? null) !== Product::class || !is_string($id) || !ctype_digit($id)) {
            throw new BadRequestHttpException(sprintf('%s must reference a Product, "%s" is not one.', $field, $iri));
        }

        return [(int) $id, $this->em->find(Product::class, (int) $id)];
    }

    /**
     * Entity constraints (e.g. customerReference length) that the API Platform
     * validator would have applied on POST /orders. Reported as 400 with the
     * group label so the caller knows which order is wrong.
     */
    private function assertValid(Order $order, string $label): void
    {
        $violations = $this->validator->validate($order);
        if (count($violations) === 0) {
            return;
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        throw new BadRequestHttpException(sprintf('%s: %s', $label, implode(' ', $messages)));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null null when $iri is null/empty
     */
    private function resolveIri(mixed $iri, string $class, string $field): ?object
    {
        if ($iri === null || $iri === '') {
            return null;
        }
        if (!is_string($iri)) {
            throw new BadRequestHttpException(sprintf('%s must be an IRI string (e.g. "/api/v1/%ss/1").', $field, strtolower((new \ReflectionClass($class))->getShortName())));
        }

        try {
            $resource = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => true]);
        } catch (ApiPlatformException $e) {
            throw new BadRequestHttpException(sprintf('%s: unknown resource "%s".', $field, $iri), $e);
        }

        if (!$resource instanceof $class) {
            throw new BadRequestHttpException(sprintf(
                '%s must reference a %s, "%s" is not one.',
                $field,
                (new \ReflectionClass($class))->getShortName(),
                $iri
            ));
        }

        return $resource;
    }

    /**
     * The cart's key (a UUID), or null when the caller sends none.
     *
     * @param array<string, mixed> $payload
     */
    private function readCartKey(array $payload): ?string
    {
        $value = $payload['cartKey'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new BadRequestHttpException('"cartKey" must be a UUID or null.');
        }

        return strtolower($value);
    }

    /**
     * The total the checkout showed for this group (net lines + delivery), or null
     * when the caller sends none (then nothing is compared).
     *
     * @param array<string, mixed> $group
     */
    private function readExpectedTotal(array $group, string $label): ?float
    {
        $value = $group['expectedTotal'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new BadRequestHttpException($label . '.expectedTotal must be a number or null.');
        }

        return (float) $value;
    }

    /** @param array<string, mixed> $data */
    private function readBool(array $data, string $key): bool
    {
        $value = $data[$key] ?? false;
        if (!is_bool($value)) {
            throw new BadRequestHttpException(sprintf('"%s" must be a boolean.', $key));
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function readNullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new BadRequestHttpException(sprintf('"%s" must be a string or null.', $key));
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function readNullableInt(array $data, string $key, string $label): ?int
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new BadRequestHttpException(sprintf('%s.%s must be a positive integer id or null.', $label, $key));
        }

        return $value;
    }

    /** e.g. "CHK-20261018-A1B2C3": one per request, shared by all its orders. */
    private function generateCheckoutReference(): string
    {
        $suffix = '';
        $max = strlen(self::REFERENCE_ALPHABET) - 1;
        for ($i = 0; $i < 6; $i++) {
            $suffix .= self::REFERENCE_ALPHABET[random_int(0, $max)];
        }

        return sprintf('CHK-%s-%s', (new \DateTimeImmutable())->format('Ymd'), $suffix);
    }
}
