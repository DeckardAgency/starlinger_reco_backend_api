<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * DELETE /clients/{id}: a company that still has users or orders (its own, or orders
 * an agent placed for it) cannot be removed, because those rows keep pointing at it.
 * Answer 409 with the way out instead of a 500: switching the company off ends the
 * access of its users at once and keeps the history whole.
 *
 * @implements ProcessorInterface<object, mixed>
 */
final class ClientDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        try {
            return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        } catch (ForeignKeyConstraintViolationException $e) {
            throw new ConflictHttpException('This company has users, orders or other history and cannot be deleted. Switch it off instead.', $e);
        }
    }
}
