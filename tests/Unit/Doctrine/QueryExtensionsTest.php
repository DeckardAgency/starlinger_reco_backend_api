<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use App\Doctrine\ActiveProductExtension;
use App\Doctrine\ClientOwnershipExtension;
use App\Doctrine\OrderClientExtension;
use App\Entity\Address;
use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\Country;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\Product;
use App\Entity\SupportTicket;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Entity\UserInvitation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The three Doctrine query extensions that scope what a user can load, applied to
 * a real QueryBuilder for every role. Read-only: queries are compiled and run with
 * a row limit, nothing is written.
 */
final class QueryExtensionsTest extends KernelTestCase
{
    private const NON_ADMIN_ROLES = ['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE', 'ROLE_USER_CLIENT_AGENT'];

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    // --- ActiveProductExtension -------------------------------------------------

    public function testCustomersOnlyLoadActiveProducts(): void
    {
        $extension = new ActiveProductExtension($this->security(null, false));

        $collection = $this->qb(Product::class);
        $extension->applyToCollection($collection, new QueryNameGenerator(), Product::class);
        self::assertSame('SELECT o FROM ' . Product::class . ' o WHERE o.isActive = true', $collection->getDQL());
        $this->assertRuns($collection);

        $item = $this->qb(Product::class);
        $extension->applyToItem($item, new QueryNameGenerator(), Product::class, ['id' => 1]);
        self::assertSame('SELECT o FROM ' . Product::class . ' o WHERE o.isActive = true', $item->getDQL());
    }

    public function testAdminsLoadInactiveProductsToo(): void
    {
        $extension = new ActiveProductExtension($this->security(null, true));

        $collection = $this->qb(Product::class);
        $extension->applyToCollection($collection, new QueryNameGenerator(), Product::class);
        $item = $this->qb(Product::class);
        $extension->applyToItem($item, new QueryNameGenerator(), Product::class, ['id' => 1]);

        self::assertSame('SELECT o FROM ' . Product::class . ' o', $collection->getDQL());
        self::assertSame('SELECT o FROM ' . Product::class . ' o', $item->getDQL());
    }

    public function testActiveFilterTouchesNoOtherResource(): void
    {
        $extension = new ActiveProductExtension($this->security(null, false));

        foreach ([Client::class, Address::class, Order::class, User::class] as $class) {
            $qb = $this->qb($class);
            $extension->applyToCollection($qb, new QueryNameGenerator(), $class);
            self::assertSame("SELECT o FROM $class o", $qb->getDQL(), $class);
        }
    }

    // --- OrderClientExtension ---------------------------------------------------

    /** @return iterable<string, array{class-string, string, string}> class, joins, alias of the order */
    public static function orderFamily(): iterable
    {
        yield 'order' => [Order::class, '', 'o'];
        yield 'order item' => [OrderItem::class, ' INNER JOIN o.orderRef oce_o', 'oce_o'];
        yield 'order log' => [OrderLog::class, ' INNER JOIN o.order oce_o', 'oce_o'];
        yield 'tracking event' => [TrackingEvent::class, ' INNER JOIN o.orderRef oce_o', 'oce_o'];
    }

    /** @param class-string $class */
    #[DataProvider('orderFamily')]
    public function testOrderFamilyIsScopedToTheCompanyTheOrderBelongsToForEveryNonAdminRole(string $class, string $joins, string $order): void
    {
        foreach (self::NON_ADMIN_ROLES as $role) {
            $extension = new OrderClientExtension($this->security($this->user(8, [$role], 31)));

            foreach (['collection', 'item'] as $kind) {
                $qb = $this->qb($class);
                $kind === 'collection'
                    ? $extension->applyToCollection($qb, new QueryNameGenerator(), $class)
                    : $extension->applyToItem($qb, new QueryNameGenerator(), $class, ['id' => 1]);

                // Drafts are their creator's; placed orders belong to the company stored on the
                // order, never to the placing user's current company.
                self::assertSame(
                    "SELECT o FROM $class o$joins WHERE (($order.isDraft = true AND IDENTITY($order.user) = :oce_user)"
                    . " OR ($order.isDraft = false AND IDENTITY($order.client) = :oce_client))",
                    $qb->getDQL(),
                    "$role $kind"
                );
                self::assertSame(['oce_client' => 31, 'oce_user' => 8], $this->parameters($qb), "$role $kind");
            }
            $this->assertRuns($qb);
        }
    }

