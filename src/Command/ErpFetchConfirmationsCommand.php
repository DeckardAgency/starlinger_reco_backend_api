<?php

namespace App\Command;

use App\Entity\ErpLog;
use App\Entity\Order;
use App\Repository\ErpLogRepository;
use App\Repository\OrderRepository;
use App\Service\Erp\ErpClient;
use App\Service\Erp\ErpConfirmationImporter;
use App\Service\Erp\ErpException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safety net for abas's order confirmation (PDF). Normally the middleware's
 * /webhook/cupo/shp0/oc callback brings it in; this asks the middleware itself
 * for every order that is with abas and still has none, so a callback that
 * failed or never came costs minutes, not the confirmation.
 *
 * Run it from cron, e.g. every 10 minutes:
 *   php bin/console app:erp:fetch-confirmations
 *
 * "Not there yet" (HTTP 404) is the normal answer until staff archive the
 * confirmation and is not logged. Any other failure is logged once per order
 * while it stays the same, not on every run.
 */
#[AsCommand(name: 'app:erp:fetch-confirmations', description: 'Fetch abas order confirmations (PDF) that did not arrive through the callback')]
final class ErpFetchConfirmationsCommand extends Command
{
    use LockableTrait;

    /** abas has the order, the confirmation is still missing. */
    private const WAITING = [Order::ERP_SENT, Order::ERP_ACCEPTED];
    private const CLOSED = [Order::STATUS_CANCELED, Order::STATUS_REVERSAL];

    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ErpLogRepository $logRepository,
        private readonly ErpConfirmationImporter $importer,
        private readonly ErpClient $client,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Stop asking this many days after the order was sent to abas', '30')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the orders, ask the middleware nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->client->isConfigured()) {
            $io->warning('ERP_MIDDLEWARE_URL is not set.');

            return Command::SUCCESS;
        }
        if (!$this->lock()) {
            $io->writeln('The previous run is still working.');

            return Command::SUCCESS;
        }

        try {
            /** @var list<Order> $orders */
            $orders = $this->orderRepository->createQueryBuilder('o')
                ->where('o.isDraft = false')
                ->andWhere('o.erpStatus IN (:waiting)')
                ->andWhere('o.status NOT IN (:closed)')
                ->andWhere('o.erpSentAt >= :since')
                ->setParameter('waiting', self::WAITING)
                ->setParameter('closed', self::CLOSED)
                ->setParameter('since', new \DateTime(sprintf('-%d days', max(1, (int) $input->getOption('days')))))
                ->orderBy('o.id', 'ASC')
                ->getQuery()
                ->getResult();

            if ($orders === []) {
                $io->writeln('No order is waiting for its confirmation.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($orders as $order) {
                $result = $input->getOption('dry-run') ? 'would ask' : $this->fetch($order);
                $rows[] = [$order->getOrderNumber(), $order->getErpReference(), $order->getErpSentAt()?->format('Y-m-d H:i'), $result];
            }
            $io->table(['Order', 'Reference', 'Sent to abas', 'Result'], $rows);

            return Command::SUCCESS;
        } finally {
            $this->release();
        }
    }

    private function fetch(Order $order): string
    {
        try {
            $stored = $this->importer->import($order);
        } catch (ErpException $e) {
            if ($e->getHttpStatus() === Response::HTTP_NOT_FOUND) {
                return 'not there yet';
            }

            $last = $this->logRepository->findLatest($order, ErpLog::DIRECTION_OUT, ErpLog::KIND_DOCUMENT);
            if ($last?->getError() !== $e->getMessage()) {
                $this->log($order, $e->getHttpStatus(), $e->getResponseBody(), $e->getMessage());
            }

            return 'failed: ' . $e->getMessage();
        }

        if (!$stored) {
            // The callback stored the same PDF while this run was under way.
            return 'already there';
        }

        $this->log($order, Response::HTTP_OK, 'Order confirmation found by the scheduled check.', null);

        return 'stored';
    }

    private function log(Order $order, ?int $httpStatus, ?string $response, ?string $error): void
    {
        $this->entityManager->persist(
            (new ErpLog(ErpLog::DIRECTION_OUT, ErpLog::KIND_DOCUMENT, $order))
                ->setHttpStatus($httpStatus)
                ->setResponse($response)
                ->setError($error)
        );
        $this->entityManager->flush();
    }
}
