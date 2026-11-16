<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Client;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Client helpers: active-user limit and the client-agent relation.
 */
final class ClientHelpersTest extends TestCase
{
    public function testWithoutALimitAnyNumberOfActiveUsersFits(): void
    {
        $client = new Client();
        for ($i = 0; $i < 5; ++$i) {
            $client->addUser(new User());
        }

        self::assertNull($client->getMaxActiveUsers());
        self::assertSame(5, $client->countActiveUsers());
        self::assertTrue($client->canAddActiveUser());
    }

    public function testLimitCountsOnlyActiveUsers(): void
    {
        $client = (new Client())->setMaxActiveUsers(2);
        $client->addUser(new User());
        $client->addUser((new User())->setIsActive(false));
        $client->addUser((new User())->setIsActive(false));

        self::assertSame(1, $client->countActiveUsers());
        self::assertTrue($client->canAddActiveUser());

        $client->addUser(new User());
        self::assertSame(2, $client->countActiveUsers());
        self::assertFalse($client->canAddActiveUser(), 'the limit is reached, not only exceeded');
    }

    public function testLimitOfZeroAllowsNoActiveUser(): void
    {
        self::assertFalse((new Client())->setMaxActiveUsers(0)->canAddActiveUser());
    }

    public function testAddUserLinksBothSidesOnce(): void
    {
        $client = new Client();
        $user = new User();

        $client->addUser($user)->addUser($user);

        self::assertCount(1, $client->getUsers());
        self::assertSame($client, $user->getClient());
    }

    public function testManagedClientsAreASetAndManagingIsOneWay(): void
    {
        $agent = (new Client())->setId(1)->setName('Agent');
        $managed = (new Client())->setId(2)->setName('Managed');
        $other = (new Client())->setId(3)->setName('Other');

        $agent->addManagedClient($managed)->addManagedClient($managed);

        self::assertSame(1, $agent->getManagedClientCount());
        self::assertTrue($agent->managesClient($managed));
        self::assertFalse($agent->managesClient($other));
        self::assertFalse($agent->managesClient($agent), 'a company does not manage itself implicitly');
        self::assertFalse($managed->managesClient($agent));

        $agent->removeManagedClient($managed);
        self::assertFalse($agent->managesClient($managed));
        self::assertSame(0, $agent->getManagedClientCount());
    }

    public function testManagedClientSummariesAreSortedByNameIgnoringCase(): void
    {
        $agent = new Client();
        $agent->addManagedClient((new Client())->setId(3)->setName('zeta')->setCode('Z'));
        $agent->addManagedClient((new Client())->setId(1)->setName('Alpha')->setCode('A'));
        $agent->addManagedClient((new Client())->setId(2)->setName('beta')->setCode('B'));

        self::assertSame([
            ['id' => 1, 'name' => 'Alpha', 'code' => 'A'],
            ['id' => 2, 'name' => 'beta', 'code' => 'B'],
            ['id' => 3, 'name' => 'zeta', 'code' => 'Z'],
        ], $agent->getManagedClientSummaries());
        self::assertSame([], (new Client())->getManagedClientSummaries());
    }

    public function testNewClientIsActiveNotArchivedAndNoAgent(): void
    {
        $client = new Client();

        self::assertTrue($client->getIsActive());
        self::assertFalse($client->getIsArchived());
        self::assertFalse($client->getIsClientAgent());
        self::assertFalse($client->getHasActiveDeliveryAddress());
    }
}