    /** @param class-string $class */
    #[DataProvider('orderFamily')]
    public function testAgentCompanyAlsoSeesWhatItPlacedForTheCustomersItStillManages(string $class, string $joins, string $order): void
    {
        $extension = new OrderClientExtension($this->security($this->agent()));
        $qb = $this->qb($class);

        $extension->applyToCollection($qb, new QueryNameGenerator(), $class);

        self::assertSame(
            "SELECT o FROM $class o$joins WHERE (($order.isDraft = true AND IDENTITY($order.user) = :oce_user)"
            . " OR ($order.isDraft = false AND (IDENTITY($order.client) = :oce_client"
            . " OR (IDENTITY($order.placedByClient) = :oce_client AND IDENTITY($order.client) IN (:oce_managed)))))",
            $qb->getDQL()
        );
        self::assertSame(['oce_client' => 31, 'oce_managed' => [40, 41], 'oce_user' => 8], $this->parameters($qb));
        $this->assertRuns($qb);
    }

    /** @param class-string $class */
    #[DataProvider('orderFamily')]
    public function testUserWithoutAClientOnlyLoadsTheirOwnOrdersThatBelongToNoCompany(string $class, string $joins, string $order): void
    {
        $extension = new OrderClientExtension($this->security($this->user(8, ['ROLE_CLIENT'], null)));
        $qb = $this->qb($class);

        $extension->applyToCollection($qb, new QueryNameGenerator(), $class);

        self::assertSame(
            "SELECT o FROM $class o$joins WHERE (($order.isDraft = true AND IDENTITY($order.user) = :oce_user)"
            . " OR ($order.isDraft = false AND IDENTITY($order.user) = :oce_user AND $order.client IS NULL))",
            $qb->getDQL()
        );
        self::assertSame(['oce_user' => 8], $this->parameters($qb));
        $this->assertRuns($qb);
    }

    /** @param class-string $class */
    #[DataProvider('orderFamily')]
    public function testAdminLoadsEveryClientsOrderFamily(string $class): void
    {
        $extension = new OrderClientExtension($this->security($this->user(1, ['ROLE_ADMIN'], null)));
        $qb = $this->qb($class);

        $extension->applyToCollection($qb, new QueryNameGenerator(), $class);
        $extension->applyToItem($qb, new QueryNameGenerator(), $class, ['id' => 1]);

        self::assertSame("SELECT o FROM $class o", $qb->getDQL());
    }

    public function testOrderScopeLeavesOtherResourcesAndAnonymousQueriesAlone(): void
    {
        $extension = new OrderClientExtension($this->security($this->user(8, ['ROLE_CLIENT'], 31)));
        foreach ([Product::class, Client::class, Address::class, User::class] as $class) {
            $qb = $this->qb($class);
            $extension->applyToCollection($qb, new QueryNameGenerator(), $class);
            self::assertSame("SELECT o FROM $class o", $qb->getDQL(), $class);
        }

        $anonymous = new OrderClientExtension($this->security(null));
        $qb = $this->qb(Order::class);
        $anonymous->applyToCollection($qb, new QueryNameGenerator(), Order::class);
        self::assertSame('SELECT o FROM ' . Order::class . ' o', $qb->getDQL(), 'the firewall, not this extension, stops anonymous callers');
    }

    // --- ClientOwnershipExtension -----------------------------------------------

    /** @return iterable<string, array{class-string}> */
    public static function clientOwned(): iterable
    {
        yield 'address' => [Address::class];
        yield 'client product price' => [ClientProductPrice::class];
        yield 'user' => [User::class];
        yield 'invitation' => [UserInvitation::class];
    }

    /** @param class-string $class */
    #[DataProvider('clientOwned')]
    public function testClientOwnedRowsAreScopedToTheUsersClient(string $class): void
    {
        foreach (['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE'] as $role) {
            $extension = new ClientOwnershipExtension($this->security($this->user(8, [$role], 31)));

            foreach ([new GetCollection(), new Get(), new Put(), new Patch(), new Delete(), null] as $operation) {
                $qb = $this->qb($class);
                $operation instanceof GetCollection || $operation === null
                    ? $extension->applyToCollection($qb, new QueryNameGenerator(), $class, $operation)
                    : $extension->applyToItem($qb, new QueryNameGenerator(), $class, ['id' => 1], $operation);

                $label = $role . ' ' . ($operation ? $operation::class : 'no operation');
                self::assertSame("SELECT o FROM $class o WHERE IDENTITY(o.client) = :co_client_id", $qb->getDQL(), $label);
                self::assertSame(['co_client_id' => 31], $this->parameters($qb), $label);
            }
            $this->assertRuns($qb);
        }
    }

    /** @param class-string $class */
    #[DataProvider('clientOwned')]
    public function testUserWithoutAClientLoadsNoClientOwnedRows(string $class): void
    {
        $extension = new ClientOwnershipExtension($this->security($this->user(8, ['ROLE_CLIENT_ADMIN'], null)));
        $qb = $this->qb($class);

        $extension->applyToCollection($qb, new QueryNameGenerator(), $class, new GetCollection());

        self::assertSame("SELECT o FROM $class o WHERE 1 = 0", $qb->getDQL());
        self::assertSame([], (clone $qb)->select('o.id')->getQuery()->getScalarResult());
    }

