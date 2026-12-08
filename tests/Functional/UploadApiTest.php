<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Documentation;
use App\Entity\User;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * File uploads on the three endpoints that accept them:
 *  - media items             POST /api/v1/media_items               (admin, field "file", 5 MB)
 *  - documentation images    POST /api/v1/documentations/{id}/media (admin, field "file", 10 MB, images only)
 *  - support ticket attachment POST /api/v1/support_tickets         (customer, field "attachment", 5 MB)
 *
 * The type is decided by the content, never by the file name or the MIME type the client
 * sends; the stored name is generated, carries a harmless extension and stays inside the
 * upload directory.
 *
 * Every uploaded file name contains the unique per-run suffix. tearDown deletes the rows
 * and the files of this run, and nothing else.
 */
final class UploadApiTest extends WebTestCase
{
    private const SAFE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'];
    private const MB = 1024 * 1024;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    private const GIF = 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';


    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private string $uploadDirectory;
    private bool $documentationDirectoryExisted;
    private User $admin;
    private User $customer;
    /** @var list<int> */
    private array $userIds = [];
    private int $companyId = 0;
    private int $documentationId = 0;
    /** @var list<string> temporary upload sources */
    private array $sources = [];
    /** @var array<int, string> media item id => stored file, as reported by the responses */
    private array $stored = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->uploadDirectory = (string) self::getContainer()->getParameter('media_directory');
        $this->documentationDirectoryExisted = is_dir($this->uploadDirectory . '/documentation');

