<?php

namespace App\Command;

use App\Service\SecurityTokenCleaner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:security:cleanup-tokens',
    description: 'Purges expired password-reset tokens, finished invitations and expired refresh tokens.',
)]
class CleanupSecurityTokensCommand extends Command
{
    public function __construct(private readonly SecurityTokenCleaner $cleaner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'retention-days',
            null,
            InputOption::VALUE_REQUIRED,
            'Keep used/expired/revoked reset tokens and finished invitations for this many days',
            (string) SecurityTokenCleaner::DEFAULT_RETENTION_DAYS
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $retentionDays = (int) $input->getOption('retention-days');
        if ($retentionDays < 1) {
            $io->error('--retention-days must be at least 1.');

            return Command::INVALID;
        }

        $result = $this->cleaner->cleanup($retentionDays);

        $io->definitionList(
            ['Password-reset tokens marked expired' => $result['resetTokensExpired']],
            ['Password-reset tokens deleted' => $result['resetTokensDeleted']],
            ['Invitations marked expired' => $result['invitationsExpired']],
            ['Invitations deleted' => $result['invitationsDeleted']],
            ['Refresh tokens deleted' => $result['refreshTokensDeleted']],
        );
        $io->success('Security token cleanup finished.');

        return Command::SUCCESS;
    }
}