    public function testAgentReadsAddressesOfItsOwnAndItsManagedClients(): void
    {
        $agent = $this->agent();
        $extension = new ClientOwnershipExtension($this->security($agent));

        foreach ([new GetCollection(), new Get()] as $operation) {
            $qb = $this->qb(Address::class);
            $operation instanceof GetCollection
                ? $extension->applyToCollection($qb, new QueryNameGenerator(), Address::class, $operation)
                : $extension->applyToItem($qb, new QueryNameGenerator(), Address::class, ['id' => 1], $operation);

            self::assertSame('SELECT o FROM ' . Address::class . ' o WHERE IDENTITY(o.client) IN (:co_client_ids)', $qb->getDQL());
            self::assertSame(['co_client_ids' => [31, 40, 41]], $this->parameters($qb));
        }
        $this->assertRuns($qb);
    }

    public function testAgentWritesOnlyAddressesOfItsOwnClient(): void
    {
        $extension = new ClientOwnershipExtension($this->security($this->agent()));

        foreach ([new Put(), new Patch(), new Delete(), null] as $operation) {
            $qb = $this->qb(Address::class);
            $extension->applyToItem($qb, new QueryNameGenerator(), Address::class, ['id' => 1], $operation);

            self::assertSame('SELECT o FROM ' . Address::class . ' o WHERE IDENTITY(o.client) = :co_client_id', $qb->getDQL());
            self::assertSame(['co_client_id' => 31], $this->parameters($qb));
        }
    }

    public function testAgentWideningDoesNotApplyToOtherClientOwnedResources(): void
    {
        $extension = new ClientOwnershipExtension($this->security($this->agent()));

        foreach ([ClientProductPrice::class, User::class, UserInvitation::class] as $class) {
            $qb = $this->qb($class);
            $extension->applyToCollection($qb, new QueryNameGenerator(), $class, new GetCollection());

            self::assertSame(['co_client_id' => 31], $this->parameters($qb), $class);
        }
    }

    public function testAgentRoleWithoutTheCompanyFlagAndFlagWithoutTheRoleStayOnTheOwnClient(): void
    {
        $roleOnly = $this->agent();
        $roleOnly->getClient()->setIsClientAgent(false);
        $flagOnly = $this->agent();
        $flagOnly->setRoles(['ROLE_CLIENT']);

        foreach ([$roleOnly, $flagOnly] as $user) {
            $qb = $this->qb(Address::class);
            (new ClientOwnershipExtension($this->security($user)))
                ->applyToCollection($qb, new QueryNameGenerator(), Address::class, new GetCollection());

            self::assertSame(['co_client_id' => 31], $this->parameters($qb));
        }
    }

    public function testClientRowsAreScopedToTheOwnCompanyAndAnAgentReadsItsManagedOnes(): void
    {
        $extension = new ClientOwnershipExtension($this->security($this->user(8, ['ROLE_CLIENT'], 31)));
        $own = 'SELECT o FROM ' . Client::class . ' o WHERE o.id = :co_client_id';

        $collection = $this->qb(Client::class);
        $extension->applyToCollection($collection, new QueryNameGenerator(), Client::class, new GetCollection());
        self::assertSame($own, $collection->getDQL());
        self::assertSame(['co_client_id' => 31], $this->parameters($collection));
        $this->assertRuns($collection);

        // Items too: another company answers like a missing id.
        foreach ([new Get(), new Patch()] as $operation) {
            $item = $this->qb(Client::class);
            $extension->applyToItem($item, new QueryNameGenerator(), Client::class, ['id' => 1], $operation);
            self::assertSame($own, $item->getDQL(), $operation::class);
            self::assertSame(['co_client_id' => 31], $this->parameters($item));
        }

        // An agent's GET of an item (the IRI resolution of onBehalfOfClient) reaches the managed companies.
        $agent = new ClientOwnershipExtension($this->security($this->agent()));
        $read = $this->qb(Client::class);
        $agent->applyToItem($read, new QueryNameGenerator(), Client::class, ['id' => 40], new Get());
        self::assertSame('SELECT o FROM ' . Client::class . ' o WHERE o.id IN (:co_client_ids)', $read->getDQL());
        self::assertSame(['co_client_ids' => [31, 40, 41]], $this->parameters($read));
        $this->assertRuns($read);

        $write = $this->qb(Client::class);
        $agent->applyToItem($write, new QueryNameGenerator(), Client::class, ['id' => 40], new Patch());
        self::assertSame($own, $write->getDQL(), 'writes stay on the own company');

        $agentList = $this->qb(Client::class);
        $agent->applyToCollection($agentList, new QueryNameGenerator(), Client::class, new GetCollection());
        self::assertSame($own, $agentList->getDQL(), 'the collection stays on the own company');

        $orphan = new ClientOwnershipExtension($this->security($this->user(8, ['ROLE_CLIENT'], null)));
        foreach (['collection' => true, 'item' => false] as $label => $isCollection) {
            $none = $this->qb(Client::class);
            $isCollection
                ? $orphan->applyToCollection($none, new QueryNameGenerator(), Client::class, new GetCollection())
                : $orphan->applyToItem($none, new QueryNameGenerator(), Client::class, ['id' => 1], new Get());
            self::assertSame('SELECT o FROM ' . Client::class . ' o WHERE 1 = 0', $none->getDQL(), $label);
        }
    }

