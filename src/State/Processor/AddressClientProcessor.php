<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\Address;
use App\Entity\Client;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Decides which client an address belongs to. A non-admin may only attach an
 * address to their OWN client, regardless of the submitted `client` IRI; a non-admin
 * without a client is refused (403), like UserPasswordHasher and
 * InvitationCreatedProcessor do. An admin may set any client: the one named by
 * {clientId} on /clients/{clientId}/addresses, otherwise the submitted `client`.
 * An address without a client is refused.
 *
 * @implements ProcessorInterface<Address, Address|void>
 */
final class AddressClientProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $processor,
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    /**
     * @param Address $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            $current = $this->security->getUser();
            $ownClient = ($current instanceof User) ? $current->getClient() : null;
            if ($ownClient === null) {
                throw new AccessDeniedHttpException('You are not associated with a client and cannot manage addresses.');
            }
            $data->setClient($ownClient);
        } elseif (isset($uriVariables['clientId'])) {
            $client = $this->entityManager->find(Client::class, $uriVariables['clientId']);
            if ($client === null) {
                throw new NotFoundHttpException('Client not found.');
            }
            $data->setClient($client);
        }

        if ($data->getClient() === null) {
            throw new ValidationException(new ConstraintViolationList([
                new ConstraintViolation('An address must belong to a client.', null, [], $data, 'client', null),
            ]));
        }

        return $this->processor->process($data, $operation, $uriVariables, $context);
    }
}
