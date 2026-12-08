<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\ResponseTimeFloor;
use App\Service\PasswordResetService;
use App\Service\RequestInput;
use App\Validator\PasswordPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsController]
#[WithMonologChannel('audit')]
class PasswordResetController extends AbstractController
{
    public function __construct(
        private readonly PasswordResetService $passwordResetService,
        private readonly UserRepository $userRepository,
        private readonly Security $security,
        private readonly ValidatorInterface $validator,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly ResponseTimeFloor $responseTimeFloor,
    ) {
    }

    /**
     * Admin endpoint to request password reset for a user
     */
    #[Route('/api/admin/users/{id}/request-password-reset', name: 'admin_request_password_reset', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function requestPasswordReset(string $id, Request $request): JsonResponse
    {
        $admin = $this->security->getUser();
        if (!$admin instanceof User) {
            return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $user = $this->userRepository->find($id);
        if (!$user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user->getIsActive()) {
            return $this->json(['error' => 'Cannot reset password for inactive user'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $token = $this->passwordResetService->requestPasswordReset(
                $user,
                $admin,
                $request->getClientIp()
            );

            return $this->json([
                'success' => true,
                'message' => sprintf('Password reset email sent to %s', $user->getEmail()),
                'expiresAt' => $token->getExpiresAt()->format(\DateTimeInterface::ATOM),
            ], Response::HTTP_OK);
        } catch (\Exception $e) {
            $this->logger->error('requestPasswordReset failed', ['exception' => $e]);
            return $this->json([
                'error' => 'Unable to initiate a password reset for this user.',
            ], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Public endpoint for users to request password reset by email (forgot password)
     */
    #[Route('/api/auth/forgot-password', name: 'forgot_password', methods: ['POST'])]
    public function forgotPassword(Request $request): JsonResponse
    {
        // The field is named 'email' for backwards compatibility, but accepts
        // the same identifiers as the login form: e-mail address OR username.
        $identifier = trim((string) RequestInput::string(RequestInput::json($request)['email'] ?? null));

        if ($identifier === '') {
            return $this->json([
                'error' => 'Email or username is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        $startedAt = microtime(true);
        try {
            // This will return null if user not found, but we don't reveal that
            $this->passwordResetService->requestPasswordResetByEmail(
                $identifier,
                $request->getClientIp()
            );
        } catch (\Exception $e) {
            // Never surface the error: a per-user rate-limit / internal error that only
            // fires for existing emails would otherwise re-enable enumeration. Log and
            // return the same generic success. Abusive IPs are already blocked upstream
            // by the sensitive_operations limiter (LoginRateLimitSubscriber).
            $this->logger->warning('forgotPassword suppressed error', ['exception' => $e]);
        }

        // Same answer, and the same time, whether or not the account exists.
        $this->responseTimeFloor->waitSince($startedAt);

        return $this->json([
            'success' => true,
            'message' => 'If an account with that email exists, you will receive a password reset link shortly.',
        ], Response::HTTP_OK);
    }

    /**
     * Public endpoint to validate a password reset token
     */
    #[Route('/api/auth/validate-reset-token', name: 'validate_reset_token', methods: ['POST'])]
    public function validateToken(Request $request): JsonResponse
    {
        // The token comes in the body, never in the URL: paths end up in access logs.
        $token = trim((string) RequestInput::string(RequestInput::json($request)['token'] ?? null));
        $resetToken = $token === '' ? null : $this->passwordResetService->validateToken($token);

        if (!$resetToken) {
            return $this->json([
                'valid' => false,
                'error' => 'Invalid or expired token',
            ], Response::HTTP_OK);
        }

        $tokenInfo = $this->passwordResetService->getTokenInfo($resetToken);

        return $this->json($tokenInfo, Response::HTTP_OK);
    }

    /**
     * Admin endpoint to get password reset history for a user
     */
    #[Route('/api/admin/users/{id}/password-reset-history', name: 'admin_get_password_reset_history', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function getPasswordResetHistory(string $id): JsonResponse
    {
        $admin = $this->security->getUser();
        if (!$admin instanceof User) {
            return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $user = $this->userRepository->find($id);
        if (!$user) {
            return $this->json(['error' => 'User not found', 'id' => $id], Response::HTTP_NOT_FOUND);
        }

        $conn = $this->entityManager->getConnection();
        $sql = 'SELECT
                    prt.id,
                    prt.status,
                    prt.created_at,
                    prt.expires_at,
                    prt.used_at,
                    prt.ip_address,
                    prt.created_by_id,
                    cb.email as created_by_email,
                    cb.first_name as created_by_first_name,
                    cb.last_name as created_by_last_name
                FROM password_reset_token prt
                LEFT JOIN user cb ON prt.created_by_id = cb.id
                WHERE prt.user_id = :userId
                ORDER BY prt.created_at DESC
                LIMIT 20';

        $tokenRows = $conn->executeQuery($sql, ['userId' => $user->getId()])->fetchAllAssociative();

        $history = array_map(function ($row) {
            return [
                'id' => $row['id'],
                'status' => $row['status'],
                'createdAt' => $row['created_at'] ? (new \DateTime($row['created_at']))->format(\DateTimeInterface::ATOM) : null,
                'expiresAt' => $row['expires_at'] ? (new \DateTime($row['expires_at']))->format(\DateTimeInterface::ATOM) : null,
                'usedAt' => $row['used_at'] ? (new \DateTime($row['used_at']))->format(\DateTimeInterface::ATOM) : null,
                'ipAddress' => $row['ip_address'],
                'createdBy' => $row['created_by_id'] ? [
                    'id' => $row['created_by_id'],
                    'email' => $row['created_by_email'],
                    'firstName' => $row['created_by_first_name'],
                    'lastName' => $row['created_by_last_name'],
                ] : null,
            ];
        }, $tokenRows);

        return $this->json([
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'firstName' => $user->getFirstName(),
                'lastName' => $user->getLastName(),
            ],
            'history' => $history,
            'totalResets' => count($tokenRows),
        ], Response::HTTP_OK);
    }

    /**
     * Public endpoint to reset password using a valid token
     */
    #[Route('/api/auth/reset-password', name: 'reset_password', methods: ['POST'])]
    public function resetPassword(Request $request): JsonResponse
    {
        $data = RequestInput::json($request);
        $token = RequestInput::string($data['token'] ?? null);
        $newPassword = RequestInput::string($data['newPassword'] ?? null);

        if ($token === null || $newPassword === null) {
            return $this->json([
                'error' => 'Token and newPassword are required',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Validate against the shared password policy (App\Validator\PasswordPolicy)
        $passwordConstraints = [
            new Assert\NotBlank(['message' => 'Password cannot be blank']),
            new PasswordPolicy(),
        ];

        $violations = $this->validator->validate($newPassword, $passwordConstraints);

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

        try {
            $user = $this->passwordResetService->resetPassword($token, $newPassword);

            return $this->json([
                'success' => true,
                'message' => 'Password has been reset successfully',
            ], Response::HTTP_OK);
        } catch (\InvalidArgumentException $e) {
            // Password-rule failure: tell the user which rule failed, so it is not
            // mistaken for a token problem.
            return $this->json([
                'error' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            // Remaining expected failure: a bad/expired token.
            $this->logger->warning('resetPassword failed', ['exception' => $e]);
            return $this->json([
                'error' => 'Invalid or expired password reset token.',
            ], Response::HTTP_BAD_REQUEST);
        }
    }
}
