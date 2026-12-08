<?php

namespace App\Command;

use App\Entity\MediaItem;
use App\Service\MediaUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * One-off after the deploy that keeps new ticket attachments in private storage:
 * moves the attachments uploaded before it out of public/uploads, where anyone with
 * the link could fetch them, into var/storage/ticket-attachments. Run it once; a
 * second run finds nothing to move.
 */
#[AsCommand(
    name: 'app:support:protect-attachments',
    description: 'Move support ticket attachments out of the web root into private storage',
)]
final class ProtectSupportAttachmentsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MediaUploader $uploader,
        #[Autowire('%kernel.project_dir%/var/storage')]
        private readonly string $storageDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list what would be moved');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        /** @var list<MediaItem> $attachments */
        $attachments = $this->entityManager->createQuery(
            'SELECT m FROM App\Entity\MediaItem m
             WHERE m.filePath LIKE :public
               AND m.id IN (SELECT IDENTITY(t.attachment) FROM App\Entity\SupportTicket t WHERE t.attachment IS NOT NULL)'
        )->setParameter('public', '/uploads/%')->getResult();

        $filesystem = new Filesystem();
        $moved = 0;
        $missing = 0;
        foreach ($attachments as $media) {
            $file = $this->uploader->storedFileOf($media);
            if ($file === null) {
                ++$missing;
                $io->writeln(sprintf('  missing: media %d (%s)', $media->getId(), $media->getFilePath()));
                continue;
            }

            $name = basename($file);
            if (!$dryRun) {
                $filesystem->mkdir($this->storageDirectory . '/ticket-attachments');
                $filesystem->rename($file, $this->storageDirectory . '/ticket-attachments/' . $name);
                $media->setFilePath(MediaUploader::PRIVATE_PREFIX . 'ticket-attachments/' . $name);
            }
            ++$moved;
        }

        if (!$dryRun) {
            $this->entityManager->flush();
        }

        $io->success(sprintf(
            '%s %d attachment(s) to private storage; %d listed without a file.',
            $dryRun ? 'Would move' : 'Moved',
            $moved,
            $missing
        ));

        return Command::SUCCESS;
    }
}
