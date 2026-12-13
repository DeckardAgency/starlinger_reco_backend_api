<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\MediaUploader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\String\Slugger\AsciiSlugger;

/** storeCopy: an import stores a file like an upload (checks, unguessable name) and leaves the source alone. */
final class MediaUploaderTest extends TestCase
{
    private string $root;
    private MediaUploader $uploader;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/media-uploader-test-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir([$this->root . '/source', $this->root . '/uploads', $this->root . '/storage']);
        $this->uploader = new MediaUploader(new AsciiSlugger(), $this->root . '/uploads', $this->root . '/storage');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testACopyIsStoredLikeAnUploadAndTheSourceStays(): void
    {
        $source = $this->root . '/source/AZRE-01002_1.png';
        // A 1x1 PNG: the type is read from the content.
        file_put_contents($source, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

        $media = $this->uploader->storeCopy($source, MediaUploader::MB, MediaUploader::IMAGE_TYPES, 'products');

        self::assertFileExists($source, 'the source is copied, not moved');
        self::assertMatchesRegularExpression('#^/uploads/products/AZRE-01002-1-[0-9a-f]{32}\.png$#', (string) $media->getFilePath());
        self::assertSame('image/png', $media->getMimeType());
        self::assertSame(filesize($source), $media->getFileSize());
        self::assertSame(realpath($this->root . '/uploads/products/' . $media->getFilename()), $this->uploader->storedFileOf($media));
    }

    public function testACopyIsRefusedLikeAnUpload(): void
    {
        $source = $this->root . '/source/picture.jpg';
        file_put_contents($source, '<?php echo "not a picture";');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "text/x-php" is not allowed');
        $this->uploader->storeCopy($source, MediaUploader::MB, MediaUploader::IMAGE_TYPES, 'products');
    }
}
