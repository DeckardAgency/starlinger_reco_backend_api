<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security\Voter;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\User;
use App\Security\Voter\OrderVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * OrderVoter: admins may do anything, everyone else only acts on their own order,
 * and may edit or delete it only while it is a draft.
 */
final class OrderVoterTest extends TestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;
    private const ABSTAIN = VoterInterface::ACCESS_ABSTAIN;

    /** @return iterable<string, array{string, string, bool, bool, int}> */
    public static function matrix(): iterable
    {
        // role, attribute, owns the order, order is a draft, expected vote
        foreach ([OrderVoter::VIEW, OrderVoter::EDIT, OrderVoter::DELETE] as $attribute) {
            foreach ([true, false] as $owns) {
                foreach ([true, false] as $draft) {
                    yield "admin $attribute owns=" . (int) $owns . ' draft=' . (int) $draft
                        => ['ROLE_ADMIN', $attribute, $owns, $draft, self::GRANTED];
                }
            }
        }

        foreach (['ROLE_CLIENT', 'ROLE_CLIENT_ADMIN', 'ROLE_FINANCE', 'ROLE_USER_CLIENT_AGENT'] as $role) {
            yield "$role views own draft" => [$role, OrderVoter::VIEW, true, true, self::GRANTED];
            yield "$role views own submitted order" => [$role, OrderVoter::VIEW, true, false, self::GRANTED];
            yield "$role views foreign draft" => [$role, OrderVoter::VIEW, false, true, self::DENIED];
            yield "$role views foreign submitted order" => [$role, OrderVoter::VIEW, false, false, self::DENIED];

            foreach ([OrderVoter::EDIT, OrderVoter::DELETE] as $attribute) {
                yield "$role $attribute own draft" => [$role, $attribute, true, true, self::GRANTED];
                yield "$role $attribute own submitted order" => [$role, $attribute, true, false, self::DENIED];
                yield "$role $attribute foreign draft" => [$role, $attribute, false, true, self::DENIED];
                yield "$role $attribute foreign submitted order" => [$role, $attribute, false, false, self::DENIED];
            }
        }
    }

    #[DataProvider('matrix')]
    public function testVote(string $role, string $attribute, bool $owns, bool $draft, int $expected): void
    {
        $company = (new Client())->setId(1);
        $user = $this->user(10, [$role], $company);
        // The foreign owner is a colleague of the same company: the voter is per user.
        $owner = $owns ? $user : $this->user(11, ['ROLE_CLIENT'], $company);

        $order = (new Order())->setUser($owner);
        $order->setStatus($draft ? Order::STATUS_DRAFT : Order::STATUS_NEW);

        self::assertSame($expected, $this->vote($user, $order, $attribute));
    }

    public function testAnonymousAndForeignUserObjectsAreDenied(): void
    {
        $order = (new Order())->setUser($this->user(10, ['ROLE_CLIENT'], null));

        self::assertSame(self::DENIED, (new OrderVoter())->vote(new NullToken(), $order, [OrderVoter::VIEW]));

        $inMemory = new InMemoryUser('someone', null, ['ROLE_ADMIN']);
        $token = new UsernamePasswordToken($inMemory, 'main', $inMemory->getRoles());
        self::assertSame(self::DENIED, (new OrderVoter())->vote($token, $order, [OrderVoter::VIEW]));
    }

    public function testAbstainsOnOtherAttributesAndSubjects(): void
    {
        $user = $this->user(10, ['ROLE_ADMIN'], null);
        $order = (new Order())->setUser($user);

        self::assertSame(self::ABSTAIN, $this->vote($user, $order, 'OWN_ORDER'));
        self::assertSame(self::ABSTAIN, $this->vote($user, $order, 'ROLE_ADMIN'));
        self::assertSame(self::ABSTAIN, $this->vote($user, new \stdClass(), OrderVoter::VIEW));
        self::assertSame(self::ABSTAIN, $this->vote($user, null, OrderVoter::EDIT));
    }

    private function vote(User $user, mixed $subject, string $attribute): int
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return (new OrderVoter())->vote($token, $subject, [$attribute]);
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
