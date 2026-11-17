<?php

namespace App\Controller;

use App\Entity\MediaItem;
use App\Service\MediaUploader;
use App\Service\RequestInput;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Doctrine\ORM\EntityManagerInterface;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
final class CreateMediaItemAction extends AbstractController implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SerializerInterface $serializer,
        private MediaUploader $uploader
    ) {
    }

    // The operation's `security` is not evaluated for a custom controller.
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $mediaItem = $this->handleUpload($request);

        $jsonContent = $this->serializer->serialize($mediaItem, 'json', ['groups' => ['media_item:read']]);

        return new JsonResponse(
            $jsonContent,
            Response::HTTP_CREATED,
            [],
            true
        );
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MediaItem
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            throw new BadRequestHttpException('Request is required');
        }

        return $this->handleUpload($request);
    }

    private function handleUpload(Request $request): MediaItem
    {
        $mediaItem = $this->uploader->store(RequestInput::file($request, 'file'), 5 * MediaUploader::MB, MediaUploader::DOCUMENT_TYPES);

        $this->entityManager->persist($mediaItem);
        $this->entityManager->flush();

        return $mediaItem;
    }
}
