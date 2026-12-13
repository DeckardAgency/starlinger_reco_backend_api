<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MediaItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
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

    /** Stored path prefix of a file kept out of the web root (served by a controller). */
    public const PRIVATE_PREFIX = 'storage:';

    public function __construct(
        private readonly SluggerInterface $slugger,
        #[Autowire('%media_directory%')]
        private readonly string $uploadDirectory,
        #[Autowire('%kernel.project_dir%/var/storage')]
        private readonly string $privateDirectory,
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
    public function store(UploadedFile $file, int $maxBytes, array $allowedMimeTypes, string $subdirectory = '', bool $private = false): MediaItem
    {
        // A file PHP dropped (upload_max_filesize, partial upload) has no path to inspect.
        if (!$file->isValid()) {
            throw new BadRequestHttpException($file->getErrorMessage());
        }

        [$directory, $filename, $mimeType, $size] = $this->target($file, $file->getClientOriginalName(), $maxBytes, $allowedMimeTypes, $subdirectory, $private);

        try {
            $file->move($directory, $filename);
        } catch (\Exception $e) {
            throw new BadRequestHttpException('Failed to upload file: ' . $e->getMessage(), $e);
        }

        return $this->mediaItem($filename, $mimeType, $size, $subdirectory, $private);
    }

    /**
     * Stores a copy of a file on disk (an import), with the same checks and the same kind
     * of name as an upload; the source file stays where it is.
     *
     * @param string[] $allowedMimeTypes
     *
     * @return MediaItem not persisted; the caller attaches and stores it
     *
     * @throws BadRequestHttpException when the file is refused or cannot be stored
     */
    public function storeCopy(string $path, int $maxBytes, array $allowedMimeTypes, string $subdirectory = ''): MediaItem
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new BadRequestHttpException(sprintf('File "%s" cannot be read', basename($path)));
        }

        $file = new File($path);
        [$directory, $filename, $mimeType, $size] = $this->target($file, $file->getFilename(), $maxBytes, $allowedMimeTypes, $subdirectory, false);

        try {
            (new Filesystem())->copy($path, $directory . '/' . $filename);
        } catch (\Exception $e) {
            throw new BadRequestHttpException('Failed to store file: ' . $e->getMessage(), $e);
        }

        return $this->mediaItem($filename, $mimeType, $size, $subdirectory, false);
    }

    /**
     * Checks a file and names its stored copy: size limit, type from the content, and an
     * unguessable name in the (created) target directory.
     *
     * @param string[] $allowedMimeTypes
     *
     * @return array{string, string, string, int} directory, file name, MIME type, size
     */
    private function target(File $file, string $originalName, int $maxBytes, array $allowedMimeTypes, string $subdirectory, bool $private): array
    {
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

        // A private file goes to var/storage, outside the web root: only a controller
        // that checks access hands it out. Public ones (catalogue, documentation) stay
        // under public/uploads.
        $directory = rtrim(($private ? $this->privateDirectory : $this->uploadDirectory) . '/' . $subdirectory, '/');
        (new Filesystem())->mkdir($directory);

        $name = (string) $this->slugger->slug(pathinfo($originalName, PATHINFO_FILENAME));
        // The random part keeps the public URL from being guessed or enumerated.
        $filename = sprintf(
            '%s-%s.%s',
            substr($name, 0, self::MAX_NAME_LENGTH),
            bin2hex(random_bytes(16)),
            $file->guessExtension() ?? 'bin'
        );

        return [$directory, $filename, $mimeType, $size];
    }

    private function mediaItem(string $filename, string $mimeType, int $size, string $subdirectory, bool $private): MediaItem
    {
        return (new MediaItem())
            ->setFilename($filename)
            ->setMimeType($mimeType)
            ->setFilePath($private
                ? self::PRIVATE_PREFIX . ltrim(rtrim($subdirectory, '/') . '/' . $filename, '/')
                : rtrim('/uploads/' . $subdirectory, '/') . '/' . $filename)
            ->setFileSize($size);
    }

    /**
     * The file behind a stored media path ("/uploads/..." in the web root, "storage:..."
     * in private storage), or null. Only a regular file inside its own directory counts:
     * a path that leads out of it (../), to a directory or to nothing is refused, so
     * nothing outside can ever be served or deleted.
     */
    public function storedFileOf(MediaItem $media): ?string
    {
        $stored = (string) $media->getFilePath();
        if (str_starts_with($stored, self::PRIVATE_PREFIX)) {
            $base = $this->privateDirectory;
            $relative = '/' . substr($stored, strlen(self::PRIVATE_PREFIX));
        } elseif (str_starts_with($stored, '/uploads/')) {
            $base = $this->uploadDirectory;
            $relative = substr($stored, strlen('/uploads'));
        } else {
            return null;
        }

        $root = realpath($base);
        $file = realpath($base . $relative);
        if ($root === false || $file === false || !is_file($file)) {
            return null;
        }

        return str_starts_with($file, $root . DIRECTORY_SEPARATOR) ? $file : null;
    }
}
