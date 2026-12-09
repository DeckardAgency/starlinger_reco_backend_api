<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Client;
use App\Entity\User;
use App\Security\ClientAgentAuthorization;
use App\Service\PricingClientResolver;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Which client's prices a request sees: the caller's own company by default,
 * another one through ?forClient for admins and for agents managing it.
 */
final class PricingClientResolverTest extends TestCase
{
    private RequestStack $requestStack;
    private Security&MockObject $security;
    private EntityManagerInterface&MockObject $em;
    private PricingClientResolver $resolver;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
        $this->security = $this->createMock(Security::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->resolver = new PricingClientResolver($this->requestStack, $this->security, $this->em, new ClientAgentAuthorization());
    }

    public function testWithoutARequestTheOwnClientIsUsed(): void
    {
        $own = $this->client(1);
        $this->actAs($this->user(['ROLE_CLIENT'], $own));

        self::assertSame($own, $this->resolver->resolve());
    }

    public function testGuestHasNoPricingClient(): void
    {
        $this->security->method('getUser')->willReturn(null);
        $this->requestStack->push(new Request());

        self::assertNull($this->resolver->resolve());
    }

    public function testGuestMayNotNameAClient(): void
    {
        $this->security->method('getUser')->willReturn(null);
        $this->requestStack->push(new Request(['forClient' => '5']));

        $this->expectException(AccessDeniedHttpException::class);
        $this->resolver->resolve();
    }

    public function testEmptyParameterMeansTheOwnClient(): void
    {
        $own = $this->client(1);
        $this->actAs($this->user(['ROLE_CLIENT'], $own));
        $this->em->expects(self::never())->method('find');
        $this->requestStack->push(new Request(['forClient' => '  ']));

        self::assertSame($own, $this->resolver->resolve());
    }

    /** @return iterable<string, array{string}> */
    public static function malformedIds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'decimal' => ['1.5'];
        yield 'text' => ['abc'];
        yield 'injection' => ['1 OR 1=1'];
    }

    #[DataProvider('malformedIds')]
    public function testMalformedIdIsABadRequest(string $value): void
    {
        $this->actAs($this->user(['ROLE_ADMIN'], null));
        $this->em->expects(self::never())->method('find');
        $this->requestStack->push(new Request(['forClient' => $value]));

        $this->expectException(BadRequestHttpException::class);
        $this->resolver->resolve();
    }

    public function testNamingTheOwnClientNeedsNoLookup(): void
    {
        $own = $this->client(1);
        $this->actAs($this->user(['ROLE_CLIENT'], $own));
        $this->em->expects(self::never())->method('find');
        $this->requestStack->push(new Request(['forClient' => '1']));

        self::assertSame($own, $this->resolver->resolve());
    }

    public function testUnknownClientIsNotFound(): void
    {
        $this->actAs($this->user(['ROLE_ADMIN'], null));
        $this->em->method('find')->with(Client::class, 99)->willReturn(null);
        $this->requestStack->push(new Request(['forClient' => '99']));

        $this->expectException(NotFoundHttpException::class);
        $this->resolver->resolve();
    }

    public function testAdminMayPriceForAnyClient(): void
    {
        $target = $this->client(5);
        $this->actAs($this->user(['ROLE_ADMIN'], null));
        $this->em->method('find')->with(Client::class, 5)->willReturn($target);
        $this->requestStack->push(new Request(['forClient' => '5']));

        self::assertSame($target, $this->resolver->resolve());
    }

    public function testPlainCustomerMayNotPriceForAnotherClient(): void
    {
        $this->actAs($this->user(['ROLE_CLIENT'], $this->client(1)));
        $this->em->method('find')->willReturn($this->client(5));
        $this->requestStack->push(new Request(['forClient' => '5']));

        $this->expectException(AccessDeniedHttpException::class);
        $this->resolver->resolve();
    }

    public function testAgentMayPriceForAManagedClientOnly(): void
    {
        $managed = $this->client(5);
        $unmanaged = $this->client(6);
        $agentCompany = $this->client(1)->setIsClientAgent(true);
        $agentCompany->addManagedClient($managed);
        $this->actAs($this->user(['ROLE_USER_CLIENT_AGENT'], $agentCompany));
        // By id only: the lock arguments' defaults differ between Doctrine versions.
        $this->em->method('find')->willReturnCallback(
            static fn (string $class, mixed $id): ?Client => [5 => $managed, 6 => $unmanaged][(int) $id] ?? null
        );

        $this->requestStack->push(new Request(['forClient' => '5']));
        self::assertSame($managed, $this->resolver->resolve());

        $this->requestStack->pop();
        $this->requestStack->push(new Request(['forClient' => '6']));
        $this->expectException(AccessDeniedHttpException::class);
        $this->resolver->resolve();
    }

    public function testResultIsCachedPerRequestAndDroppedOnReset(): void
    {
        $target = $this->client(5);
        $this->actAs($this->user(['ROLE_ADMIN'], null));
        $this->em->expects(self::exactly(2))->method('find')->willReturn($target);
        $this->requestStack->push(new Request(['forClient' => '5']));

        $this->resolver->resolve();
        $this->resolver->resolve();

        $this->resolver->reset();
        $this->resolver->resolve();
    }

    public function testANewRequestIsResolvedAgain(): void
    {
        $own = $this->client(1);
        $target = $this->client(5);
        $this->actAs($this->user(['ROLE_ADMIN'], $own));
        $this->em->method('find')->willReturn($target);

        $this->requestStack->push(new Request(['forClient' => '5']));
        self::assertSame($target, $this->resolver->resolve());

        $this->requestStack->pop();
        $this->requestStack->push(new Request());
        self::assertSame($own, $this->resolver->resolve());
    }

    private function actAs(User $user): void
    {
        $this->security->method('getUser')->willReturn($user);
    }

    private function client(int $id): Client
    {
        return (new Client())->setId($id)->setName('Client ' . $id)->setCode('C' . $id);
    }

    /** @param string[] $roles */
    private function user(array $roles, ?Client $client): User
    {
        $user = new User();
        $user->setRoles($roles);
        $user->setClient($client);

        return $user;
    }
}
