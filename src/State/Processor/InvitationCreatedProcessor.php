<?php

namespace App\State\Processor;

use App\Security\Roles;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\UserInvitation;
use App\Message\UserInvitedMessage;
use App\Repository\UserRepository;
use App\Repository\UserInvitationRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\AuditLogger;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

#[WithMonologChannel('audit')]
class InvitationCreatedProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly MessageBusInterface $messageBus,
        private readonly UserRepository $userRepository,
        private readonly UserInvitationRepository $userInvitationRepository,
        private readonly LoggerInterface $logger,
        private readonly AuditLogger $audit,
        private readonly int $invitationExpirationDays = 7
    ) {
    }

    /**
     * @param UserInvitation $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): UserInvitation
    {
        $this->logger->info('Processing invitation creation', [
            'email' => $data->getEmail()
        ]);

        // Validate email is not already registered
        $existingUser = $this->userRepository->findOneBy(['email' => $data->getEmail()]);
        if ($existingUser) {
            throw new BadRequestHttpException(sprintf(
                'User with email "%s" already exists',
                $data->getEmail()
            ));
        }

        // Validate no pending invitation exists for this email
        $existingInvitation = $this->userInvitationRepository->findPendingByEmail($data->getEmail());
        if ($existingInvitation) {
            throw new BadRequestHttpException(sprintf(
                'A pending invitation already exists for email "%s"',
                $data->getEmail()
            ));
        }

        // Prevent privilege escalation / cross-tenant invites: a non-admin (client-admin)
        // inviter may only invite into their OWN client and may not grant roles above their
        // own (never ROLE_ADMIN). Admins may set roles/client freely.
        $currentUser = $this->security->getUser();
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            $ownClient = ($currentUser && method_exists($currentUser, 'getClient'))
                ? $currentUser->getClient()
                : null;
            if ($ownClient === null) {
                throw new BadRequestHttpException('You are not associated with a client and cannot create invitations.');
            }
            $data->setClient($ownClient);

            $allowedRoles = Roles::CLIENT_ADMIN_GRANTABLE;
            $requestedRoles = $data->getRoles() ?: [];
            if (array_diff($requestedRoles, $allowedRoles)) {
                throw new BadRequestHttpException('You are not allowed to grant the requested role(s).');
            }
            $data->setRoles(array_values(array_intersect($requestedRoles, $allowedRoles)));
        }

        // Validate client has available user slots
        $client = $data->getClient();
        if ($client && !$client->canAddActiveUser()) {
            $maxUsers = $client->getMaxActiveUsers();
            $activeUsers = $client->countActiveUsers();
            throw new BadRequestHttpException(sprintf(
                'Cannot send invitation. Client has reached the maximum number of active users (%d/%d). Please contact support to increase your user limit.',
                $activeUsers,
                $maxUsers
            ));
        }

        if (!$data->getToken()) {
            $data->generateToken();
        }

        if (!$data->getExpiresAt()) {
            $data->setDefaultExpiration($this->invitationExpirationDays);
        }

        $currentUser = $this->security->getUser();
        if ($currentUser) {
            $data->setCreatedBy($currentUser);
        }

        // An invitation without a functional role would create a user who can do nothing
        // (ROLE_USER only), so default to the customer role.
        $data->setRoles(Roles::withFunctionalDefault($data->getRoles() ?: []));

        // An invitation asks the person to set a password and log in. A finance-only
        // account never logs in: it is created directly, without a password.
        if (!Roles::mayLogIn($data->getRoles())) {
            throw new BadRequestHttpException('A finance account cannot log in and is not invited. Create it in the user list without a password; it receives the order e-mails of its company.');
        }

        $this->entityManager->persist($data);
        $this->entityManager->flush();

        // The invitation token is a bearer secret (it creates the account): never logged.
        $this->audit->log('invitation.created', [
            'invitation_id' => $data->getId(),
            'invited_email' => $data->getEmail(),
            'roles' => $data->getRoles(),
            'client_id' => $data->getClient()?->getId(),
        ]);

        // Dispatch message to send invitation email asynchronously
        try {
            $this->messageBus->dispatch(new UserInvitedMessage($data->getId(), $data->getPlainToken()));

            $this->logger->info('UserInvitedMessage dispatched', [
                'invitation_id' => $data->getId()            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to dispatch UserInvitedMessage', [
                'invitation_id' => $data->getId(),
                'error' => $e->getMessage()
            ]);
            // Don't fail the request if message dispatch fails
        }

        return $data;
    }
}
