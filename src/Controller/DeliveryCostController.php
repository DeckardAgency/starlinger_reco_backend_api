<?php

namespace App\Controller;

use App\Repository\CountryRepository;
use App\Repository\DeliveryTypeRepository;
use App\Service\DeliveryCostCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class DeliveryCostController extends AbstractController
{
    public function __construct(
        private readonly DeliveryCostCalculator $calculator,
        private readonly DeliveryTypeRepository $deliveryTypeRepository,
        private readonly CountryRepository $countryRepository,
    ) {}

    #[Route('/api/v1/delivery-cost/calculate', name: 'delivery_cost_calculate', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function calculate(Request $request): JsonResponse
    {
        $countryId = $request->query->getInt('countryId');
        $weight = (float) $request->query->get('weight', '0');
        $deliveryTypeId = $request->query->getInt('deliveryTypeId');

        if ($countryId <= 0) {
            return $this->json(['error' => 'countryId is required'], 400);
        }

        $country = $this->countryRepository->find($countryId);
        if (!$country) {
            return $this->json(['error' => 'Country not found'], 404);
        }

        $deliveryType = $deliveryTypeId > 0 ? $this->deliveryTypeRepository->find($deliveryTypeId) : null;

        return $this->json($this->calculator->calculate($country, $weight, $deliveryType));
    }
}
