<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\ClientRepository;
use App\Security\ClientAgentAuthorization;
use App\Service\OrderQuantityLimit;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What a company ordered of each product within the order-limit window, so the
 * webshop can cap a quantity at quoteItemLimit minus that (as the old shop's cart
 * does). The server enforces the same rule when the order is placed.
 *
 * Without clientId: the user's own company. With clientId: a customer the
 * user's agent company manages (staff: any company).
 */
class OrderLimitController extends AbstractController
{
    public function __construct(
        private readonly OrderQuantityLimit $orderQuantityLimit,
        private readonly ClientRepository $clientRepository,
        private readonly ClientAgentAuthorization $agentAuth,
    ) {
    }

    #[Route('/api/v1/order-limits', name: 'order_limits', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], 401);
        }

        $client = $user->getClient();
        $clientId = $request->query->getInt('clientId');
        if ($clientId > 0 && $clientId !== $client?->getId()) {
            $client = $this->clientRepository->find($clientId);
            if ($client === null) {
                return $this->json(['error' => 'Client not found'], 404);
            }
            // Throws 403 unless the user is staff or an agent managing this customer.
            $this->agentAuth->assertCanActFor($user, $client);
        }

        return $this->json([
            'windowDays' => OrderQuantityLimit::WINDOW_DAYS,
            // product id => quantity; an object even when empty
            'ordered' => (object) ($client !== null ? $this->orderQuantityLimit->orderedInWindow($client) : []),
        ]);
    }
}
