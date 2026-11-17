<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Type checks for request input read outside the API Platform serializer
 * (custom controllers, filters, multipart forms). A value of the wrong type is
 * a malformed request (400), never a TypeError further down.
 */
final class RequestInput
{
    /**
     * The decoded JSON object of the request body; an empty array when the body
     * is missing, not JSON or not an object.
     *
     * @return array<string, mixed>
     */
    public static function json(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    /** The value when it is a string, otherwise null (as if it had not been sent). */
    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * A scalar query parameter as a string, null when absent.
     *
     * @throws BadRequestHttpException for an array (?name[]=x)
     */
    public static function query(Request $request, string $name): ?string
    {
        try {
            $value = $request->query->get($name);
        } catch (BadRequestException $e) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be a single value.', $name), $e);
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * An uploaded file that actually arrived.
     *
     * @throws BadRequestHttpException when the part is missing, is not a file, or
     *                                 PHP dropped it (size limit, partial upload)
     */
    public static function file(Request $request, string $name): UploadedFile
    {
        $file = $request->files->get($name);
        if (!$file instanceof UploadedFile) {
            throw new BadRequestHttpException(sprintf('"%s" is required', $name));
        }
        if (!$file->isValid()) {
            throw new BadRequestHttpException($file->getErrorMessage());
        }

        return $file;
    }

    private function __construct()
    {
    }
}