        // Other test processes share the database: retry when their cleanup locks collide.
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->createFixtures();

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 3) {
                    throw $e;
                }
                self::getContainer()->get('doctrine')->resetManager();
                $this->em = self::getContainer()->get('doctrine')->getManager();
            }
        }
    }

    private function createFixtures(): void
    {
        $company = (new Client())->setName('UP Company ' . $this->suffix)->setCode('UP-' . $this->suffix);
        $this->em->persist($company);

        $this->admin = $this->makeUser('up-admin', ['ROLE_ADMIN'], null);
        $this->customer = $this->makeUser('up-customer', ['ROLE_CLIENT'], $company);

        $documentation = (new Documentation())
            ->setTitle('UP Documentation ' . $this->suffix)
            ->setSlug('up-documentation-' . $this->suffix)
            ->setContent('Text');
        $this->em->persist($documentation);
        $this->em->flush();

        $this->companyId = (int) $company->getId();
        $this->documentationId = (int) $documentation->getId();
        $this->userIds = [(int) $this->admin->getId(), (int) $this->customer->getId()];
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->sources as $source) {
                if (is_file($source)) {
                    unlink($source);
                }
            }
            // Only files of this run: the ones the responses reported, and any other
            // that carries the suffix of this run in its name.
            foreach ($this->storedFiles() as $file) {
                unlink($file);
            }
            if (isset($this->uploadDirectory) && !$this->documentationDirectoryExisted && is_dir($this->uploadDirectory . '/documentation')) {
                @rmdir($this->uploadDirectory . '/documentation'); // only succeeds when empty
            }

            if (isset($this->em)) {
                if (!$this->em->isOpen()) {
                    self::getContainer()->get('doctrine')->resetManager();
                    $this->em = self::getContainer()->get('doctrine')->getManager();
                }
                $this->em->clear();
                $like = '%' . $this->suffix . '%';
                $users = implode(',', array_map('intval', $this->userIds)) ?: '0';
                $this->purge('DELETE FROM messenger_messages WHERE body LIKE :s', ['s' => $like]);
                $this->purge("DELETE FROM support_ticket WHERE user_id IN ({$users})");
                $media = implode(',', array_map('intval', array_keys($this->stored))) ?: '0';
                $this->purge("DELETE FROM media_item WHERE documentation_id = :id OR filename LIKE :s OR id IN ({$media})", ['id' => $this->documentationId, 's' => $like]);
                $this->purge('DELETE FROM documentation_revision WHERE documentation_id = :id', ['id' => $this->documentationId]);
                $this->purge('DELETE FROM documentation WHERE id = :id', ['id' => $this->documentationId]);
                $this->purge("DELETE FROM user WHERE id IN ({$users})");
                $this->purge('DELETE FROM client WHERE id = :id', ['id' => $this->companyId]);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- accepted uploads -------------------------------------------------------

    #[DataProvider('acceptedUploads')]
    public function testAllowedFileIsStoredUnderAGeneratedName(string $endpoint, string $content, string $name, string $clientMimeType, string $extension): void
    {
        $response = $this->upload($endpoint, $this->source($content), str_replace('{sfx}', $this->suffix, $name), $clientMimeType);

        self::assertSame(201, $response['status'], (string) json_encode($response['body']));
        $media = $endpoint === 'ticket' ? ($response['body']['attachment'] ?? null) : $response['body'];
        self::assertIsArray($media, 'the response describes the stored file');

        $this->assertStoredSafely($media, match ($endpoint) {
            'documentation' => '/uploads/documentation/',
            'ticket' => 'storage:ticket-attachments/',
            default => '/uploads/',
        });
        self::assertSame($extension, pathinfo($media['filename'], PATHINFO_EXTENSION), 'the extension follows the content');
        $expected = str_starts_with((string) $media['filePath'], 'storage:')
            ? realpath($this->privateDirectory() . '/' . substr((string) $media['filePath'], strlen('storage:')))
            : realpath(dirname($this->uploadDirectory) . $media['filePath']);
        self::assertSame([$expected], array_map('realpath', $this->storedFiles()));

        $this->em->clear();
        $row = $this->em->getConnection()->fetchAssociative('SELECT filename, file_path, documentation_id FROM media_item WHERE id = :id', ['id' => $media['id']]);
        self::assertIsArray($row);
        self::assertSame($media['filename'], $row['filename']);
        self::assertSame($endpoint === 'documentation' ? $this->documentationId : null, $row['documentation_id'] === null ? null : (int) $row['documentation_id']);
    }

    public static function acceptedUploads(): iterable
    {
        $images = [
            'PNG' => ['png', 'picture-{sfx}.png', 'image/png', 'png'],
            'JPEG' => ['jpeg', 'photo-{sfx}.jpg', 'image/jpeg', 'jpg'],
            'GIF' => ['gif', 'anim-{sfx}.gif', 'image/gif', 'gif'],
            'image with the wrong extension' => ['png', 'picture-{sfx}.txt', 'text/plain', 'png'],
            'image named like a script' => ['png', 'shell-{sfx}.png.php', 'application/x-php', 'png'],
            'image with a double extension' => ['png', 'shell-{sfx}.php.png', 'image/png', 'png'],
            'image with script code appended' => ['png+php', 'polyglot-{sfx}.php', 'image/png', 'png'],
            'path traversal with slashes' => ['png', '../../../../etc/passwd-{sfx}.png', 'image/png', 'png'],
            'path traversal with backslashes' => ['png', '..\\..\\..\\boot-{sfx}.png', 'image/png', 'png'],
            'absolute path' => ['png', '/var/www/html/index-{sfx}.png', 'image/png', 'png'],
            'traversal after the name' => ['png', 'name-{sfx}.png/../../x-{sfx}.php', 'image/png', 'png'],
            'markup in the name' => ['png', '<img src=x onerror=alert(1)>-{sfx}.png', 'image/png', 'png'],
            'spaces, quotes and umlauts' => ['png', "Größe \"5'\" & more {sfx}.png", 'image/png', 'png'],
            'hidden file name' => ['png', '.htaccess-{sfx}', 'image/png', 'png'],
        ];
        $documents = [
            'PDF' => ['pdf', 'manual-{sfx}.pdf', 'application/pdf', 'pdf'],
            'plain text' => ['text', 'notes-{sfx}.txt', 'text/plain', 'txt'],
            'plain text named like a script' => ['text', 'notes-{sfx}.php', 'application/x-php', 'txt'],
            'CSV' => ['csv', 'list-{sfx}.csv', 'text/csv', 'csv'],
        ];

        foreach (['media', 'documentation', 'ticket'] as $endpoint) {
            foreach ($images as $label => $case) {
                yield $endpoint . ': ' . $label => [$endpoint, ...$case];
            }
        }
        foreach (['media', 'ticket'] as $endpoint) {
            foreach ($documents as $label => $case) {
                yield $endpoint . ': ' . $label => [$endpoint, ...$case];
            }
        }
    }

    // --- rejected uploads -------------------------------------------------------

    #[DataProvider('rejectedUploads')]
    public function testDisallowedFileIsRejectedAndNotStored(string $endpoint, string $content, string $name, string $clientMimeType): void
    {
        $response = $this->upload($endpoint, $this->source($content), str_replace('{sfx}', $this->suffix, $name), $clientMimeType);

        self::assertSame(400, $response['status'], (string) json_encode($response['body']));
        $this->assertNothingStored();
    }

    public static function rejectedUploads(): iterable
    {
        $everywhere = [
            'PHP script' => ['php', 'shell-{sfx}.php', 'application/x-php'],
            'PHP script posing as an image' => ['php', 'shell-{sfx}.png', 'image/png'],
            'PHP script with a double extension' => ['php', 'shell-{sfx}.php.jpg', 'image/jpeg'],
            'HTML page' => ['html', 'page-{sfx}.html', 'text/html'],
            'HTML page posing as text' => ['html', 'page-{sfx}.txt', 'text/plain'],
            'SVG with a script' => ['svg', 'logo-{sfx}.svg', 'image/svg+xml'],
            'SVG posing as PNG' => ['svg', 'logo-{sfx}.png', 'image/png'],
            'shell script' => ['shell', 'run-{sfx}.sh', 'text/plain'],
            'Windows executable' => ['exe', 'setup-{sfx}.exe', 'application/pdf'],
            'ZIP archive' => ['zip', 'archive-{sfx}.zip', 'application/zip'],
            'empty file' => ['empty', 'empty-{sfx}.png', 'image/png'],
        ];

        foreach (['media', 'documentation', 'ticket'] as $endpoint) {
            foreach ($everywhere as $label => $case) {
                yield $endpoint . ': ' . $label => [$endpoint, ...$case];
            }
        }

        // The documentation endpoint takes images only.
        yield 'documentation: PDF' => ['documentation', 'pdf', 'manual-{sfx}.pdf', 'application/pdf'];
        yield 'documentation: plain text' => ['documentation', 'text', 'notes-{sfx}.txt', 'text/plain'];
        yield 'documentation: CSV posing as an image' => ['documentation', 'csv', 'list-{sfx}.png', 'image/png'];
    }

    #[DataProvider('sizeLimits')]
    public function testOversizedFileIsRejectedAndTheLimitItselfIsAccepted(string $endpoint, int $megabytes): void
    {
        $tooBig = $this->upload($endpoint, $this->source('png', $megabytes * self::MB + 1), 'big-' . $this->suffix . '.png', 'image/png', true);
        self::assertSame(400, $tooBig['status'], (string) json_encode($tooBig['body']));
        self::assertStringContainsString($megabytes . ' MB', (string) json_encode($tooBig['body']), 'the answer names the limit');
        $this->assertNothingStored();

        $atLimit = $this->upload($endpoint, $this->source('png', $megabytes * self::MB), 'limit-' . $this->suffix . '.png', 'image/png', true);
        self::assertSame(201, $atLimit['status'], (string) json_encode($atLimit['body']));
        self::assertCount(1, $this->storedFiles());
    }

    /**
     * PHP itself drops an upload above upload_max_filesize and hands the application a
     * file entry with an error code and no path. The test browser reproduces that.
     */
    #[DataProvider('sizeLimits')]
    public function testUploadDroppedByThePhpLimitIsAClientError(string $endpoint): void
    {
        $phpLimit = (int) UploadedFile::getMaxFilesize();
        if ($phpLimit <= 0 || $phpLimit > 32 * self::MB) {
            self::markTestSkipped('upload_max_filesize is too large to exceed in a test.');
        }

        $response = $this->upload($endpoint, $this->source('png', $phpLimit + 1), 'php-limit-' . $this->suffix . '.png', 'image/png');

        self::assertContains($response['status'], [400, 413], (string) json_encode($response['body']));
        $this->assertNothingStored();
    }

    public static function sizeLimits(): iterable
    {
        yield 'media' => ['media', 5];
        yield 'documentation' => ['documentation', 10];
        yield 'ticket' => ['ticket', 5];
    }

    public function testMissingFilePartIsABadRequest(): void
    {
        foreach (['/api/v1/media_items', '/api/v1/documentations/' . $this->documentationId . '/media'] as $url) {
            $none = $this->multipart($url, $this->admin, [], []);
            self::assertSame(400, $none['status'], $url . ': ' . json_encode($none['body']));

            $wrongField = $this->multipart($url, $this->admin, [], ['upload' => $this->uploadedFile($this->source('png'), 'wrong-' . $this->suffix . '.png', 'image/png')]);
            self::assertSame(400, $wrongField['status'], $url . ': ' . json_encode($wrongField['body']));

            $notAFile = $this->multipart($url, $this->admin, ['file' => 'picture-' . $this->suffix . '.png'], []);
            self::assertSame(400, $notAFile['status'], $url . ': ' . json_encode($notAFile['body']));
        }
        $this->assertNothingStored();
    }

    public function testDocumentationUploadNeedsAnExistingDocumentation(): void
    {
        $file = $this->uploadedFile($this->source('png'), 'orphan-' . $this->suffix . '.png', 'image/png');
        $response = $this->multipart('/api/v1/documentations/2147483000/media', $this->admin, [], ['file' => $file]);

        self::assertSame(404, $response['status']);
        $this->assertNothingStored();
    }

    public function testOverLongFileNameDoesNotFail(): void
    {
        // The readable part of the stored name is shortened; the upload succeeds.
        foreach (['media', 'documentation', 'ticket'] as $endpoint) {
            $response = $this->upload($endpoint, $this->source('png'), $this->suffix . '-' . str_repeat('n', 290) . '.png', 'image/png');
            self::assertSame(201, $response['status'], $endpoint . ': ' . json_encode($response['body']));
            $media = $endpoint === 'ticket' ? $response['body']['attachment'] : $response['body'];
            self::assertLessThan(160, strlen((string) $media['filename']), $endpoint);
        }
    }

    public function testStoredNamesAreNotGuessable(): void
    {
        $names = [];
        foreach ([1, 2] as $i) {
            $response = $this->upload('media', $this->source('png'), 'same-' . $this->suffix . '.png', 'image/png');
            self::assertSame(201, $response['status']);
            $names[] = $response['body']['filename'];
        }

        self::assertNotSame($names[0], $names[1], 'the same original name never yields the same stored name');
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/-[0-9a-f]{32}\.png$/', $name, 'the stored name ends with 128 random bits');
        }
    }

    public function testADocumentationMediaDeleteNeverRemovesAnythingOutsideTheUploadDirectory(): void
    {
        $upload = $this->upload('documentation', $this->source('png'), 'guard-' . $this->suffix . '.png', 'image/png');
        self::assertSame(201, $upload['status'], json_encode($upload['body']));
        $mediaId = (int) $upload['body']['id'];
        $stored = (string) $upload['body']['filePath'];

        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $canary = $projectDir . '/var/b4-02-canary-' . $this->suffix . '.txt';
        $canaryDir = $projectDir . '/var/b4-02-canary-dir-' . $this->suffix;
        file_put_contents($canary, 'keep');
        mkdir($canaryDir);
        file_put_contents($canaryDir . '/inside.txt', 'keep');
        try {
            // The path is not writable through the API (only the uploader sets it).
            $this->client->request('PATCH', '/api/v1/media_items/' . $mediaId, [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->admin),
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ], json_encode(['filePath' => '/uploads/../../var/b4-02-canary-' . $this->suffix . '.txt', 'mimeType' => 'text/html', 'filename' => 'renamed.png']));
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
            $row = $this->em->getConnection()->fetchAssociative('SELECT file_path, mime_type, filename FROM media_item WHERE id = :id', ['id' => $mediaId]);
            self::assertSame([$stored, 'image/png', 'renamed.png'], [$row['file_path'], $row['mime_type'], $row['filename']]);

            // Even a stored path that leads out (an old row, a mistake) removes nothing outside.
            foreach (['/uploads/../../var/b4-02-canary-' . $this->suffix . '.txt', '/uploads/../../var/b4-02-canary-dir-' . $this->suffix, '/uploads'] as $i => $path) {
                $target = $i === 0 ? $mediaId : $this->documentationMedia($path);
                $this->em->getConnection()->executeStatement('UPDATE media_item SET file_path = :p WHERE id = :id', ['p' => $path, 'id' => $target]);
                $this->client->request('DELETE', '/api/v1/documentations/' . $this->documentationId . '/media/' . $target, [], [], [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->admin),
                ]);
                self::assertSame(204, $this->client->getResponse()->getStatusCode(), $path);
            }

            self::assertFileExists($canary);
            self::assertFileExists($canaryDir . '/inside.txt');
            self::assertDirectoryExists($this->uploadDirectory);
            // The uploaded image itself stays where it was: its row no longer points at it.
            self::assertFileExists($this->uploadDirectory . substr($stored, strlen('/uploads')));
            unlink($this->uploadDirectory . substr($stored, strlen('/uploads')));
        } finally {
            @unlink($canary);
            @unlink($canaryDir . '/inside.txt');
            @rmdir($canaryDir);
        }
    }

    public function testADeletedMediaItemTakesItsFileAlongUnlessAnotherOneStillUsesIt(): void
    {
        $upload = $this->upload('media', $this->source('png'), 'gone-' . $this->suffix . '.png', 'image/png');
        self::assertSame(201, $upload['status'], json_encode($upload['body']));
        $file = dirname($this->uploadDirectory) . $upload['body']['filePath'];
        self::assertFileExists($file);

        // A second record on the same file (an import can do that) keeps it alive.
        $twin = $this->documentationMedia((string) $upload['body']['filePath']);
        $this->deleteAsAdmin('/api/v1/media_items/' . $upload['body']['id']);
        self::assertFileExists($file, 'still used by another record');

        $this->deleteAsAdmin('/api/v1/media_items/' . $twin);
        self::assertFileDoesNotExist($file, 'the last record took the file along');
    }

    private function deleteAsAdmin(string $url): void
    {
        $this->em->clear();
        $this->client->request('DELETE', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->admin),
        ]);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), $url);
    }

    /** A media row attached to this test's documentation page, for the delete probes. */
    private function documentationMedia(string $path): int
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement(
            "INSERT INTO media_item (filename, mime_type, file_path, documentation_id, created_at, updated_at) VALUES ('probe.png', 'image/png', :p, :d, NOW(), NOW())",
            ['p' => $path, 'd' => $this->documentationId]
        );

        return (int) $conn->lastInsertId();
    }

    public function testCustomerCannotUploadMediaOrDocumentationImages(): void
    {
        $file = fn () => $this->uploadedFile($this->source('png'), 'customer-' . $this->suffix . '.png', 'image/png');

        self::assertSame(403, $this->multipart('/api/v1/media_items', $this->customer, [], ['file' => $file()])['status']);
        self::assertSame(403, $this->multipart('/api/v1/documentations/' . $this->documentationId . '/media', $this->customer, [], ['file' => $file()])['status']);
        $this->assertNothingStored();
    }

    // --- support ticket form ----------------------------------------------------

    public function testTicketWithoutAttachmentIsCreated(): void
    {
        $response = $this->multipart('/api/v1/support_tickets', $this->customer, $this->ticketFields(), []);

        self::assertSame(201, $response['status'], (string) json_encode($response['body']));
        self::assertSame('UP Ticket ' . $this->suffix, $response['body']['subject']);
        self::assertSame('open', $response['body']['status']);
        self::assertArrayNotHasKey('attachment', array_filter($response['body'], static fn ($v) => $v !== null));
        self::assertSame(1, $this->ticketCount());
    }

    public function testRejectedAttachmentCreatesNoTicket(): void
    {
        $response = $this->upload('ticket', $this->source('php'), 'shell-' . $this->suffix . '.php', 'image/png');

        self::assertSame(400, $response['status']);
        self::assertSame(0, $this->ticketCount(), 'the ticket is not stored without its attachment');
        $this->assertNothingStored();
    }

    #[DataProvider('invalidTickets')]
    public function testInvalidTicketFieldsAreRejected(array $fields, string $path): void
    {
        $response = $this->multipart('/api/v1/support_tickets', $this->customer, array_merge($this->ticketFields(), $fields), []);

        self::assertContains($response['status'], [400, 422]);
        if ($response['status'] === 422) {
            self::assertContains($path, array_column($response['body']['violations'] ?? [], 'propertyPath'));
        }
        self::assertSame(0, $this->ticketCount());
    }

    public static function invalidTickets(): iterable
    {
        yield 'subject too short' => [['subject' => 'UP'], 'subject'];
        yield 'subject blank' => [['subject' => ''], 'subject'];
        yield 'subject too long' => [['subject' => 'UP ' . str_repeat('s', 300)], 'subject'];
        yield 'message too short' => [['message' => 'short'], 'message'];
        yield 'message blank' => [['message' => ''], 'message'];
        yield 'unknown urgency' => [['urgency' => 'apocalyptic'], 'urgency'];
        yield 'order id too long' => [['orderId' => str_repeat('9', 80)], 'orderId'];
        yield 'machine too long' => [['machine' => str_repeat('m', 300)], 'machine'];
    }

    public function testTicketWithoutSubjectOrMessageIsRejected(): void
    {
        $statuses = [];
        foreach (['subject', 'message'] as $missing) {
            $fields = $this->ticketFields();
            unset($fields[$missing]);
            $statuses[$missing] = $this->multipart('/api/v1/support_tickets', $this->customer, $fields, [])['status'];
        }

        self::assertSame(['subject' => 422, 'message' => 422], $statuses);
        self::assertSame(0, $this->ticketCount());
    }

    // --- helpers ----------------------------------------------------------------

    /** @param array<string, mixed> $media */
    private function assertStoredSafely(array $media, string $expectedPrefix): void
    {
        $filename = (string) ($media['filename'] ?? '');
        $filePath = (string) ($media['filePath'] ?? '');

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]*-[0-9a-f]{32}\.[a-z0-9]+$/', $filename, 'the stored name is a slug, random bits and one extension');
        self::assertSame($expectedPrefix . $filename, $filePath);
        self::assertStringNotContainsString('..', $filePath);
        self::assertContains(pathinfo($filename, PATHINFO_EXTENSION), self::SAFE_EXTENSIONS);
        self::assertStringNotContainsStringIgnoringCase('.php', $filename);

        if (str_starts_with($filePath, 'storage:')) {
            // Customers' attachments: in private storage, never under the web root.
            $stored = realpath($this->privateDirectory() . '/' . substr($filePath, strlen('storage:')));
            self::assertNotFalse($stored, 'the file exists where the response says');
            self::assertStringStartsWith(realpath($this->privateDirectory()) . DIRECTORY_SEPARATOR, $stored, 'the file is in private storage');
        } else {
            $publicDirectory = dirname($this->uploadDirectory);
            $stored = realpath($publicDirectory . $filePath);
            self::assertNotFalse($stored, 'the file exists where the response says');
            self::assertStringStartsWith(realpath($this->uploadDirectory) . DIRECTORY_SEPARATOR, $stored, 'the file is inside the upload directory');
        }
        self::assertSame([], $this->escapedFiles(), 'nothing is written outside the upload directory');
    }

    private function assertNothingStored(): void
    {
        self::assertSame([], $this->storedFiles(), 'no file is kept');
        self::assertSame([], $this->escapedFiles(), 'nothing is written outside the upload directory');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM media_item WHERE filename LIKE :s OR documentation_id = :d',
            ['s' => '%' . $this->suffix . '%', 'd' => $this->documentationId]
        ), 'no media item is kept');
    }

    /** @return list<string> files of this run in the upload directory */
    private function storedFiles(): array
    {
        if (!isset($this->uploadDirectory, $this->suffix)) {
            return [];
        }

        return array_values(array_unique([
            ...array_filter($this->stored, 'is_file'),
            ...(glob($this->uploadDirectory . '/*' . $this->suffix . '*') ?: []),
            ...(glob($this->uploadDirectory . '/documentation/*' . $this->suffix . '*') ?: []),
            ...(glob($this->privateDirectory() . '/ticket-attachments/*' . $this->suffix . '*') ?: []),
        ]));
    }

    private function privateDirectory(): string
    {
        return self::getContainer()->getParameter('kernel.project_dir') . '/var/storage';
    }

    /** @return list<string> files of this run that ended up above the upload directory */
    private function escapedFiles(): array
    {
        $public = dirname($this->uploadDirectory);
        $found = [];
        foreach ([$public, dirname($public), dirname($public, 2), sys_get_temp_dir() . '/etc', '/etc'] as $directory) {
            foreach (glob($directory . '/*' . $this->suffix . '*') ?: [] as $file) {
                if (!in_array($file, $this->sources, true)) {
                    $found[] = $file;
                }
            }
        }

        return $found;
    }

    /** @return array<string, string> */
    private function ticketFields(): array
    {
        return [
            'subject' => 'UP Ticket ' . $this->suffix,
            'message' => 'The part does not fit, please advise. ' . $this->suffix,
            'urgency' => 'high',
        ];
    }

    private function ticketCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM support_ticket WHERE user_id = :u', ['u' => $this->customer->getId()]);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function upload(string $endpoint, string $source, string $name, string $clientMimeType, bool $pastPhpLimit = false): array
    {
        $file = $this->uploadedFile($source, $name, $clientMimeType);

        return match ($endpoint) {
            'media' => $this->multipart('/api/v1/media_items', $this->admin, [], ['file' => $file], $pastPhpLimit),
            'documentation' => $this->multipart('/api/v1/documentations/' . $this->documentationId . '/media', $this->admin, [], ['file' => $file], $pastPhpLimit),
            'ticket' => $this->multipart('/api/v1/support_tickets', $this->customer, $this->ticketFields(), ['attachment' => $file], $pastPhpLimit),
        };
    }

    private function uploadedFile(string $source, string $name, string $clientMimeType): UploadedFile
    {
        return new UploadedFile($source, $name, $clientMimeType, null, true);
    }

    /** Writes an upload source of the given kind to the temporary directory. */
    private function source(string $kind, int $padTo = 0): string
    {
        $png = (string) base64_decode(self::PNG, true);
        $content = match ($kind) {
            'png' => $png,
            'png+php' => $png . "\n<?php echo shell_exec(\$_GET['c']); ?>\n",
            'jpeg' => (string) base64_decode(self::JPEG, true),
            'gif' => (string) base64_decode(self::GIF, true),
            'pdf' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n",
            'text' => "Plain notes about the order.\nSecond line.\n",
            'csv' => "part,quantity,price\nA-1,2,10.50\nB-2,1,99.00\n",
            'php' => "<?php echo shell_exec(\$_GET['c']); ?>\n",
            'html' => '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
            'svg' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'shell' => "#!/bin/sh\necho compromised\n",
            'exe' => 'MZ' . str_repeat("\0", 200),
            'zip' => "PK\x03\x04" . str_repeat("\0", 60),
            'empty' => '',
        };
        if ($padTo > strlen($content)) {
            $content .= str_repeat("\0", $padTo - strlen($content));
        }

        $path = sys_get_temp_dir() . '/reco-upload-' . $this->suffix . '-' . bin2hex(random_bytes(4));
        file_put_contents($path, $content);
        $this->sources[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed>        $fields
     * @param array<string, UploadedFile> $files
     *
     * @param bool $pastPhpLimit hand the request to the kernel directly: the test browser
     *                           replaces any file above upload_max_filesize with a failed
     *                           upload, which would hide the limits of the application
     *
     * @return array{status:int, body:array<mixed>}
     */
    private function multipart(string $url, User $as, array $fields, array $files, bool $pastPhpLimit = false): array
    {
        $this->client->getCookieJar()->clear();
        if (!$this->em->isOpen()) {
            self::getContainer()->get('doctrine')->resetManager();
            $this->em = self::getContainer()->get('doctrine')->getManager();
        }
        $this->em->clear();

        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'multipart/form-data',
        ];

        try {
            if ($pastPhpLimit) {
                return $this->decode($this->client->getKernel()->handle(Request::create($url, 'POST', $fields, [], $files, $server)));
            }
            $this->client->request('POST', $url, $fields, $files, $server);
        } catch (\Throwable $e) {
            // An error the kernel does not turn into a response is a 500 for the caller.
            return ['status' => 500, 'body' => ['detail' => $e::class . ': ' . $e->getMessage()]];
        }

        return $this->decode($this->client->getResponse());
    }

    /** @return array{status:int, body:array<mixed>} */
    private function decode(Response $response): array
    {
        $body = json_decode($response->getContent() ?: 'null', true);
        $body = is_array($body) ? $body : [];

        // Remember what was stored, so tearDown removes exactly that.
        $media = isset($body['filePath']) ? $body : ($body['attachment'] ?? null);
        if ($response->getStatusCode() === 201 && is_array($media) && isset($media['id'], $media['filePath'])) {
            if (!str_contains($media['filePath'], '..') && str_starts_with($media['filePath'], '/uploads/')) {
                $this->stored[(int) $media['id']] = dirname($this->uploadDirectory) . $media['filePath'];
            } elseif (!str_contains($media['filePath'], '..') && str_starts_with($media['filePath'], 'storage:')) {
                $this->stored[(int) $media['id']] = $this->privateDirectory() . '/' . substr($media['filePath'], strlen('storage:'));
            }
        }

        return ['status' => $response->getStatusCode(), 'body' => $body];
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName('Upload');
        $user->setPassword('not-used-in-tests');
        $user->setRoles($roles);
        $user->setClient($client);
        $this->em->persist($user);

        return $user;
    }

    /** Cleanup statement, retried when another test process holds a conflicting lock. */
    private function purge(string $sql, array $params = []): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->em->getConnection()->executeStatement($sql, $params);

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 5) {
                    throw $e;
                }
                usleep(100000 * $attempt);
            }
        }
    }
}
