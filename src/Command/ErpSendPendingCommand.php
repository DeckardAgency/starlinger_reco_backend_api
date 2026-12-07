<?php

namespace App\Command;

use App\Entity\Order;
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

        /** @var list<Order> $orders */
        $orders = $this->orderRepository->createQueryBuilder('o')
            ->where('o.isDraft = false')
            ->andWhere('o.erpStatus IN (:statuses)')
            ->andWhere('o.erpAttempts < :maxAttempts')
            ->setParameter('statuses', [Order::ERP_PENDING, Order::ERP_FAILED])
            ->setParameter('maxAttempts', (int) $input->getOption('max-attempts'))
            ->orderBy('o.id', 'ASC')
            ->setMaxResults((int) $input->getOption('limit'))
            ->getQuery()
            ->getResult();

        if ($orders === []) {
            $io->success('Nothing waiting.');

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($orders as $order) {
            $result = $input->getOption('dry-run') ? 'would send' : $this->sender->send($order);
            $rows[] = [$order->getOrderNumber(), $order->getErpStatus(), $order->getErpAttempts(), $result, (string) $order->getErpError()];
        }
        $io->table(['Order', 'ERP status', 'Attempts', 'Result', 'Error'], $rows);

        return Command::SUCCESS;
    }
}