    public function testSupportTicketsAreScopedThroughTheirAuthor(): void
    {
        $extension = new ClientOwnershipExtension($this->security($this->user(8, ['ROLE_CLIENT'], 31)));
        $qb = $this->qb(SupportTicket::class);
        $extension->applyToCollection($qb, new QueryNameGenerator(), SupportTicket::class, new GetCollection());

        self::assertSame(
            'SELECT o FROM ' . SupportTicket::class . ' o INNER JOIN o.user co_user WHERE IDENTITY(co_user.client) = :co_client_id',
            $qb->getDQL()
        );
        self::assertSame(['co_client_id' => 31], $this->parameters($qb));
        $this->assertRuns($qb);

        $loner = $this->user(8, ['ROLE_CLIENT'], null);
        $own = $this->qb(SupportTicket::class);
        (new ClientOwnershipExtension($this->security($loner)))
            ->applyToItem($own, new QueryNameGenerator(), SupportTicket::class, ['id' => 1], new Get());
        self::assertSame('SELECT o FROM ' . SupportTicket::class . ' o WHERE o.user = :co_user', $own->getDQL());
        self::assertSame(['co_user' => $loner], $this->parameters($own));
    }

    public function testAdminAndAnonymousQueriesAndUnrelatedResourcesAreNotScoped(): void
    {
        $classes = [Address::class, ClientProductPrice::class, User::class, UserInvitation::class, Client::class, SupportTicket::class];

        foreach ([$this->user(1, ['ROLE_ADMIN'], 31), null] as $user) {
            $extension = new ClientOwnershipExtension($this->security($user));
            foreach ($classes as $class) {
                $qb = $this->qb($class);
                $extension->applyToCollection($qb, new QueryNameGenerator(), $class, new GetCollection());
                self::assertSame("SELECT o FROM $class o", $qb->getDQL(), $class);
            }
        }

        $extension = new ClientOwnershipExtension($this->security($this->user(8, ['ROLE_CLIENT'], 31)));
        foreach ([Product::class, Country::class, Order::class] as $class) {
            $qb = $this->qb($class);
            $extension->applyToCollection($qb, new QueryNameGenerator(), $class, new GetCollection());
            self::assertSame("SELECT o FROM $class o", $qb->getDQL(), $class);
        }
    }

    // --- helpers ----------------------------------------------------------------

    /** @param class-string $class */
    private function qb(string $class): QueryBuilder
    {
        return $this->em->getRepository($class)->createQueryBuilder('o');
    }

    private function security(?User $user, ?bool $isAdmin = null): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $attribute === 'ROLE_ADMIN'
                && ($isAdmin ?? ($user !== null && in_array('ROLE_ADMIN', $user->getRoles(), true)))
        );

        return $security;
    }

    /** @param string[] $roles */
    private function user(int $id, array $roles, ?int $clientId): User
    {
        $user = (new User())->setId($id)->setEmail('user' . $id . '@example.test');
        $user->setRoles($roles);
        $user->setClient($clientId !== null ? (new Client())->setId($clientId)->setName('Client ' . $clientId) : null);

        return $user;
    }

    private function agent(): User
    {
        $agent = $this->user(8, ['ROLE_USER_CLIENT_AGENT'], 31);
        $agent->getClient()
            ->setIsClientAgent(true)
            ->addManagedClient((new Client())->setId(40)->setName('Managed 40'))
            ->addManagedClient((new Client())->setId(41)->setName('Managed 41'));

        return $agent;
    }

    /** @return array<string, mixed> */
    private function parameters(QueryBuilder $qb): array
    {
        $parameters = [];
        foreach ($qb->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter->getValue();
        }

        return $parameters;
    }

    /** The generated DQL compiles and the database accepts it. */
    private function assertRuns(QueryBuilder $qb): void
    {
        $rows = (clone $qb)->select('o.id')->setMaxResults(1)->getQuery()->getScalarResult();

        self::assertLessThanOrEqual(1, count($rows));
    }
}
