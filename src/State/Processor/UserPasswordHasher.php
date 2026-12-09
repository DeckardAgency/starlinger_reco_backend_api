<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\User;
use App\Message\UserAccountCreatedMessage;
use App\Security\Roles;
use App\Security\SessionRevoker;
use App\Service\AccountChangeNotifier;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @implements ProcessorInterface<User, User|void>
 */
final  class UserPasswordHasher implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $processor,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly AuditLogger $audit,
        private readonly SessionRevoker $sessions,
        private readonly AccountChangeNotifier $notifier,
        private readonly ValidatorInterface $validator,
    )
    {
    }

    /**
     * @param User $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): User
    {
        // The state before this request's body was applied (null on POST). It is a
        // clone taken by API Platform, so it is safe even for a self-edit, where
        // $data is the authenticated user object and is already mutated.
        $previous = ($context['previous_data'] ?? null) instanceof User ? $context['previous_data'] : null;

        $this->protectAdministratorAccounts($previous);
        $this->enforceRolePolicy($data, $previous);
        $this->enforceClientPolicy($data, $previous);
        $this->enforceSelfEditPolicy($data, $previous);

        // A new user of a client admin is attached to its company only above, after API
        // Platform validated it without one: validate again, so the company's user limit
        // (ActiveUserLimit) applies to it as well.
        if ($previous === null) {
            $violations = $this->validator->validate($data, null, ['Default', 'user:create']);
            if (count($violations) > 0) {
                throw new ValidationException($violations);
            }
        }

        // Only an account that cannot log in (finance) may be created without a password
        // (User::$plainPassword): it gets a random one nobody knows.
        if ($previous === null && !$data->getPlainPassword()) {
            $data->setPassword($this->passwordHasher->hashPassword($data, bin2hex(random_bytes(32))));
        }

        if (!$data->getPlainPassword()) {
            $data->eraseCredentials();

            $result = $this->processor->process($data, $operation, $uriVariables, $context);
            $this->noticeEmailChange($result, $previous);

            return $result;
        }

        // Changing your OWN password requires proving you know the current one, so a
        // hijacked session (or an unattended browser) cannot take the account over.
        // Admins / client-admins setting ANOTHER user's password do not need it.
        if ($previous !== null && $this->isSelf($data)) {
            $currentPassword = $data->getCurrentPassword();
            if ($currentPassword === null || $currentPassword === '') {
                throw $this->currentPasswordViolation($data, 'The current password is required to change your password.');
            }
            // $data->getPassword() is still the stored hash at this point.
            if (!$this->passwordHasher->isPasswordValid($data, $currentPassword)) {
                throw $this->currentPasswordViolation($data, 'The current password is incorrect.');
            }
        }

        $hashedPassword = $this->passwordHasher->hashPassword(
            $data,
            $data->getPlainPassword()
        );
        $data->setPassword($hashedPassword);
        $data->eraseCredentials();

        $isNewUser = $data->getId() === null;
        $isOwnPassword = $previous !== null && $this->isSelf($data);

        $result = $this->processor->process($data, $operation, $uriVariables, $context);

        // Any password change invalidates the user's refresh tokens, so a previously
        // stolen one cannot outlive the change (same as PasswordResetService). Keyed
        // on the previous e-mail too, in case it was changed in the same request.
        if (!$isNewUser) {
            $this->sessions->revokeRefreshTokens($result->getUserIdentifier(), $previous?->getUserIdentifier());

            $this->audit->log('password.changed', [
                'target_email' => $result->getEmail(),
                'mode' => $isOwnPassword ? 'self' : 'admin_set',
            ], $result->getId());

            if (!$isOwnPassword) {
                $this->notifier->passwordSetBySomeoneElse($result);
            }
        }
        $this->noticeEmailChange($result, $previous);

        // Direct creation by an admin (password set, no invitation flow): let the
        // user know their account exists. Invited users get the invitation email.
        if ($isNewUser && $result->getId() !== null) {
            $this->messageBus->dispatch(new UserAccountCreatedMessage((int) $result->getId()));
        }

        return $result;
    }

    /** The old address learns that it no longer logs in (the change itself is audited). */
    private function noticeEmailChange(User $result, ?User $previous): void
    {
        $oldEmail = $previous?->getEmail();
        if ($oldEmail !== null && $oldEmail !== $result->getEmail()) {
            $this->notifier->emailChanged($result, $oldEmail);
        }
    }

    /**
     * A 422 in the standard violations shape (propertyPath `currentPassword`), like any
     * other validation error. Deliberately NOT a 401/403: the frontends treat 401 as an
     * expired session and would try a token refresh.
     */
    private function currentPasswordViolation(User $data, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($message, $message, [], $data, 'currentPassword', null),
        ]));
    }

    private function isSelf(User $data): bool
    {
        $current = $this->security->getUser();

        return $current instanceof User && $data->getId() !== null && $current->getId() === $data->getId();
    }

    /**
     * Prevent privilege escalation through the writable `roles` field:
     *  - only full admins may grant ROLE_ADMIN;
     *  - a client admin may add only the roles an invitation may carry
     *    (Roles::CLIENT_ADMIN_GRANTABLE), on a colleague and on themselves; taking
     *    a role away stays possible (the webshop sends the full new role list);
     *  - users who are neither admin nor client-admin (e.g. a customer editing
     *    their own profile) cannot change their roles at all.
     */
    /**
     * A client admin reaches every account of its company, which may include an
     * administrator attached to it. Such an account (judged by its roles before this
     * request, so removing ROLE_ADMIN in the same request does not help) is changed by
     * administrators only: no demotion, password, deactivation or e-mail by a customer.
     */
    private function protectAdministratorAccounts(?User $previous): void
    {
        if ($previous !== null && !$this->security->isGranted('ROLE_ADMIN') && in_array(Roles::ADMIN, $previous->getRoles(), true)) {
            throw new AccessDeniedHttpException('Administrator accounts are changed by administrators only.');
        }
    }

    private function enforceRolePolicy(User $data, ?User $previous): void
    {
        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        if ($isAdmin) {
            return;
        }

        if (in_array(Roles::ADMIN, $data->getRoles(), true)) {
            throw new AccessDeniedHttpException('You are not allowed to assign the administrator role.');
        }

        if (!$this->security->isGranted('ROLE_CLIENT_ADMIN')) {
            // Revert any attempted role change to the persisted value.
            $original = $data->getId() !== null
                ? ($this->entityManager->getUnitOfWork()->getOriginalEntityData($data)['roles'] ?? null)
                : null;
            $data->setRoles($original ?? []);

            return;
        }

        $added = array_diff($data->getRoles(), $previous?->getRoles() ?? []);
        if (array_diff($added, Roles::CLIENT_ADMIN_GRANTABLE) !== []) {
            throw new AccessDeniedHttpException('You are not allowed to grant the requested role(s).');
        }
    }

    /**
     * Prevent cross-tenant moves via the writable `client` field. Admins may set any
     * client. Everyone else:
     *  - creating a user (client-admin): always the creator's own client; a creator
     *    without a client cannot create users at all (fail closed);
     *  - editing a user: the client cannot be changed.
     *
     * The comparison uses the pre-request state: on a self-edit the authenticated
     * user object is the very object being written, so its client is already the
     * submitted one and must not be trusted.
     */
    private function enforceClientPolicy(User $data, ?User $previous): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        if ($previous !== null) {
            if ($data->getClient()?->getId() !== $previous->getClient()?->getId()) {
                throw new AccessDeniedHttpException('You are not allowed to change the client of a user.');
            }

            return;
        }

        $current = $this->security->getUser();
        $ownClient = ($current instanceof User) ? $current->getClient() : null;
        if ($ownClient === null) {
            throw new AccessDeniedHttpException('You are not associated with a client and cannot create users.');
        }
        $data->setClient($ownClient);
    }

    /**
     * A non-admin editing their OWN account may not change `isActive` or `email`
     * (the login identity). Client-admins keep managing both for the OTHER users of
     * their client; admins are unrestricted.
     */
    private function enforceSelfEditPolicy(User $data, ?User $previous): void
    {
        if ($previous === null || $this->security->isGranted('ROLE_ADMIN') || !$this->isSelf($data)) {
            return;
        }

        if ($data->getIsActive() !== $previous->getIsActive()) {
            throw new AccessDeniedHttpException('You are not allowed to change the active state of your own account.');
        }

        if ($data->getEmail() !== $previous->getEmail()) {
            throw new AccessDeniedHttpException('You are not allowed to change the e-mail address of your own account.');
        }
    }
}
