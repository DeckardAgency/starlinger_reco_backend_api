<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Entity\Client;
use App\Entity\User;
use App\Validator\ActiveUserLimit;
use App\Validator\ActiveUserLimitValidator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * The paths that need no database: when the limit does not apply, nothing is
 * counted. The counting itself is covered by ActiveUserLimitValidatorDatabaseTest.
 *
 * @extends ConstraintValidatorTestCase<ActiveUserLimitValidator>
 */
final class ActiveUserLimitValidatorTest extends ConstraintValidatorTestCase
{
    private EntityManagerInterface&MockObject $em;
    /** @var array<string, mixed> */
    private array $originalData = [];

    protected function createValidator(): ActiveUserLimitValidator
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $uow = $this->createStub(UnitOfWork::class);
        $uow->method('getOriginalEntityData')->willReturnCallback(fn () => $this->originalData);
        $this->em->method('getUnitOfWork')->willReturn($uow);

        return new ActiveUserLimitValidator($this->em);
    }

    public function testConstraintTargetsTheClass(): void
    {
        self::assertSame(Constraint::CLASS_CONSTRAINT, (new ActiveUserLimit())->getTargets());
    }

    public function testInactiveUserIsNotChecked(): void
    {
        $this->em->expects(self::never())->method('getRepository');

        $this->validator->validate($this->user(3)->setIsActive(false), new ActiveUserLimit());

        $this->assertNoViolation();
    }

    public function testUserWithoutAClientIsNotChecked(): void
    {
        $this->em->expects(self::never())->method('getRepository');

        $this->validator->validate(new User(), new ActiveUserLimit());

        $this->assertNoViolation();
    }

    public function testClientWithoutALimitIsNotChecked(): void
    {
        $this->em->expects(self::never())->method('getRepository');

        $this->validator->validate($this->user(null), new ActiveUserLimit());

        $this->assertNoViolation();
    }

    public function testUserThatWasAlreadyActiveIsNotCountedAgain(): void
    {
        $this->em->expects(self::never())->method('getRepository');
        $user = $this->user(1);
        $this->originalData = ['isActive' => true, 'firstName' => 'Jane', 'client' => $user->getClient()];

        $this->validator->validate($user, new ActiveUserLimit());

        $this->assertNoViolation();
    }

    public function testOtherConstraintIsRejected(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate($this->user(1), new NotBlank());
    }

    public function testOtherValueIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->validator->validate(new Client(), new ActiveUserLimit());
    }

    private function user(?int $maxActiveUsers): User
    {
        $user = (new User())->setEmail('jane@example.test');
        $user->setClient((new Client())->setName('Limited')->setMaxActiveUsers($maxActiveUsers));

        return $user;
    }
}
