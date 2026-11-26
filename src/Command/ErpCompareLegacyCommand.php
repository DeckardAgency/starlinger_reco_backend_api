<?php

namespace App\Command;

use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Service\DeliveryCostCalculator;
use App\Service\Erp\ErpOrderPayloadBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Proves the ERP message without sending anything: for orders the old webshop
 * really sent (its import_log "send_order" entries in the legacy database), builds
 * our message for the same imported order and compares it field by field.
 * The back link is ignored (it points to the old admin by nature); the delivery
 * line uses today's price lists, so price changes since then show up as differences.
 *
 * Imported orders store the old shop's item price INCLUDING VAT as unit price
 * (import maps base_price_item), while new orders store the net price that is
 * sent to abas. The comparison therefore converts imported item prices back to
 * net with the item's tax rate before comparing.
 */
#[AsCommand(name: 'app:erp:compare-legacy', description: 'Compare our ERP order messages with the ones the old webshop sent')]
final class ErpCompareLegacyCommand extends Command
{
    private const HEAD_FIELDS = ['customerID', 'portalRefID', 'shopOrderNbr', 'orderRefType', 'division', 'SBShort', 'SBMail', 'TSShort', 'TSMail', 'AMShort', 'AMMail'];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.legacy_connection')]
        private readonly Connection $legacy,
        private readonly OrderRepository $orderRepository,
        private readonly ErpOrderPayloadBuilder $payloadBuilder,
        private readonly DeliveryCostCalculator $deliveryCostCalculator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many of the newest legacy messages', '20')
            ->addOption('order', null, InputOption::VALUE_REQUIRED, 'Show both messages of one order number in full');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rows = $this->legacy->fetchAllAssociative(
            "SELECT id, created, params FROM import_log_entity WHERE name = 'send_order' AND params LIKE '%shopOrderNbr%' ORDER BY id DESC LIMIT :n",
            ['n' => (int) $input->getOption('limit')],
            ['n' => ParameterType::INTEGER],
        );

        $table = [];
        $matching = 0;
        $compared = 0;
        $seen = [];
        foreach ($rows as $row) {
            $legacy = json_decode((string) $row['params'], true);
            $number = (string) ($legacy['headData']['shopOrderNbr'] ?? '');
            // The old shop logged every resend; compare each order once (its newest message).
            if (isset($seen[$number])) {
                continue;
            }
            $seen[$number] = true;
            $order = $number !== '' ? $this->orderRepository->findOneBy(['orderNumber' => $number]) : null;
            if (!$order) {
                $table[] = [$number, substr((string) $row['created'], 0, 10), 'not imported', ''];
                continue;
            }

            $ours = self::netImportedPrices(
                $this->payloadBuilder->build($order, $this->deliveryCostCalculator->forOrder($order)),
                $order,
            );
            $differences = self::differences($legacy, $ours);
            ++$compared;
            if ($differences === []) {
                ++$matching;
            }
            $table[] = [$number, substr((string) $row['created'], 0, 10), $differences === [] ? 'same' : 'DIFFERENT', implode("\n", $differences)];

            if ($input->getOption('order') === $number) {
                $io->section('Old webshop sent');
                $io->writeln(json_encode($legacy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $io->section('New webshop would send');
                $io->writeln(json_encode($ours, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }

        $io->table(['Order', 'Sent by old shop', 'Result', 'Differences'], $table);
        $io->writeln(sprintf('%d of %d compared messages are the same.', $matching, $compared));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $payload built from an imported order
     * @return array<string, mixed> the same payload with item line totals converted to net
     */
    private static function netImportedPrices(array $payload, Order $order): array
    {
        $index = 0;
        foreach ($order->getItems() as $item) {
            $gross = (float) $payload['articlesSelected'][$index]['price'];
            $payload['articlesSelected'][$index]['price'] = number_format($gross / (1 + $item->getTaxPercent() / 100), 2, '.', '');
            ++$index;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $legacy
     * @param array<string, mixed> $ours
     * @return list<string>
     */
    public static function differences(array $legacy, array $ours): array
    {
        $differences = [];
        foreach (self::HEAD_FIELDS as $field) {
            $old = (string) ($legacy['headData'][$field] ?? '');
            $new = (string) ($ours['headData'][$field] ?? '');
            if ($old !== $new) {
                $differences[] = sprintf('%s: %s → %s', $field, $old, $new);
            }
        }

        $index = static function (array $articles): array {
            $byNumber = [];
            foreach ($articles as $article) {
                $byNumber[(string) ($article['articleNbr'] ?? '')] = $article;
            }

            return $byNumber;
        };
        $oldArticles = $index($legacy['articlesSelected'] ?? []);
        $newArticles = $index($ours['articlesSelected'] ?? []);

        foreach ($oldArticles as $number => $old) {
            $new = $newArticles[$number] ?? null;
            if ($new === null) {
                $differences[] = sprintf('%s: missing', $number);
                continue;
            }
            if ((int) $old['pcs'] !== (int) $new['pcs']) {
                $differences[] = sprintf('%s pcs: %s → %s', $number, $old['pcs'], $new['pcs']);
            }
            if (round((float) $old['price'], 2) !== round((float) $new['price'], 2)) {
                $differences[] = sprintf('%s price: %s → %s', $number, $old['price'], $new['price']);
            }
            if (round((float) ($old['weight'] ?? 0), 3) !== round((float) ($new['weight'] ?? 0), 3)) {
                $differences[] = sprintf('%s weight: %s → %s', $number, $old['weight'] ?? 0, $new['weight'] ?? 0);
            }
            if (mb_strtoupper(trim((string) ($old['name'] ?? ''))) !== mb_strtoupper(trim((string) ($new['name'] ?? '')))) {
                $differences[] = sprintf('%s name: %s → %s', $number, $old['name'] ?? '', $new['name'] ?? '');
            }
        }
        foreach (array_diff_key($newArticles, $oldArticles) as $number => $new) {
            $differences[] = sprintf('%s: extra line', $number);
        }

        return $differences;
    }
}
