<?php

namespace App\Controller;

use App\Repository\DocumentationRepository;
use App\Service\MediaUploader;
use App\Service\RequestInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/v1/documentations')]
class DocumentationMediaController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DocumentationRepository $documentationRepository,
        private SerializerInterface $serializer,
        private MediaUploader $uploader,
        private string $uploadDirectory
    ) {}

    /**
     * Upload an image for a specific documentation
     */
    #[Route('/{id}/media', name: 'documentation_upload_media', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function uploadMedia(string $id, Request $request): Response
    {
        $documentation = $this->documentationRepository->find($id);

        if (!$documentation) {
            throw new NotFoundHttpException('Documentation not found');
        }

        // Images only: these files are embedded in the documentation pages.
        $mediaItem = $this->uploader->store(RequestInput::file($request, 'file'), 10 * MediaUploader::MB, MediaUploader::IMAGE_TYPES, 'documentation');
        $mediaItem->setDocumentation($documentation);

        $this->entityManager->persist($mediaItem);
        $this->entityManager->flush();

        $jsonContent = $this->serializer->serialize($mediaItem, 'json', ['groups' => ['media_item:read']]);

        return new JsonResponse($jsonContent, Response::HTTP_CREATED, [], true);
    }

    /**
     * Get all media for a specific documentation
     */
    #[Route('/{id}/media', name: 'documentation_get_media', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function getMedia(string $id): Response
    {
        $documentation = $this->documentationRepository->find($id);

        if (!$documentation) {
            throw new NotFoundHttpException('Documentation not found');
        }

        $media = $documentation->getMedia()->toArray();

        $jsonContent = $this->serializer->serialize($media, 'json', ['groups' => ['media_item:read']]);

        return new JsonResponse($jsonContent, Response::HTTP_OK, [], true);
    }

    /**
     * Delete a media item from documentation
     */
    #[Route('/{docId}/media/{mediaId}', name: 'documentation_delete_media', methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function deleteMedia(string $docId, string $mediaId): Response
    {
        $documentation = $this->documentationRepository->find($docId);

        if (!$documentation) {
            throw new NotFoundHttpException('Documentation not found');
        }

        $mediaItem = null;
        foreach ($documentation->getMedia() as $media) {
            if ($media->getId() === (int) $mediaId) {
                $mediaItem = $media;
                break;
            }
        }

        if (!$mediaItem) {
            throw new NotFoundHttpException('Media item not found in this documentation');
        }

        $filesystem = new Filesystem();
        $filePath = $this->uploadDirectory . str_replace('/uploads', '', $mediaItem->getFilePath());
        if ($filesystem->exists($filePath)) {
            $filesystem->remove($filePath);
        }

        $this->entityManager->remove($mediaItem);
        $this->entityManager->flush();

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
