<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MediaItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Checks an uploaded file and stores it below the public upload directory.
 * Every upload endpoint goes through here, so the rules cannot drift apart:
 * size limit, content-based type check and an unguessable stored name.
 */
final class MediaUploader
{
    public const MB = 1024 * 1024;

    public const IMAGE_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    // SVG is excluded on purpose: it can carry inline script and the files are
    // served from the public docroot.
    public const DOCUMENT_TYPES = [
        ...self::IMAGE_TYPES,
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain',
        'text/csv',
    ];

    /** Length of the readable part of a stored name; the file system limit is 255 bytes. */
    private const MAX_NAME_LENGTH = 100;

    public function __construct(
        private readonly SluggerInterface $slugger,
        #[Autowire('%media_directory%')]
        private readonly string $uploadDirectory,
    ) {
    }

    /**
     * @param string[] $allowedMimeTypes
     * @param string   $subdirectory     below the upload directory, e.g. "documentation"
     *
     * @return MediaItem not persisted; the caller attaches and stores it
     *
     * @throws BadRequestHttpException when the file is refused or cannot be stored
     */
    public function store(UploadedFile $file, int $maxBytes, array $allowedMimeTypes, string $subdirectory = ''): MediaItem
    {
        // A file PHP dropped (upload_max_filesize, partial upload) has no path to inspect.
        if (!$file->isValid()) {
            throw new BadRequestHttpException($file->getErrorMessage());
        }

        $size = (int) $file->getSize();
        if ($size > $maxBytes) {
            throw new BadRequestHttpException(sprintf('File size exceeds maximum allowed size of %d MB', $maxBytes / self::MB));
        }
        if ($size === 0) {
            throw new BadRequestHttpException('File is empty');
        }

        // The type is read from the content, not from what the client claims.
        $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            throw new BadRequestHttpException(sprintf(
                'File type "%s" is not allowed. Allowed types: %s',
                $mimeType,
                implode(', ', $allowedMimeTypes)
            ));
        }

        $directory = rtrim($this->uploadDirectory . '/' . $subdirectory, '/');
        (new Filesystem())->mkdir($directory);

        $name = (string) $this->slugger->slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        // The random part keeps the public URL from being guessed or enumerated.
        $filename = sprintf(
            '%s-%s.%s',
            substr($name, 0, self::MAX_NAME_LENGTH),
            bin2hex(random_bytes(16)),
            $file->guessExtension() ?? 'bin'
        );

        try {
            $file->move($directory, $filename);
        } catch (\Exception $e) {
            throw new BadRequestHttpException('Failed to upload file: ' . $e->getMessage(), $e);
        }

        return (new MediaItem())
            ->setFilename($filename)
            ->setMimeType($mimeType)
            ->setFilePath(rtrim('/uploads/' . $subdirectory, '/') . '/' . $filename)
            ->setFileSize($size);
    }

    /**
     * The file behind a stored media path ("/uploads/..."), or null. Only a regular
     * file inside the upload directory counts: a path that leads out of it (../), to a
     * directory or to nothing is refused, so nothing outside can ever be deleted.
     */
    public function storedFileOf(MediaItem $media): ?string
    {
        $stored = (string) $media->getFilePath();
        if (!str_starts_with($stored, '/uploads/')) {
            return null;
        }

        $root = realpath($this->uploadDirectory);
        $file = realpath($this->uploadDirectory . substr($stored, strlen('/uploads')));
        if ($root === false || $file === false || !is_file($file)) {
            return null;
        }

        return str_starts_with($file, $root . DIRECTORY_SEPARATOR) ? $file : null;
    }
}
