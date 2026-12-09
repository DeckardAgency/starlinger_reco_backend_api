<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MediaItem;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Attachments uploaded before they went to private storage are moved out of the
 * web root once; the dry run changes nothing.
 */
final class ProtectSupportAttachmentsCommandTest extends IsolationTestCase
{
    protected static function prefix(): string
    {
        return 'protect-att';
    }

    public function testOldPublicAttachmentsAreMovedIntoPrivateStorage(): void
    {
        $uploads = (string) self::getContainer()->getParameter('media_directory');
        // A fresh checkout has no upload directory until something is uploaded.
        if (!is_dir($uploads)) {
            mkdir($uploads, 0775, true);
        }
        $name = 'old-attachment-' . $this->key . '.pdf';
        file_put_contents($uploads . '/' . $name, '%PDF-1.4 old');
        $ticket = $this->makeTicket($this->userA, true);
        $ticket->getAttachment()->setFilePath('/uploads/' . $name);
        $this->em->flush();
        $mediaId = $ticket->getAttachment()->getId();

        $dry = $this->runCommand(['--dry-run' => true]);
        self::assertStringContainsString('Would move', $dry);
        self::assertFileExists($uploads . '/' . $name);

        $this->runCommand([]);

        $private = self::getContainer()->getParameter('kernel.project_dir') . '/var/storage/ticket-attachments/' . $name;
        self::assertFileDoesNotExist($uploads . '/' . $name, 'no longer under the web root');
        self::assertFileExists($private);
        self::assertSame('storage:ticket-attachments/' . $name, $this->dbValue('SELECT file_path FROM media_item WHERE id = :id', ['id' => $mediaId]));

        // Still downloadable by the ticket's company.
        $download = $this->request('GET', '/api/v1/support_tickets/' . $ticket->getId() . '/attachment', $this->userA);
        self::assertSame(200, $download['status']);
        self::assertSame('%PDF-1.4 old', $download['raw']);
    }

    /** @param array<string, mixed> $options */
    private function runCommand(array $options): string
    {
        $this->em->clear();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:support:protect-attachments'));
        $tester->execute($options);

        return $tester->getDisplay();
    }
}
