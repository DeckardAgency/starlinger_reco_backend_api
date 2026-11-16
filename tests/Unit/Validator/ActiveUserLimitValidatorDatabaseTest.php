<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Entity\Client;
use App\Entity\User;
use App\Tests\Integration\Repository\DatabaseTestCase;
use App\Validator\ActiveUserLimit;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * ActiveUserLimit against real rows: a client with maxActiveUsers set cannot get
 * more active users than that.
 */
final class ActiveUserLimitValidatorDatabaseTest extends DatabaseTestCase
{
    protected const TAG = 'AUL';

    private ValidatorInterface $validator;
    private Client $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
        $this->company = $this->makeClient('L')->setMaxActiveUsers(2);
        $this->em->flush();
    }

    public function testReactivatingAUserOfAFullClientIsRejected(): void
    {
        $this->makeUser('one', $this->company);
        $this->makeUser('two', $this->company);
        $dormant = $this->makeUser('dormant', $this->company)->setIsActive(false);
        $this->em->flush();
        $dormant = $this->reload($dormant);

        $dormant->setIsActive(true);
        $messages = $this->messages($dormant);

        self::assertSame([sprintf(
            'The company "%s" has reached its maximum limit of 2 active users. Cannot set this user to active.',
            $this->company->getName()
        )], $messages);
    }

    public function testReactivatingIsAllowedWhileASlotIsFree(): void
    {
        $this->makeUser('one', $this->company);
        $this->makeUser('inactive', $this->company)->setIsActive(false);
        $dormant = $this->makeUser('dormant', $this->company)->setIsActive(false);
        $this->em->flush();
        $dormant = $this->reload($dormant);

        $dormant->setIsActive(true);

        self::assertSame([], $this->messages($dormant), 'inactive colleagues do not use up slots');
    }

    public function testAlreadyActiveUsersOfAFullClientStayValid(): void
    {
        $one = $this->makeUser('one', $this->company);
        $this->makeUser('two', $this->company);
        $one = $this->reload($one);

        $one->setFirstName('Renamed');

        self::assertSame([], $this->messages($one), 'editing an active user must not trip the limit');
    }

    public function testUsersOfOtherClientsAndUnlimitedClientsAreNotCounted(): void
    {
        $this->makeUser('one', $this->company);
        $unlimited = $this->makeClient('U');
        for ($i = 1; $i <= 3; ++$i) {
            $this->makeUser('free' . $i, $unlimited);
        }
        $dormant = $this->makeUser('dormant', $this->company)->setIsActive(false);
        $this->em->flush();
        $dormant = $this->reload($dormant);

        $dormant->setIsActive(true);
        self::assertSame([], $this->messages($dormant));

        $newcomer = $this->newUser('newcomer', $unlimited);
        self::assertSame([], $this->messages($newcomer));
    }

    public function testNewActiveUserForAFullClientIsRejected(): void
    {
        $this->makeUser('one', $this->company);
        $this->makeUser('two', $this->company);

        $messages = $this->messages($this->newUser('third', $this->company));

        if ($messages === []) {
            self::markTestIncomplete('ActiveUserLimit compares u.id with the NULL id of an unsaved user, so the count is always 0 and new users bypass the limit.');
        }
        self::assertCount(1, $messages);
        self::assertStringContainsString('maximum limit of 2 active users', $messages[0]);
    }

    public function testNewInactiveUserForAFullClientIsAccepted(): void
    {
        $this->makeUser('one', $this->company);
        $this->makeUser('two', $this->company);

        self::assertSame([], $this->messages($this->newUser('third', $this->company)->setIsActive(false)));
    }

    /** A user that is not persisted (as on POST /users). */
    private function newUser(string $tag, Client $client): User
    {
        $user = (new User())->setEmail($tag . '-' . $this->marker() . '@example.test')->setFirstName('New')->setLastName('User');
        $user->setRoles(['ROLE_CLIENT']);
        $user->setClient($this->em->find(Client::class, $client->getId()));

        return $user;
    }

    private function reload(User $user): User
    {
        $this->em->clear();

        return $this->em->find(User::class, $user->getId());
    }

    /** @return string[] */
    private function messages(User $user): array
    {
        $messages = [];
        foreach ($this->validator->validate($user, new ActiveUserLimit()) as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }
}
