<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * DELETE /users/{id}: a user with history (orders placed or dispatched, order logs,
 * tickets, documentation revisions, invitations sent) cannot be removed, because
 * those rows keep pointing at it. Answer 409 with the way out instead of a 500:
 * deactivating the account ends its access at once and keeps the history whole.
 *
 * @implements ProcessorInterface<object, mixed>
 */
final class UserDeleteProcessor implements ProcessorInterface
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
            throw new ConflictHttpException('This user has orders or other history and cannot be deleted. Deactivate the account instead.', $e);
        }
    }
}
