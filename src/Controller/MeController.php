<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Returns the authenticated user's profile. The access token lives in an HttpOnly
 * cookie the frontend cannot read, so the SPA calls this on login and on app
 * bootstrap to load the current user (identity, roles, client).
 */
class MeController extends AbstractController
{
    public function __construct(
        private readonly Security $security,
        private readonly UserRepository $userRepository,
    ) {
    }

    #[Route('/api/me', name: 'api_me', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function me(): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $this->json(['message' => 'Not authenticated'], 401);
        }

        $client = $user->getClient();

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'roles' => $user->getRoles(),
            'client' => $client === null ? null : [
                'id' => $client->getId(),
                'name' => $client->getName(),
                'code' => $client->getCode(),
                'isActive' => $client->getIsActive(),
                'isArchived' => $client->getIsArchived(),
                'hasActiveDeliveryAddress' => $client->getHasActiveDeliveryAddress(),
                'isClientAgent' => $client->getIsClientAgent(),
                // No VAT on its orders: the shop then shows "Total value", not "without 20 % VAT".
                'vatExempt' => $client->getVatExempt(),
                // Budget strip: limit (null/0 = unlimited) and open payments (unpaid orders).
                'purchaseLimit' => $client->getPurchaseLimit() === null ? null : (float) $client->getPurchaseLimit(),
                'amountSpent' => (float) ($client->getAmountSpent() ?? 0),
                // User limit (null = unlimited) and the seats taken.
                'maxActiveUsers' => $client->getMaxActiveUsers(),
                'activeUsersCount' => $this->userRepository->count(['client' => $client, 'isActive' => true]),
            ],
        ]);
    }
}
