<?php

namespace App\Controller;

use App\Entity\User;
use App\Entity\UserInvitation;
use App\Repository\UserInvitationRepository;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use App\Service\RequestInput;
use App\Validator\ActiveUserLimit;
use App\Validator\PasswordPolicy;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Public endpoints consumed by the webshop /register page: verify an invitation
 * token from the email, then complete it by creating the user account with the
 * password the invitee chose. Both paths are PUBLIC_ACCESS in security.yaml
 * (deliberately outside /api/v1, matching the access_control rules).
 */
#[WithMonologChannel('audit')]
class UserInvitationController extends AbstractController
{
    public function __construct(
        private readonly UserInvitationRepository $invitationRepository,
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/api/user_invitations/verify', name: 'user_invitation_verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        // The token comes in the body, never in the URL: paths end up in access logs.
        $token = trim((string) RequestInput::string(RequestInput::json($request)['token'] ?? null));
        $invitation = $token === '' ? null : $this->findByToken($token);

        if (!$invitation || !$invitation->canBeCompleted()) {
            // One generic answer for unknown, completed, revoked and expired tokens:
            // don't give an anonymous caller a token-state oracle.
            return $this->json([
                'valid' => false,
                'error' => 'This invitation link is invalid or has expired.',
            ], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'valid' => true,
            'email' => $invitation->getEmail(),
            'firstName' => $invitation->getFirstName(),
            'lastName' => $invitation->getLastName(),
        ]);
    }

    #[Route('/api/user_invitations/complete', name: 'user_invitation_complete', methods: ['POST'])]
    public function complete(Request $request): JsonResponse
    {
        $data = RequestInput::json($request);
        $token = RequestInput::string($data['token'] ?? null);
        $password = RequestInput::string($data['password'] ?? null);

        if ($token === null || $password === null) {
            return $this->json(['error' => 'Token and password are required.'], Response::HTTP_BAD_REQUEST);
        }

        $invitation = $this->findByToken($token);
        if (!$invitation || !$invitation->canBeCompleted()) {
            return $this->json([
                'error' => 'This invitation link is invalid or has expired.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // The shared password policy (App\Validator\PasswordPolicy).
        $violations = $this->validator->validate($password, [
            new Assert\NotBlank(['message' => 'Password cannot be blank']),
            new PasswordPolicy(),
        ]);
        if (count($violations) > 0) {
            $errors = [];
            foreach ($violations as $violation) {
                $errors[] = $violation->getMessage();
            }
            return $this->json([
                'error' => 'Password validation failed',
                'details' => $errors,
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($this->userRepository->findOneBy(['email' => $invitation->getEmail()])) {
            // Account already exists (e.g. created manually in the meantime).
            $invitation->markAsCompleted();
            $this->entityManager->flush();
            return $this->json([
                'error' => 'An account with this email already exists. Please log in or reset your password.',
            ], Response::HTTP_CONFLICT);
        }

        if ($invitation->getClient() !== null && !$invitation->getClient()->allowsAccess()) {
            // The invitation stays pending: it can be completed if the company is switched on again.
            return $this->json([
                'error' => 'This company is not active. Please contact your administrator.',
            ], Response::HTTP_FORBIDDEN);
        }

        $user = new User();
        $user->setEmail($invitation->getEmail());
        $user->setFirstName($invitation->getFirstName());
        $user->setLastName($invitation->getLastName());
        $user->setRoles($invitation->getRoles());
        if ($invitation->getClient() !== null) {
            $user->setClient($invitation->getClient());
        }
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        // The invited user takes an active seat of the client like any other new user.
        $limitViolations = $this->validator->validate($user, new ActiveUserLimit());
        if (count($limitViolations) > 0) {
            return $this->json([
                'error' => 'This company has reached its maximum number of active users. Please contact your administrator.',
            ], Response::HTTP_CONFLICT);
        }

        $invitation->markAsCompleted();

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Concurrent double-submit of the same token: the unique constraint on
            // user.email serializes the two requests and the loser lands here. Return
            // a 409 rather than an unhandled 500. (The winner has created the account
            // and marked the invitation completed.)
            return $this->json([
                'error' => 'An account with this email already exists. Please log in or reset your password.',
            ], Response::HTTP_CONFLICT);
        }

        $this->audit->log('invitation.accepted', [
            'invitation_id' => $invitation->getId(),
            'target_email' => $user->getEmail(),
        ], $user->getId());

        return $this->json(['success' => true], Response::HTTP_CREATED);
    }

    /** Only the hash of the token is stored. */
    private function findByToken(string $token): ?UserInvitation
    {
        return $this->invitationRepository->findOneBy(['token' => UserInvitation::hashToken($token)]);
    }
}
