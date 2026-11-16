<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security\Voter;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\OrderInfoMessage;
use App\Entity\OrderInfoRequest;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Security\Voter\OrderAccessVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * OrderAccessVoter (OWN_ORDER): tenant ownership of an order and of everything
 * hanging off it (items, info requests, info messages).
 */
final class OrderAccessVoterTest extends TestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;
    private const ABSTAIN = VoterInterface::ACCESS_ABSTAIN;

    private Client $companyA;
    private Client $companyB;

    protected function setUp(): void
    {
        $this->companyA = (new Client())->setId(1)->setName('A');
        $this->companyB = (new Client())->setId(2)->setName('B');
    }

    /** @return iterable<string, array{string}> */
    public static function subjects(): iterable
    {
        yield 'order' => ['order'];
        yield 'order item' => ['item'];
        yield 'info request' => ['request'];
        yield 'info message' => ['message'];
    }

    #[DataProvider('subjects')]
    public function testAdminIsGrantedWhateverTheOwner(string $kind): void
    {
        $admin = $this->user(1, ['ROLE_ADMIN'], null);
        $owner = $this->user(2, ['ROLE_CLIENT'], $this->companyB);

        self::assertSame(self::GRANTED, $this->vote($admin, $this->subject($kind, $owner)));
        self::assertSame(self::GRANTED, $this->vote($admin, $this->subject($kind, null)), 'even without an owner');
    }

    #[DataProvider('subjects')]
    public function testEveryRoleOfTheOwningClientIsGranted(string $kind): void
    {
        $owner = $this->user(2, ['ROLE_CLIENT'], $this->companyA);

        foreach (['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE', 'ROLE_USER_CLIENT_AGENT'] as $role) {
            $colleague = $this->user(3, [$role], $this->companyA);
            self::assertSame(self::GRANTED, $this->vote($colleague, $this->subject($kind, $owner)), $role);
        }
        self::assertSame(self::GRANTED, $this->vote($owner, $this->subject($kind, $owner)), 'the owner');
    }

    #[DataProvider('subjects')]
    public function testEveryRoleOfAnotherClientIsDenied(string $kind): void
    {
        $owner = $this->user(2, ['ROLE_CLIENT'], $this->companyB);

        foreach (['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE', 'ROLE_USER_CLIENT_AGENT'] as $role) {
            $stranger = $this->user(3, [$role], $this->companyA);
            self::assertSame(self::DENIED, $this->vote($stranger, $this->subject($kind, $owner)), $role);
        }
    }

    #[DataProvider('subjects')]
    public function testAgentIsNotGrantedTheManagedClientsOrders(string $kind): void
    {
        // Managing a client lets an agent order for it, not take over that client's own orders.
        $this->companyA->setIsClientAgent(true)->addManagedClient($this->companyB);
        $agent = $this->user(3, ['ROLE_USER_CLIENT_AGENT'], $this->companyA);
        $owner = $this->user(2, ['ROLE_CLIENT'], $this->companyB);

        self::assertSame(self::DENIED, $this->vote($agent, $this->subject($kind, $owner)));
    }

    #[DataProvider('subjects')]
    public function testUserWithoutClientOnlyOwnsTheirOwnRecords(string $kind): void
    {
        $loner = $this->user(3, ['ROLE_CLIENT'], null);
        $otherLoner = $this->user(4, ['ROLE_CLIENT'], null);
        $clientUser = $this->user(5, ['ROLE_CLIENT'], $this->companyA);

        self::assertSame(self::GRANTED, $this->vote($loner, $this->subject($kind, $loner)));
        self::assertSame(self::DENIED, $this->vote($loner, $this->subject($kind, $otherLoner)));
        self::assertSame(self::DENIED, $this->vote($loner, $this->subject($kind, $clientUser)));
        self::assertSame(self::DENIED, $this->vote($clientUser, $this->subject($kind, $loner)), 'owner without a client');
    }

    #[DataProvider('subjects')]
    public function testSubjectWithoutAnOwnerIsDenied(string $kind): void
    {
        $user = $this->user(3, ['ROLE_CLIENT_ADMIN'], $this->companyA);

        self::assertSame(self::DENIED, $this->vote($user, $this->subject($kind, null)));
    }

    public function testDetachedChildrenAreDenied(): void
    {
        $user = $this->user(3, ['ROLE_CLIENT'], $this->companyA);

        self::assertSame(self::DENIED, $this->vote($user, new OrderItem()), 'item without an order');
        self::assertSame(self::DENIED, $this->vote($user, new OrderInfoRequest()), 'request without an order');
        self::assertSame(self::DENIED, $this->vote($user, new OrderInfoMessage()), 'message without a request');
        self::assertSame(
            self::DENIED,
            $this->vote($user, (new OrderInfoMessage())->setInfoRequest(new OrderInfoRequest())),
            'message whose request has no order'
        );
    }

    public function testAnonymousIsDenied(): void
    {
        $order = (new Order())->setUser($this->user(2, ['ROLE_CLIENT'], $this->companyA));

        self::assertSame(self::DENIED, (new OrderAccessVoter())->vote(new NullToken(), $order, [OrderAccessVoter::OWN]));
    }

    public function testAbstainsOnOtherAttributesAndSubjects(): void
    {
        $user = $this->user(3, ['ROLE_CLIENT'], $this->companyA);
        $order = (new Order())->setUser($user);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $voter = new OrderAccessVoter();

        self::assertSame(self::ABSTAIN, $voter->vote($token, $order, ['VIEW']));
        self::assertSame(self::ABSTAIN, $voter->vote($token, $user, [OrderAccessVoter::OWN]));
        self::assertSame(self::ABSTAIN, $voter->vote($token, null, [OrderAccessVoter::OWN]));
    }

    private function vote(User $user, mixed $subject): int
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return (new OrderAccessVoter())->vote($token, $subject, [OrderAccessVoter::OWN]);
    }

    private function subject(string $kind, ?User $owner): object
    {
        $order = (new Order())->setUser($owner);

        return match ($kind) {
            'order' => $order,
            'item' => (new OrderItem())->setOrderRef($order),
            'request' => (new OrderInfoRequest())->setOrder($order),
            'message' => (new OrderInfoMessage())->setInfoRequest((new OrderInfoRequest())->setOrder($order)),
        };
    }

    /** @param string[] $roles */
    private function user(int $id, array $roles, ?Client $client): User
    {
        $user = (new User())->setId($id)->setEmail('user' . $id . '@example.test');
        $user->setRoles($roles);
        $user->setClient($client);

        return $user;
    }
}
