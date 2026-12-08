<?php

namespace App\Command;

use App\Repository\OrderRepository;
use App\Service\Erp\ErpOrderSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Catch-up for the ERP handoff: sends placed orders that are still pending or
 * failed (middleware was down longer than the automatic retries, or the worker
 * was stopped). Safe to run from cron; an order is never sent twice.
 */
#[AsCommand(name: 'app:erp:send-pending', description: 'Send placed orders that have not reached the ERP middleware yet')]
final class ErpSendPendingCommand extends Command
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ErpOrderSender $sender,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of orders', '50')
            ->addOption('max-attempts', null, InputOption::VALUE_REQUIRED, 'Skip orders that already failed this often', '20')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the orders');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->writeln(sprintf('ERP_SEND_MODE: <info>%s</info>', $this->sender->getMode()));

        if (!$this->sender->isEnabled()) {
            $io->warning('Sending is switched off (ERP_SEND_MODE=off).');

            return Command::SUCCESS;
        }

        $orders = $this->orderRepository->findWaitingForErp(
            (int) $input->getOption('max-attempts'),
            (int) $input->getOption('limit')
        );

        if ($orders === []) {
            $io->success('Nothing waiting.');

            return Command::SUCCESS;
        }

        $rows = [];
        $notSent = 0;
        foreach ($orders as $order) {
            $result = $input->getOption('dry-run') ? 'would send' : $this->sender->send($order);
            if (in_array($result, [ErpOrderSender::RESULT_FAILED, ErpOrderSender::RESULT_INVALID], true)) {
                ++$notSent;
            }
            $rows[] = [$order->getOrderNumber(), $order->getErpStatus(), $order->getErpAttempts(), $result, (string) $order->getErpError()];
        }
        $io->table(['Order', 'ERP status', 'Attempts', 'Result', 'Error'], $rows);

        // A non-zero exit code lets cron (and its mail) report the orders that still did not go out.
        if ($notSent > 0) {
            $io->error(sprintf('%d of %d orders could not be sent.', $notSent, count($orders)));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
