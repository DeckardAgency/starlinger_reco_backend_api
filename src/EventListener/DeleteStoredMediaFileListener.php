<?php

namespace App\EventListener;

use App\Entity\MediaItem;
use App\Service\MediaUploader;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A deleted media record takes its file along (it used to stay reachable under
 * /uploads for good). Only a regular file inside its own directory is removed
 * (MediaUploader::storedFileOf), and only when no other record points at it.
 */
#[AsDoctrineListener(event: Events::postRemove)]
final class DeleteStoredMediaFileListener
{
    public function __construct(private readonly MediaUploader $uploader)
    {
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $media = $args->getObject();
        if (!$media instanceof MediaItem) {
            return;
        }

        $file = $this->uploader->storedFileOf($media);
        if ($file === null) {
            return;
        }

        $stillUsed = (int) $args->getObjectManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM media_item WHERE file_path = :path',
            ['path' => $media->getFilePath()]
        );
        if ($stillUsed === 0) {
            (new Filesystem())->remove($file);
        }
    }
}
