<?php

namespace App\Command;

use App\Command\Support\FixturePassword;
use App\Enum\ProductLinkRelationType;
use App\Entity\MediaItem;
use App\Entity\Order;
use App\Entity\OrderDocument;
use App\Security\Roles;
use App\Service\MediaUploader;
use App\Service\OpenPayments;
use App\Service\OrderDocumentStorage;
use App\Service\OrderNumberSequence;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:import-production',
    description: 'Import production data from starlinger_core into RECO',
)]
class ImportProductionDataCommand extends Command
{
    /** Tables a full run empties and refills from the legacy shop (reverse dependency order). */
    private const IMPORTED_TABLES = [
        'product_discount', 'import_manual_entity', 'order_log', 'order_item', 'order',
        'order_info_message', 'order_info_request',
        'client_product_price', 'product_product_link',
        'fuel_surcharge', 'delivery_price', 'product', 'product_group',
        'delivery_type', 'address', 'user', 'warehouse',
        'client', 'country',
        'discount_client', 'discount', 'packaging_price', 'payment_type',
        'import_manual_type_entity', 'import_manual_status_entity', 'tax_type',
    ];

    /**
     * Tables the import does not fill whose rows point at users, companies or orders.
     * The import gives those ids out again from the legacy data, so these rows are
     * emptied in the same run: a reset link, an invitation, a session, an agent link,
     * a ticket or a shipment must never end up belonging to another person or order.
     */
    private const DEPENDENT_TABLES = [
        'password_reset_token', 'user_invitation', 'refresh_tokens', 'client_agent_managed_clients',
        'support_ticket', 'order_info_message_media_item', 'order_document', 'tracking_event',
        'dhl_shipment', 'erp_log',
    ];

    /** Legacy tables that must be readable and hold rows before anything is emptied. */
    private const LEGACY_CORE_TABLES = ['account_entity', 'user_entity', 'country_entity', 'product_entity', 'order_entity'];

    /**
     * The old shop's order states (order_state_entity.state_code) and their RECO status.
     * "completed" and "partially_delivered" are final states there: delivered here.
     */
    private const LEGACY_ORDER_STATES = [
        'new' => Order::STATUS_NEW,
        'in_process' => Order::STATUS_IN_PROCESS,
        'delivered' => Order::STATUS_DELIVERED,
        'completed' => Order::STATUS_DELIVERED,
        'partially_delivered' => Order::STATUS_DELIVERED,
        'canceled' => Order::STATUS_CANCELED,
        'reversal' => Order::STATUS_REVERSAL,
        'waiting_for_payment' => Order::STATUS_WAITING_FOR_PAYMENT,
        'ready_to_ship' => Order::STATUS_READY_FOR_SHIPMENT,
        'shipped' => Order::STATUS_SHIPPED,
    ];

    /**
     * The ERP state of an order the old shop already sent to abas (sent_to_erp = 1): a
     * final state. A NULL state can be sent by hand (OrderErpController::state, canSend)
     * and would be a second abas order; "confirmed" is in no list the manual send
     * (ErpOrderSender::CLAIMABLE_MANUALLY), the catch-up (OrderRepository::findWaitingForErp)
     * or the confirmation fetch (ErpFetchConfirmationsCommand::WAITING) acts on.
     */
    public const ERP_STATUS_OF_SENT_ORDERS = Order::ERP_CONFIRMED;

    /** E-mail domains of Starlinger staff: only their old admin logins stay admins (--admin-domains). */
    public const DEFAULT_ADMIN_DOMAINS = 'starlinger.com,grafit.net';

    /** product_type_id of configurable products in the old shop (CrmConstants::PRODUCT_TYPE_CONFIGURABLE); never discounted. */
    private const LEGACY_PRODUCT_TYPE_CONFIGURABLE = 2;

    private SymfonyStyle $io;
    private bool $dryRun = false;
    private int $batchSize = 100;
    private ?string $storeFilter = null;
    /** The old shop's web/Documents/order_document directory (abas PDFs); null: not imported. */
    private ?string $documentsDir = null;
    /** The old shop's web/Documents/Products directory (product pictures); null: not imported. */
    private ?string $imagesDir = null;
    private string $preferredStore = '3'; // English store
    private array $currencyMap = [];
    private array $orderStateMap = [];
    private array $cityMap = [];
    private array $taxTypeMap = []; // legacy tax_type id to percent
    private array $accountUserMap = []; // account_id to first user_id
    /** @var array<int, int> legacy contact id => the user it is (its login, or the user made from it) */
    private array $contactUserMap = [];
    /** @var list<string> e-mail domains whose old admins keep admin rights (--admin-domains) */
    private array $adminDomains = [];
    private array $importedIds = [];
    private array $stats = [];
    /** @var array<int, list<array{configurationId: int, options: list<int>}>> legacy rule id => its understood product conditions */
    private array $discountRuleConditions = [];
    /** @var array<string, int> "company:product" => the rule whose price the old shop stored for it (product_account_price_entity.type) */
    private array $legacyRulePrices = [];

    public function __construct(
        private readonly Connection $legacyConnection,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly OrderNumberSequence $orderNumbers,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly OrderDocumentStorage $documentStorage,
        private readonly OpenPayments $openPayments,
        private readonly MediaUploader $mediaUploader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate import without writing data')
            ->addOption('entity', null, InputOption::VALUE_OPTIONAL, 'Import only a specific entity (e.g. tax_type, product)')
            ->addOption('batch-size', null, InputOption::VALUE_OPTIONAL, 'Batch size for large tables', 100)
            ->addOption('store-id', null, InputOption::VALUE_OPTIONAL, 'Filter by store ID (from show_on_store)', null)
            ->addOption('documents-dir', null, InputOption::VALUE_REQUIRED, "The old shop's web/Documents/order_document directory: imports the abas order confirmation PDFs")
            ->addOption('images-dir', null, InputOption::VALUE_REQUIRED, "The old shop's web/Documents/Products directory: imports the product pictures (replacing the products' pictures)")
            ->addOption('admin-domains', null, InputOption::VALUE_REQUIRED, 'Comma-separated e-mail domains whose old admin logins keep admin rights; other old admins are imported without them and inactive', self::DEFAULT_ADMIN_DOMAINS)
            ->addOption('default-password', null, InputOption::VALUE_OPTIONAL, 'Password for imported users without a legacy hash (dev and test: the development default; elsewhere: random, users reset it)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Allow a writing run outside dev and test, or a full run without a terminal outside prod');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $this->dryRun = $input->getOption('dry-run');
        $this->batchSize = (int) $input->getOption('batch-size');
        $this->storeFilter = $input->getOption('store-id');
        $this->documentsDir = $input->getOption('documents-dir');
        $this->adminDomains = array_values(array_filter(array_map(
            static fn (string $domain): string => strtolower(trim($domain)),
            explode(',', (string) $input->getOption('admin-domains'))
        )));
        if ($this->documentsDir !== null && !is_dir($this->documentsDir)) {
            $this->io->error(sprintf('--documents-dir: "%s" is not a directory', $this->documentsDir));

            return Command::FAILURE;
        }
        $this->imagesDir = $input->getOption('images-dir');
        if ($this->imagesDir !== null && !is_dir($this->imagesDir)) {
            $this->io->error(sprintf('--images-dir: "%s" is not a directory', $this->imagesDir));

            return Command::FAILURE;
        }
        try {
            $defaultPassword = FixturePassword::forImport($input->getOption('default-password'));
        } catch (\RuntimeException $e) {
            $this->io->error($e->getMessage() . ' Nothing was changed.');

            return Command::FAILURE;
        }

        $this->io->title('Import Production Data' . ($this->dryRun ? ' [DRY RUN]' : ''));

        if ($this->storeFilter) {
            $this->io->note("Filtering by store ID: {$this->storeFilter}");
        }

        $entityFilter = $input->getOption('entity');
        $fullRun = !$this->dryRun && !$entityFilter;
        $legacy = $this->legacyConnection;
        $conn = $this->entityManager->getConnection();

        if (!$this->dryRun && !$this->confirmWrite($input, $fullRun, $conn)) {
            return Command::FAILURE;
        }

        try {
            // Nothing is emptied unless the source can be read: a missing or wrong
            // LEGACY_DATABASE_URL must end the run, not leave an empty database.
            $this->assertLegacySourceIsReadable($legacy);
            $this->buildLookupMaps($legacy);

            if ($fullRun) {
                $this->emptyTables($conn);
            }

            // Import in dependency order
            $importOrder = [
                // Level 1: independent
                'tax_type' => 'importTaxTypes',
                'import_manual_status' => 'importImportManualStatuses',
                'import_manual_type' => 'importImportManualTypes',
                'payment_type' => 'importPaymentTypes',
                'packaging_price' => 'importPackagingPrices',
                'discount' => 'importDiscounts',
                // Level 2
                'country' => 'importCountries',
                'client' => 'importClients',
                'discount_client' => 'importDiscountClients',
                // Level 3
                'warehouse' => 'importWarehouses',
                'user' => 'importUsers',
                'address' => 'importAddresses',
                // Level 4
                'delivery_type' => 'importDeliveryTypes',
                'product_group' => 'importProductGroups',
                // Level 5
                'delivery_price' => 'importDeliveryPrices',
                'fuel_surcharge' => 'importFuelSurcharges',
                'product' => 'importProducts',
                'product_image' => 'importProductImages',
                // Level 6
                'product_product_link' => 'importProductProductLinks',
                'client_product_price' => 'importClientProductPrices',
                'order' => 'importOrders',
                'order_item' => 'importOrderItems',
                'order_log' => 'importOrderLogs',
                'order_document' => 'importOrderDocuments',
                'product_discount' => 'importProductDiscounts',
                'import_manual' => 'importImportManuals',
            ];

            foreach ($importOrder as $key => $method) {
                if ($entityFilter && $entityFilter !== $key) {
                    continue;
                }
                $this->$method($legacy, $conn, $defaultPassword);
            }

            if (!$entityFilter || in_array($entityFilter, ['order', 'order_item'], true)) {
                $this->settleOpenPayments($conn);
            }
            if (!$entityFilter || in_array($entityFilter, ['product', 'client_product_price'], true)) {
                $this->roundPricesToCents($conn);
            }

            $this->io->section('Import Summary');
            $summaryRows = [];
            foreach ($this->stats as $entity => $count) {
                $summaryRows[] = [$entity, $count];
            }
            $this->io->table(['Entity', 'Rows Imported'], $summaryRows);

            $this->io->success('Import complete' . ($this->dryRun ? ' (dry run, no data written)' : ''));
            return Command::SUCCESS;

        } catch (\Exception $e) {
            $this->io->error(['Import failed:', $e->getMessage(), $e->getTraceAsString()]);
            return Command::FAILURE;
        }
    }

    /**
     * A writing run needs a deliberate operator. Outside dev and test it needs --force.
     * A full run (it empties the database) and any writing run in prod also need the
     * database name typed at the prompt; without a terminal only a non-prod full run
     * with --force goes ahead.
     */
    private function confirmWrite(InputInterface $input, bool $fullRun, Connection $conn): bool
    {
        $database = (string) $conn->getDatabase();
        $isDevelopment = in_array($this->environment, ['dev', 'test'], true);
        $isProduction = $this->environment === 'prod';
        $what = $fullRun
            ? sprintf(
                'empty %d tables of the database "%s" and refill them from the legacy shop',
                count(self::IMPORTED_TABLES) + count(self::DEPENDENT_TABLES),
                $database
            )
            : sprintf('write into the database "%s"', $database);

        if (!$isDevelopment && !$input->getOption('force')) {
            $this->io->error(sprintf('This run would %s (APP_ENV=%s). Pass --force to run it here. Nothing was changed.', $what, $this->environment));

            return false;
        }

        if (!$fullRun && !$isProduction) {
            return true;
        }

        if (!$input->isInteractive()) {
            if ($isProduction || !$input->getOption('force')) {
                $this->io->error(sprintf(
                    'This run would %s. Confirm it at a terminal%s. Nothing was changed.',
                    $what,
                    $isProduction ? '' : ' or pass --force'
                ));

                return false;
            }

            return true;
        }

        $answer = $this->io->ask(sprintf('This run will %s. Type the database name to continue', $what));
        if ($answer !== $database) {
            $this->io->error('The name did not match. Nothing was changed.');

            return false;
        }

        return true;
    }

    private function assertLegacySourceIsReadable(Connection $legacy): void
    {
        foreach (self::LEGACY_CORE_TABLES as $table) {
            try {
                $rows = (int) $legacy->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
            } catch (\Throwable $e) {
                throw new \RuntimeException(sprintf('The legacy database cannot be read (%s). Nothing was changed.', $table), 0, $e);
            }
            if ($rows === 0) {
                throw new \RuntimeException(sprintf('The legacy table %s is empty. Nothing was changed.', $table));
            }
        }
    }

    /** Empties the imported and the dependent tables. A table that does not exist yet is skipped; any other failure ends the run. */
    private function emptyTables(Connection $conn): void
    {
        $this->io->section('Clearing existing data');
        $existing = array_map('strtolower', $conn->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
        ));

        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ([...self::DEPENDENT_TABLES, ...self::IMPORTED_TABLES] as $table) {
                if (in_array($table, $existing, true)) {
                    $conn->executeStatement('TRUNCATE TABLE ' . $conn->quoteIdentifier($table));
                }
            }
        } finally {
            $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->io->writeln('  All tables emptied');
    }

    private function buildLookupMaps(Connection $legacy): void
    {
        $this->io->section('Building lookup maps...');

        // Currency map: id to code
        try {
            $currencies = $legacy->fetchAllAssociative('SELECT id, code FROM currency_entity');
            foreach ($currencies as $row) {
                $this->currencyMap[(int) $row['id']] = $row['code'];
            }
            $this->io->writeln(sprintf('  Currency map: %d entries', count($this->currencyMap)));
        } catch (\Exception $e) {
            $this->io->warning('Could not build currency map: ' . $e->getMessage());
        }

        // Tax type map: id to percent (for order_item tax_percent)
        try {
            $taxTypes = $legacy->fetchAllAssociative('SELECT id, percent FROM tax_type_entity');
            foreach ($taxTypes as $row) {
                $this->taxTypeMap[(int) $row['id']] = (float) $row['percent'];
            }
        } catch (\Exception $e) {
            $this->io->warning('Could not build tax type map: ' . $e->getMessage());
        }

        // Order state map: legacy state id => RECO status, by the old shop's state_code.
        // An order or history entry in a state without a mapping ends the run here,
        // before anything is emptied: it must never quietly become "new".
        $unmapped = [];
        foreach ($legacy->fetchAllAssociative('SELECT id, state_code FROM order_state_entity') as $row) {
            $status = self::LEGACY_ORDER_STATES[strtolower(trim((string) $row['state_code']))] ?? null;
            if ($status === null) {
                $unmapped[(int) $row['id']] = (string) $row['state_code'];
                continue;
            }
            $this->orderStateMap[(int) $row['id']] = $status;
        }
        $usedStates = array_map('intval', $legacy->fetchFirstColumn(
            'SELECT DISTINCT o.order_state_id FROM order_entity o WHERE o.entity_state_id = 1 OR o.entity_state_id IS NULL
             UNION SELECT DISTINCT h.order_state_id FROM order_state_history_entity h JOIN order_entity o ON o.id = h.order_id
             WHERE (o.entity_state_id = 1 OR o.entity_state_id IS NULL) AND (h.entity_state_id = 1 OR h.entity_state_id IS NULL)'
        ));
        $missing = array_diff($usedStates, array_keys($this->orderStateMap));
        if ($missing !== []) {
            throw new \RuntimeException(sprintf(
                'Orders of the old shop are in states the import cannot map (%s). Add them to LEGACY_ORDER_STATES. Nothing was changed.',
                implode(', ', array_map(static fn (int $id): string => sprintf('%d "%s"', $id, $unmapped[$id] ?? 'unknown state'), $missing))
            ));
        }
        $this->io->writeln(sprintf('  Order state map: %d entries', count($this->orderStateMap)));
        if ($unmapped !== []) {
            $this->io->writeln(sprintf('  Order states without a mapping, used by no imported order: %s', implode(', ', $unmapped)));
        }

        // City map: load only the cities referenced by addresses and warehouses (city_entity has 2.8M rows)
        try {
            $cityIds = [];
            $addrCities = $legacy->fetchAllAssociative('SELECT DISTINCT city_id FROM address_entity WHERE city_id IS NOT NULL AND city_id > 0');
            foreach ($addrCities as $r) {
                $cityIds[] = (int) $r['city_id'];
            }
            $whCities = $legacy->fetchAllAssociative('SELECT DISTINCT city_id FROM warehouse_entity WHERE city_id IS NOT NULL AND city_id > 0');
            foreach ($whCities as $r) {
                $cityIds[] = (int) $r['city_id'];
            }
            // Collect city_ids from order address snapshots (needed to compose "street, city" order addresses)
            $orderCities = $legacy->fetchAllAssociative(
                'SELECT DISTINCT account_shipping_city_id AS city_id FROM order_entity WHERE account_shipping_city_id IS NOT NULL AND account_shipping_city_id > 0
                 UNION SELECT DISTINCT account_billing_city_id FROM order_entity WHERE account_billing_city_id IS NOT NULL AND account_billing_city_id > 0'
            );
            foreach ($orderCities as $r) {
                $cityIds[] = (int) $r['city_id'];
            }
            $cityIds = array_unique($cityIds);

            if (!empty($cityIds)) {
                $placeholders = implode(',', $cityIds);
                // postal_code and country_id also live on city_entity (address_entity has neither)
                $cities = $legacy->fetchAllAssociative("SELECT id, name, postal_code, country_id FROM city_entity WHERE id IN ({$placeholders})");
                foreach ($cities as $row) {
                    $this->cityMap[(int) $row['id']] = [
                        'name' => $row['name'],
                        'postal_code' => $row['postal_code'] ?? null,
                        'country_id' => !empty($row['country_id']) ? (int) $row['country_id'] : null,
                    ];
                }
            }
            $this->io->writeln(sprintf('  City map: %d entries (filtered from referenced)', count($this->cityMap)));
        } catch (\Exception $e) {
            $this->io->warning('Could not build city map: ' . $e->getMessage());
        }
    }

    private function matchesStoreFilter(?string $showOnStore): bool
    {
        if (!$this->storeFilter) {
            return true;
        }
        if (empty($showOnStore)) {
            return false;
        }

        // Format is {"3":1,"6":1}: keys are store IDs, values are 1/0
        $decoded = @json_decode($showOnStore, true);
        if (is_array($decoded)) {
            return !empty($decoded[$this->storeFilter]);
        }

        // Try PHP unserialize as fallback
        $decoded = @unserialize($showOnStore);
        if (is_array($decoded)) {
            return !empty($decoded[$this->storeFilter]);
        }

        return false;
    }

    /**
     * Safely convert a value to 0 or 1 for TINYINT boolean columns.
     * Handles empty strings, null, and other edge cases that MySQL strict mode rejects.
     */
    /**
     * The abas order confirmations the old shop stored per order (file_source "cupo"),
     * so imported orders keep their PDF. Staff printouts (no source) are not imported:
     * the new shop generates the printout on demand.
     */
    private function importOrderDocuments(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing OrderDocuments (abas order confirmations)');
        if ($this->documentsDir === null) {
            $this->io->writeln('  Skipped: pass --documents-dir=<old shop>/web/Documents/order_document to import them');

            return;
        }

        $source = $legacy->fetchAllAssociative(
            "SELECT d.order_id, d.file, d.created, o.increment_id
             FROM order_document_entity d JOIN order_entity o ON o.id = d.order_id
             WHERE (d.entity_state_id = 1 OR d.entity_state_id IS NULL) AND d.file_source = 'cupo'
             ORDER BY d.id"
        );
        $rows = [];
        $missing = [];
        $seen = [];
        foreach ($source as $row) {
            $orderId = (int) $row['order_id'];
            if (!isset($this->importedIds['order'][$orderId])) {
                continue;
            }
            // basename(): the file name comes from the database, never a path
            $path = rtrim($this->documentsDir, '/') . '/' . basename((string) $row['file']);
            if (!is_file($path)) {
                $missing[] = basename((string) $row['file']);
                continue;
            }
            $bytes = (string) file_get_contents($path);
            $sha1 = sha1($bytes);
            if (isset($seen[$orderId][$sha1])) {
                continue; // the same PDF delivered twice
            }
            $seen[$orderId][$sha1] = true;

            $rows[] = [
                'order_id' => $orderId,
                'type' => OrderDocument::TYPE_ORDER_CONFIRMATION,
                'file_name' => $this->dryRun ? '' : $this->documentStorage->saveForOrderNumber(
                    (string) ($row['increment_id'] ?: 'ORD-' . $orderId),
                    OrderDocument::TYPE_ORDER_CONFIRMATION,
                    $bytes
                ),
                'sha1' => $sha1,
                'size' => strlen($bytes),
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
            ];
        }

        if ($missing !== []) {
            $this->io->warning(sprintf('%d PDF file(s) not found in %s: %s', count($missing), $this->documentsDir, implode(', ', array_slice($missing, 0, 10))));
        }
        $this->io->writeln(sprintf('  Found %d abas order confirmations', count($rows)));
        $this->importBatch($conn, 'order_document', $rows);
        $this->stats['OrderDocument'] = count($rows);
    }

    /**
     * amount_spent means OPEN PAYMENTS here (Nov 2026), not the old shop's lifetime
     * total: delivered orders count as paid (the rule of migration Version20261115120000),
     * and each company starts with items + delivery of its unpaid, not cancelled orders.
     */
    private function settleOpenPayments(Connection $conn): void
    {
        $this->io->section('Paid orders and open payments');
        if ($this->dryRun) {
            $this->io->writeln('  Dry run: skipped');

            return;
        }

        $paid = $conn->executeStatement(
            "UPDATE `order` SET paid_at = COALESCE(updated_at, created_at, NOW()) WHERE status = 'delivered' AND paid_at IS NULL"
        );
        $this->openPayments->recompute($conn);
        $this->io->writeln(sprintf('  %d delivered orders marked paid; amount spent = open payments (items + delivery) per company', $paid));
    }

    /**
     * Prices have at most 2 decimals (App\Validator\Cents). The old shop stores 4; a
     * legacy catalogue or customer price with more than 2 is rounded to cents here and
     * named, so the admin can check it (the July 2026 copy of production has none).
     */
    private function roundPricesToCents(Connection $conn): void
    {
        if ($this->dryRun) {
            return;
        }

        $rounded = [];
        foreach (['product' => 'part_no', 'client_product_price' => 'id'] as $table => $label) {
            foreach ($conn->fetchAllAssociative(sprintf('SELECT id, %s AS label, price FROM %s', $label, $table)) as $row) {
                $price = (float) $row['price'];
                $cents = round($price, 2);
                if ($cents !== $price) {
                    $conn->update($table, ['price' => $cents], ['id' => $row['id']]);
                    $rounded[] = sprintf('%s %s: %s to %.2f', $table, $row['label'], $row['price'], $cents);
                }
            }
        }

        if ($rounded !== []) {
            $this->io->warning(array_merge(['Prices with more than 2 decimals, rounded to cents:'], $rounded));
        }
    }

    /**
     * The old shop never deletes a row: "delete" sets entity_state_id = 2 and hides
     * it everywhere. Rows that history refers to (products, contacts, countries,
     * types, groups) are imported inactive; price rows, links and orders are skipped.
     */
    private function isLive(array $row): bool
    {
        return !isset($row['entity_state_id']) || (int) $row['entity_state_id'] === 1;
    }

    private function toBool($value): int
    {
        if ($value === '' || $value === null) {
            return 0;
        }
        return (int) (bool) $value;
    }

    /** A legacy DATETIME as stored, or null for an empty or zero date. */
    private function legacyDateTime(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        return $value;
    }

    /**
     * Extract a scalar value from a potential JSON per-store field.
     * Returns the raw value if not JSON, or the preferred store's value if JSON.
     */
    private function extractLocalizedValue($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || $value[0] !== '{') {
            return $value;
        }
        $decoded = @json_decode($value, true);
        if (!is_array($decoded)) {
            return $value;
        }
        return $decoded[$this->preferredStore] ?? $decoded['3'] ?? reset($decoded) ?: null;
    }

    /**
     * Extract localized name from JSON format {"3":"English name","6":"German name"}
     */
    private function extractLocalizedName(?string $jsonName, string $fallback = 'Unknown'): string
    {
        if (empty($jsonName)) {
            return $fallback;
        }

        $decoded = @json_decode($jsonName, true);
        if (!is_array($decoded)) {
            // Plain string, not JSON
            return $jsonName;
        }

        // Prefer English store (3), then German store (6), then first value
        return $decoded[$this->preferredStore]
            ?? $decoded['3']
            ?? reset($decoded)
            ?: $fallback;
    }

    private function importBatch(Connection $conn, string $table, array $rows): void
    {
        if ($this->dryRun || empty($rows)) {
            return;
        }

        $conn->beginTransaction();
        try {
            // Disable FK checks for ID setting
            $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

            foreach ($rows as $row) {
                // Sanitize zero dates in all datetime columns
                foreach ($row as $key => $value) {
                    if (is_string($value) && str_starts_with($value, '0000-00-00')) {
                        $row[$key] = date('Y-m-d H:i:s');
                    }
                }
                $conn->insert($table, $row);
            }

            $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            $conn->commit();
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    private function resetAutoIncrement(Connection $conn, string $table): void
    {
        if ($this->dryRun) {
            return;
        }

        try {
            // Strip backticks if already present to avoid double-escaping
            $cleanTable = trim($table, '`');
            $maxId = $conn->fetchOne("SELECT COALESCE(MAX(id), 0) FROM `{$cleanTable}`");
            $conn->executeStatement("ALTER TABLE `{$cleanTable}` AUTO_INCREMENT = " . ((int) $maxId + 1));
        } catch (\Exception $e) {
            $this->io->warning("Could not reset AUTO_INCREMENT for {$table}: " . $e->getMessage());
        }
    }

    // Level 1: independent

    private function importTaxTypes(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing TaxTypes');
        $source = $legacy->fetchAllAssociative('SELECT * FROM tax_type_entity');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'] ?? 'Unknown',
                'percent' => $row['percent'] ?? '0.00',
                'remote_id' => isset($row['remote_id']) ? (int) $row['remote_id'] : null,
                'is_active' => $this->toBool($row['is_active'] ?? 1),
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['tax_type'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d tax types', count($rows)));
        $this->importBatch($conn, 'tax_type', $rows);
        $this->resetAutoIncrement($conn, 'tax_type');
        $this->stats['TaxType'] = count($rows);
    }

    private function importImportManualStatuses(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ImportManualStatuses');
        $source = $legacy->fetchAllAssociative('SELECT * FROM import_manual_status_entity');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'] ?? null,
                'created_at' => $row['created'] ?? $row['created_at'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? $row['updated_at'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d import manual statuses', count($rows)));
        $this->importBatch($conn, 'import_manual_status_entity', $rows);
        $this->resetAutoIncrement($conn, 'import_manual_status_entity');
        $this->stats['ImportManualStatus'] = count($rows);
    }

    private function importImportManualTypes(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ImportManualTypes');
        $source = $legacy->fetchAllAssociative('SELECT * FROM import_manual_type_entity');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'] ?? null,
                'manager_code' => $row['manager_code'] ?? null,
                'method' => $row['method'] ?? null,
                'estimated_duration' => isset($row['estimated_duration']) ? (int) $row['estimated_duration'] : null,
                'manual_type_code' => $row['manual_type_code'] ?? null,
                'send_email' => isset($row['send_email']) ? $this->toBool($row['send_email']) : null,
                'email_template_code' => $row['email_template_code'] ?? null,
                'created_at' => $row['created'] ?? $row['created_at'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? $row['updated_at'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d import manual types', count($rows)));
        $this->importBatch($conn, 'import_manual_type_entity', $rows);
        $this->resetAutoIncrement($conn, 'import_manual_type_entity');
        $this->stats['ImportManualType'] = count($rows);
    }

    private function importPaymentTypes(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing PaymentTypes');
        $source = $legacy->fetchAllAssociative('SELECT * FROM payment_type_entity');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $this->extractLocalizedName($row['name'] ?? null, 'Unknown'),
                'short_description' => $this->extractLocalizedValue($row['short_description'] ?? $row['description'] ?? null),
                'enable_installments' => $this->toBool($row['enable_installments'] ?? 0),
                'remote_code' => $row['remote_code'] ?? null,
                'fiscal_code' => $row['fiscal_code'] ?? null,
                'payment_fee' => $this->extractLocalizedValue($row['payment_fee'] ?? null),
                'min_cart_total' => $this->extractLocalizedValue($row['min_cart_total'] ?? null),
                'max_cart_total' => $this->extractLocalizedValue($row['max_cart_total'] ?? null),
                'color' => $row['color'] ?? null,
                'icon' => $row['icon'] ?? null,
                'allow_recurring_payment' => $this->toBool($row['allow_recurring_payment'] ?? 0),
                'recurring_days_reminder' => isset($row['recurring_days_reminder']) ? (int) $row['recurring_days_reminder'] : null,
                'use_as_default' => $this->toBool($this->extractLocalizedValue($row['use_as_default'] ?? null) ?? 0),
                'is_active' => $this->isLive($row) ? $this->toBool($row['is_active'] ?? $row['active'] ?? 1) : 0,
                'sort_order' => (int) ($row['sort_order'] ?? $row['ord'] ?? 0),
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d payment types', count($rows)));
        $this->importBatch($conn, 'payment_type', $rows);
        $this->resetAutoIncrement($conn, 'payment_type');
        $this->stats['PaymentType'] = count($rows);
    }

    private function importPackagingPrices(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing PackagingPrices');
        $source = $legacy->fetchAllAssociative('SELECT * FROM packaging_price_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'] ?? null,
                'size_from' => $row['size_from'] ?? null,
                'size_to' => $row['size_to'] ?? null,
                'price_base' => $row['price_base'] ?? '0.0000',
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d packaging prices', count($rows)));
        $this->importBatch($conn, 'packaging_price', $rows);
        $this->resetAutoIncrement($conn, 'packaging_price');
        $this->stats['PackagingPrice'] = count($rows);
    }

    /**
     * Imports discount_catalog_entity (the old shop's discount rules) into discount.
     * Legacy percent is positive = discount;
     * RECO stores a signed adjustment (negative = discount, positive = markup) and
     * has no validity window: a legacy discount that is deleted, outside its window or
     * without a percent is imported inactive so it cannot start applying (the same rule
     * the former migration Version20261018140000 applied to existing data).
     *
     * A rule selects the products it applies to (importProductDiscounts links them). A
     * rule whose selection the import does not understand is imported inactive: without
     * product links a discount would apply to every product.
     */
    private function importDiscounts(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Discounts');
        $source = $legacy->fetchAllAssociative('SELECT * FROM discount_catalog_entity');
        $rows = [];
        $now = date('Y-m-d H:i:s');
        $deactivated = 0;
        $notUnderstood = [];

        foreach ($source as $row) {
            $legacyPercent = $row['discount_percent'] ?? $row['discount'] ?? null;
            $isActive = $this->toBool($row['is_active'] ?? $row['active'] ?? 1);

            $from = $row['date_from'] ?? null;
            $to = $row['date_to'] ?? null;
            $outsideWindow = ($from && !str_starts_with($from, '0000-00-00') && $from > $now)
                || ($to && !str_starts_with($to, '0000-00-00') && $to < $now);
            if ($isActive && (!$this->isLive($row) || $outsideWindow || (float) $legacyPercent == 0.0)) {
                $isActive = 0;
                $deactivated++;
            }

            $conditions = $this->legacyRuleConditions($legacy, $row['rules'] ?? null);
            if ($conditions === null) {
                $isActive = 0;
                $notUnderstood[] = sprintf('%d "%s"', $row['id'], $row['name'] ?? '');
            } else {
                $this->discountRuleConditions[(int) $row['id']] = $conditions;
            }

            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'] ?? 'Unknown',
                'is_active' => $isActive,
                'adjustment_percent' => $this->legacyPercentToAdjustment($legacyPercent) ?? '0.0000',
                'rules' => !empty($row['rules']) ? $row['rules'] : null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['discount'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d discounts', count($rows)));
        if ($deactivated > 0) {
            $this->io->writeln(sprintf('  %d imported inactive (deleted, outside their legacy validity window or without a percent)', $deactivated));
        }
        if ($notUnderstood !== []) {
            $this->io->warning(sprintf(
                'Imported inactive, their product rules are not understood (check the products and activate them in the admin): %s',
                implode(', ', $notUnderstood)
            ));
        }
        $this->importBatch($conn, 'discount', $rows);
        $this->resetAutoIncrement($conn, 'discount');
        $this->stats['Discount'] = count($rows);
    }

    /**
     * The product conditions of a legacy discount rule, in the one shape production
     * uses: product attributes ("s_<configuration id>", e.g. s_324 "Discount group")
     * that hold one of the given options. All conditions must hold. No rules at all
     * select every product, as in the old shop. Null: a shape the import does not know.
     *
     * @return list<array{configurationId: int, options: list<int>}>|null
     */
    private function legacyRuleConditions(Connection $legacy, ?string $rules): ?array
    {
        if ($rules === null || trim($rules) === '') {
            return [];
        }
        $decoded = json_decode($rules, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }

        $conditions = [];
        foreach ($decoded as $rule) {
            $attributeId = $rule['attributeId'] ?? null;
            $value = $rule['search']['value'] ?? null;
            $value = is_scalar($value) ? str_replace(' ', '', (string) $value) : '';
            $valuePattern = match ($rule['search_type'] ?? null) {
                'in' => '/^\d+(,\d+)*$/',
                'eq' => '/^\d+$/',
                default => null,
            };
            if ($valuePattern === null || !preg_match($valuePattern, $value)
                || !is_string($attributeId) || !preg_match('/^s_(\d+)$/', $attributeId, $attribute)) {
                return null;
            }
            // Type 3 attributes are free text: the old shop compares their attribute_value, not an option.
            $type = $legacy->fetchOne(
                'SELECT s_product_attribute_configuration_type_id FROM s_product_attribute_configuration_entity WHERE id = ?',
                [(int) $attribute[1]]
            );
            if ($type === false || (int) $type === 3) {
                return null;
            }
            $conditions[] = ['configurationId' => (int) $attribute[1], 'options' => array_map('intval', explode(',', $value))];
        }

        return $conditions;
    }

    /**
     * The legacy products a rule selects, with the old shop's own query
     * (DiscountRulesManager::recalculateDiscountRules): not deleted, not excluded from
     * discounts, not a configurable product, and every condition holds.
     *
     * @param list<array{configurationId: int, options: list<int>}> $conditions
     * @return list<int>
     */
    private function legacyRuleProductIds(Connection $legacy, array $conditions): array
    {
        $joins = '';
        foreach ($conditions as $i => $condition) {
            // Integers only (legacyRuleConditions), so they are written into the SQL.
            $joins .= sprintf(
                ' JOIN s_product_attributes_link_entity c%1$d ON c%1$d.product_id = p.id'
                . ' AND c%1$d.s_product_attribute_configuration_id = %2$d AND c%1$d.configuration_option IN (%3$s)',
                $i,
                $condition['configurationId'],
                implode(',', $condition['options'])
            );
        }

        return array_map('intval', $legacy->fetchFirstColumn(
            'SELECT DISTINCT p.id FROM product_entity p' . $joins
            . ' WHERE p.entity_state_id = 1 AND (p.exclude_from_discounts IS NULL OR p.exclude_from_discounts = 0)'
            . ' AND p.product_type_id NOT IN (' . self::LEGACY_PRODUCT_TYPE_CONFIGURABLE . ') ORDER BY p.id'
        ));
    }

    /**
     * Legacy percentages are positive numbers meaning "x % off"; RECO stores them
     * signed (negative = discount). Null stays null, 0 stays "0.0000".
     */
    private function legacyPercentToAdjustment(mixed $legacyPercent): ?string
    {
        if ($legacyPercent === null || $legacyPercent === '') {
            return null;
        }
        $value = (float) $legacyPercent;

        return number_format($value == 0.0 ? 0.0 : -$value, 4, '.', '');
    }

    // Level 2: depends on level 1

    private function importCountries(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Countries');
        $source = $legacy->fetchAllAssociative('SELECT * FROM country_entity');
        $rows = [];

        foreach ($source as $row) {
            // Legacy tax_type_id is NULL for all rows but reco country.tax_type_id is NOT NULL:
            // default to standard tax type 1 (matches existing production-reco data)
            $taxTypeId = !empty($row['tax_type_id']) ? (int) $row['tax_type_id'] : 1;
            $countryName = $this->extractLocalizedName($row['name'] ?? null, 'Unknown');
            $code = $row['code'] ?? null;
            if (empty($code)) {
                // Generate 2-char code: first char of name + last digit of ID
                $firstChar = strtoupper(substr($countryName, 0, 1));
                $code = $firstChar . ((int) $row['id'] % 10);
            }
            // Ensure code is max 2 chars and unique
            $code = substr($code, 0, 2);
            static $usedCodes = [];
            if (isset($usedCodes[$code])) {
                // Use first char + cycling second char (A-Z, 0-9)
                $base = $code[0];
                for ($c = 'A'; $c <= 'Z'; $c++) {
                    $alt = $base . $c;
                    if (!isset($usedCodes[$alt])) {
                        $code = $alt;
                        break;
                    }
                }
            }
            $usedCodes[$code] = true;

            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $countryName,
                'code' => $code,
                'european_union' => $this->toBool($row['european_union'] ?? $row['eu'] ?? 0),
                'dhl_zone' => isset($row['dhl_zone_id']) ? (int) $row['dhl_zone_id'] : null,
                'tax_type_id' => $taxTypeId,
                'is_active' => $this->isLive($row) ? $this->toBool($row['is_active'] ?? $row['active'] ?? 1) : 0,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['country'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d countries', count($rows)));
        $this->importBatch($conn, 'country', $rows);
        $this->resetAutoIncrement($conn, 'country');
        $this->stats['Country'] = count($rows);
    }

    private function importClients(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Clients');
        // account_entity has no show_on_store column, so all accounts are imported
        $source = $legacy->fetchAllAssociative('SELECT * FROM account_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];
        $withoutAbasNumber = [];
        $notCustomers = [];
        $vatExemptCompanies = [];
        [$confirmationCc, $confirmationBcc] = $this->legacyOrderConfirmationCopies($legacy);

        foreach ($source as $row) {
            $id = (int) $row['id'];
            $name = trim((string) ($row['name'] ?? ''));
            // The abas customer number. None: left empty, so the ERP handoff refuses the
            // company's orders (ErpOrderPayloadBuilder), never an invented number.
            $code = trim((string) ($row['code'] ?? '')) ?: null;
            $vatNumber = trim((string) ($row['oib'] ?? '')) ?: null;
            // Neither an abas nor a VAT number: no customer, but a record the old software
            // created per staff or test login (none of them ever ordered). Inactive.
            $isCustomer = $code !== null || $vatNumber !== null;
            if ($code === null) {
                $withoutAbasNumber[] = $id;
            }
            if (!$isCustomer) {
                $notCustomers[] = $id;
            }
            // The old shop taxes a company with a tax type at that type's rate, items and
            // delivery alike (resolveQuoteItemTaxPercent, getDeliveryTaxPercent): 0 % = no VAT.
            $vatExempt = !empty($row['tax_type_id']) && ($this->taxTypeMap[(int) $row['tax_type_id']] ?? null) === 0.0;
            if ($vatExempt) {
                $vatExemptCompanies[] = $id;
            }

            $rows[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : sprintf('Unnamed company %d', $id),
                'code' => $code,
                'description' => $row['description'] ?? null,
                'address' => null, // Address stored in address_entity, not inline
                'phone_number' => $row['phone'] ?? null,
                'email' => $row['email'] ?? null,
                'vat_number' => $vatNumber,
                'purchase_limit' => $row['purchase_limit'] ?? null,
                'amount_spent' => $row['amount_spent'] ?? null,
                'other_phone' => $row['phone_2'] ?? null,
                'other_email' => $row['secondary_email'] ?? null,
                'fax' => $row['fax'] ?? null,
                'web' => $row['web'] ?? null,
                'max_active_users' => null,
                'is_active' => (int) ($this->toBool($row['is_active'] ?? 1) && $isCustomer),
                'is_archived' => 0,
                'vat_exempt' => (int) $vatExempt,
                'order_confirmation_cc' => json_encode($confirmationCc[$id] ?? [], JSON_THROW_ON_ERROR),
                'order_confirmation_bcc' => json_encode($confirmationBcc[$id] ?? [], JSON_THROW_ON_ERROR),
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['client'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d clients', count($rows)));
        $this->io->writeln(sprintf(
            '  %d without an abas customer number (left empty: their orders cannot go to abas); %d of them have no VAT number either and are imported inactive (no customers): %s',
            count($withoutAbasNumber),
            count($notCustomers),
            implode(', ', $notCustomers) ?: '-'
        ));
        $this->io->writeln(sprintf('  %d pay no VAT (tax type at 0 %%): %s', count($vatExemptCompanies), implode(', ', $vatExemptCompanies) ?: '-'));
        foreach (['CC' => $confirmationCc, 'BCC' => $confirmationBcc] as $kind => $copies) {
            $copies = array_intersect_key($copies, $this->importedIds['client'] ?? []);
            $this->io->writeln(sprintf(
                '  Order confirmation %s: %d companies, %d addresses',
                $kind,
                count($copies),
                array_sum(array_map('count', $copies))
            ));
        }
        $this->importBatch($conn, 'client', $rows);
        $this->resetAutoIncrement($conn, 'client');
        $this->stats['Client'] = count($rows);
    }

    /**
     * The old shop's copies of an order confirmation (afterOrderCreated), per company:
     * CC = its live, active contacts flagged order_confirmation_cc; BCC = the live
     * employees its live contacts have as support person (once each). The office copy
     * (ORDER_EMAIL_RECIPIENT there) is ORDER_CONFIRMATION_BCC here, no company data.
     *
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>} account id => addresses
     */
    private function legacyOrderConfirmationCopies(Connection $legacy): array
    {
        $cc = $legacy->fetchAllAssociative(
            "SELECT c.account_id, c.email FROM contact_entity c
             WHERE c.order_confirmation_cc = 1 AND c.entity_state_id = 1 AND c.is_active = 1
               AND c.account_id IS NOT NULL AND c.email IS NOT NULL AND TRIM(c.email) <> ''
             ORDER BY c.account_id, c.id"
        );
        $bcc = $legacy->fetchAllAssociative(
            "SELECT c.account_id, e.email FROM contact_entity c
             JOIN employee_entity e ON e.id = c.support_person_id
             WHERE c.entity_state_id = 1 AND e.entity_state_id = 1
               AND c.account_id IS NOT NULL AND e.email IS NOT NULL AND TRIM(e.email) <> ''
             ORDER BY c.account_id, e.id"
        );

        $byCompany = static function (array $rows): array {
            $lists = [];
            foreach ($rows as $row) {
                $address = trim((string) $row['email']);
                $list = &$lists[(int) $row['account_id']];
                $list ??= [];
                if (!in_array(mb_strtolower($address), array_map('mb_strtolower', $list), true)) {
                    $list[] = $address;
                }
                unset($list);
            }

            return $lists;
        };

        return [$byCompany($cc), $byCompany($bcc)];
    }

    /**
     * Discount-to-client targeting. Legacy has direct account links and account-group
     * links; RECO only has direct links, so group links are expanded into one row per
     * client of the group (as the former migration Version20261018140000 did for existing data).
     * A discount left without any client applies to nobody and is deactivated.
     */
    private function importDiscountClients(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing discount to client links');

        $direct = $legacy->fetchAllAssociative(
            'SELECT discount_catalog_id AS discount_id, account_id AS client_id FROM discount_catalog_account_link_entity'
            . ' WHERE discount_catalog_id IS NOT NULL AND account_id IS NOT NULL'
        );
        $viaGroups = $legacy->fetchAllAssociative(
            'SELECT l.discount_catalog_id AS discount_id, a.id AS client_id FROM discount_catalog_account_group_link_entity l'
            . ' JOIN account_entity a ON a.account_group_id = l.account_group_id WHERE l.discount_catalog_id IS NOT NULL'
        );

        $pairs = [];
        foreach ([...$direct, ...$viaGroups] as $row) {
            $discountId = (int) $row['discount_id'];
            $clientId = (int) $row['client_id'];
            if (!isset($this->importedIds['discount'][$discountId]) || !isset($this->importedIds['client'][$clientId])) {
                continue;
            }
            $pairs[$discountId . ':' . $clientId] = ['discount_id' => $discountId, 'client_id' => $clientId];
        }

        $this->io->writeln(sprintf(
            '  Found %d direct and %d group-derived links -> %d distinct discount/client pairs',
            count($direct),
            count($viaGroups),
            count($pairs)
        ));
        $this->importBatch($conn, 'discount_client', array_values($pairs));
        $this->stats['DiscountClient'] = count($pairs);

        if (!$this->dryRun) {
            $orphans = (int) $conn->executeStatement(
                'UPDATE discount d SET d.is_active = 0 WHERE d.is_active = 1'
                . ' AND NOT EXISTS (SELECT 1 FROM discount_client dc WHERE dc.discount_id = d.id)'
            );
            if ($orphans > 0) {
                $this->io->writeln(sprintf('  Deactivated %d discount(s) that target no client (RECO has no "global" discounts)', $orphans));
            }
        }
    }

    // Level 3: depends on level 2

    private function importWarehouses(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Warehouses');
        $source = $legacy->fetchAllAssociative('SELECT * FROM warehouse_entity');
        $rows = [];

        foreach ($source as $row) {
            $city = isset($row['city_id']) && $row['city_id']
                ? ($this->cityMap[(int) $row['city_id']] ?? null)
                : null;
            $cityName = $city['name'] ?? $row['city'] ?? null;

            $rows[] = [
                'id' => (int) $row['id'],
                'country_id' => $city['country_id'] ?? null,
                'name' => $this->extractLocalizedName($row['name'] ?? null, 'Unknown'),
                'code' => $row['code'] ?? null,
                'address' => $row['address'] ?? null,
                'city' => $cityName,
                // On city_entity, like the city name; DHL sends it as the sender's postcode.
                'postal_code' => $city['postal_code'] ?? null,
                'email' => $row['email'] ?? null,
                'phone' => $row['phone'] ?? null,
                'office_name' => $this->extractLocalizedName($row['office_name'] ?? null, '') ?: null,
                'url' => $row['url'] ?? null,
                'latitude' => $row['latitude'] ?? null,
                'longitude' => $row['longitude'] ?? null,
                'show_as_location' => $this->toBool($row['show_as_location'] ?? 0),
                'description' => $this->extractLocalizedName($row['description'] ?? null, '') ?: null,
                'contact_person' => $row['contact_person'] ?? null,
                'is_active' => $this->toBool($row['active'] ?? $row['is_active'] ?? 1),
                'ready_for_shop' => $this->toBool($row['ready_for_shop'] ?? 0),
                'keep_url' => $this->toBool($row['keep_url'] ?? 0),
                'auto_generate_url' => $this->toBool($row['auto_generate_url'] ?? 0),
                'remote_id' => isset($row['remote_id']) ? (int) $row['remote_id'] : null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['warehouse'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d warehouses', count($rows)));
        $this->importBatch($conn, 'warehouse', $rows);
        $this->resetAutoIncrement($conn, 'warehouse');
        $this->stats['Warehouse'] = count($rows);
    }


    /**
     * Logins (user_entity) and the people of the companies (contact_entity).
     *
     * A login belongs to a company the old shop's way (CoreUserEntity::getDefaultContact):
     * through its live contact, contact_entity.core_user_id = user_entity.id, here in a
     * live (imported) company; with several, the lowest contact id, the first the old
     * shop finds. A login without one has no company and cannot shop in the old shop:
     * imported inactive, unless it keeps its admin rights. Its phone is its contact's.
     *
     * A contact without a login of its own becomes a user, as before; one that is a
     * login's contact never does, nor one whose e-mail a user already has (counted).
     */
    private function importUsers(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Users (logins from user_entity, people from contact_entity)');

        $tempUser = new \App\Entity\User();
        $hashedPassword = $this->passwordHasher->hashPassword($tempUser, $defaultPassword);

        $contacts = $legacy->fetchAllAssociative('SELECT * FROM contact_entity ORDER BY id');
        $contactOfLogin = []; // login id => its live contact in a live company
        foreach ($contacts as $contact) {
            $loginId = (int) ($contact['core_user_id'] ?? 0);
            if ($loginId > 0 && $this->isLive($contact) && isset($this->importedIds['client'][(int) ($contact['account_id'] ?? 0)])) {
                $contactOfLogin[$loginId] ??= $contact;
            }
        }

        $rows = [];
        $usedEmails = [];
        $logins = []; // imported user_entity ids
        $nextId = 1;
        $adminsKept = [];
        $adminsDemoted = [];
        $withoutCompany = [];

        // Step 1: the logins
        $userSource = $legacy->fetchAllAssociative('SELECT * FROM user_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL ORDER BY id');

        // Real role assignments live in user_role_entity/role_entity;
        // user_entity.roles holds ROLE_SUPER_ADMIN, ROLE_USER or an empty array
        $roleRows = $legacy->fetchAllAssociative(
            'SELECT ur.core_user_id, r.role_code
             FROM user_role_entity ur
             JOIN role_entity r ON r.id = ur.role_id
             WHERE ur.entity_state_id = 1 OR ur.entity_state_id IS NULL'
        );
        $userRoleMap = []; // core_user_id to [role_code, ...]
        foreach ($roleRows as $rr) {
            $userRoleMap[(int) $rr['core_user_id']][] = $rr['role_code'];
        }

        foreach ($userSource as $row) {
            $userId = (int) $row['id'];
            $email = $row['email'] ?? 'user-' . $row['id'] . '@imported.local';

            // Parse roles: FOS User Bundle stores them PHP-serialized or as JSON
            $roles = ['ROLE_USER'];
            if (!empty($row['roles'])) {
                $decoded = @json_decode($row['roles'], true);
                if (is_array($decoded) && !empty($decoded)) {
                    $roles = $decoded;
                } else {
                    $decoded = @unserialize($row['roles']);
                    if (is_array($decoded) && !empty($decoded)) {
                        $roles = $decoded;
                    }
                }
            }
            $roles = $this->mapFosRoles(array_merge($roles, $userRoleMap[$userId] ?? []));

            $contact = $contactOfLogin[$userId] ?? null;
            $clientId = $contact !== null ? (int) $contact['account_id'] : null;
            if ($clientId === null) {
                $withoutCompany[] = $userId;
            }

            $isAdmin = in_array(Roles::ADMIN, $roles, true);
            $isActive = $this->toBool($row['enabled'] ?? 1) && $clientId !== null;
            if ($isAdmin && $this->hasAdminDomain($email)) {
                $adminsKept[] = $userId;
                $isActive = $this->toBool($row['enabled'] ?? 1) === 1;
            } elseif ($isAdmin) {
                // Not Starlinger staff: no admin rights of any kind, and no login.
                $adminsDemoted[] = $userId;
                $roles = Roles::withFunctionalDefault(array_values(array_diff($roles, [Roles::ADMIN, Roles::CLIENT_ADMIN])));
                $isActive = false;
            }

            $rows[] = [
                'id' => $userId,
                'email' => $email,
                'username' => $row['username'] ?? null,
                'roles' => json_encode($roles),
                'password' => !empty($row['password']) ? $row['password'] : $hashedPassword,
                'first_name' => $row['first_name'] ?? 'Imported',
                'last_name' => $row['last_name'] ?? 'User',
                'phone_number' => $this->legacyPhone($contact['phone'] ?? null),
                'address' => null,
                'is_active' => (int) $isActive,
                'failed_login_attempts' => 0,
                'client_id' => $clientId,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
                // The old shop's last login, so unused accounts show from day one.
                'last_login_at' => $this->legacyDateTime($row['last_login'] ?? null),
            ];
            $usedEmails[strtolower($email)] = true;
            $this->importedIds['user'][$userId] = true;
            $logins[$userId] = true;
            if ($clientId !== null) {
                $this->accountUserMap[$clientId] ??= $userId;
            }
            if ($contact !== null) {
                $this->contactUserMap[(int) $contact['id']] = $userId;
            }
            if ($userId >= $nextId) {
                $nextId = $userId + 1;
            }
        }

        $this->io->writeln(sprintf('  Imported %d users from user_entity', count($rows)));
        $this->io->writeln(sprintf(
            '  Admin rights (domains %s): %d old admin logins keep them, %d lose them and are imported inactive: %s',
            implode(', ', $this->adminDomains),
            count($adminsKept),
            count($adminsDemoted),
            implode(', ', $adminsDemoted) ?: '-'
        ));
        $this->io->writeln(sprintf(
            '  %d logins have no live contact in a live company: no company, inactive unless admin: %s',
            count($withoutCompany),
            implode(', ', $withoutCompany) ?: '-'
        ));

        // Step 2: the people without a login of their own
        $contactUsers = 0;
        $sameEmail = [];
        foreach ($contacts as $row) {
            $accountId = isset($row['account_id']) ? (int) $row['account_id'] : null;

            // A login's own contact (live or deleted) is that login, never a second user.
            $loginId = (int) ($row['core_user_id'] ?? 0);
            if (isset($logins[$loginId])) {
                $this->contactUserMap[(int) $row['id']] ??= $loginId;
                continue;
            }
            // Only contacts of imported companies: a user never points at a missing company
            if ($accountId && !isset($this->importedIds['client'][$accountId])) {
                continue;
            }

            $email = $row['email'] ?? null;

            // Skip contacts without email (can't create a user without one)
            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            // E-mail is unique: a contact with the e-mail of another user is not a second
            // account (and does not give that user its company).
            if (isset($usedEmails[strtolower($email)])) {
                $sameEmail[] = (int) $row['id'];
                continue;
            }

            $userId = $nextId++;
            $clientId = $accountId;

            $rows[] = [
                'id' => $userId,
                'email' => $email,
                'username' => null,
                'roles' => json_encode(['ROLE_CLIENT', 'ROLE_USER']),
                'password' => $hashedPassword,
                'first_name' => $row['first_name'] ?? 'Imported',
                'last_name' => $row['last_name'] ?? 'Contact',
                'phone_number' => $this->legacyPhone($row['phone'] ?? null),
                'address' => null,
                // A contact deleted in the old shop cannot log in there.
                'is_active' => $this->isLive($row) ? $this->toBool($row['is_active'] ?? 1) : 0,
                'failed_login_attempts' => 0,
                'client_id' => $clientId,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
                // Contacts had no login of their own in the old shop.
                'last_login_at' => null,
            ];
            $usedEmails[strtolower($email)] = true;
            $this->importedIds['user'][$userId] = true;
            $this->contactUserMap[(int) $row['id']] = $userId;
            $contactUsers++;

            // Build the account-to-user map (first user per account wins)
            if ($clientId) {
                $this->accountUserMap[$clientId] ??= $userId;
            }
        }

        $this->io->writeln(sprintf('  Created %d users from contact_entity', $contactUsers));
        $this->io->writeln(sprintf(
            '  Skipped %d contacts whose e-mail another user already has: %s',
            count($sameEmail),
            implode(', ', $sameEmail) ?: '-'
        ));
        // No accounts of its own: test and demo logins come from app:create-test-users
        // and app:create-agent-fixtures, in dev and test only.

        $this->io->writeln(sprintf('  Total users: %d', count($rows)));
        $this->importBatch($conn, '`user`', $rows);
        $this->resetAutoIncrement($conn, '`user`');
        $this->stats['User'] = count($rows);
    }

    /** Whether an e-mail address is of a domain whose old admins keep their admin rights (--admin-domains). */
    private function hasAdminDomain(string $email): bool
    {
        $at = strrpos($email, '@');

        return $at !== false && in_array(strtolower(trim(substr($email, $at + 1))), $this->adminDomains, true);
    }

    /** A legacy phone number as stored, blank as null. */
    private function legacyPhone(mixed $phone): ?string
    {
        $phone = trim((string) $phone);

        return $phone !== '' ? $phone : null;
    }

    private function mapFosRoles(array $fosRoles): array
    {
        $recoRoles = [];
        foreach ($fosRoles as $role) {
            $role = strtoupper(trim($role));
            $recoRoles[] = match (true) {
                // COMMERCE_ADMIN must be checked before the generic ADMIN match:
                // legacy webshop staff become client admins, not backend admins
                str_contains($role, 'COMMERCE_ADMIN') => 'ROLE_CLIENT_ADMIN',
                str_contains($role, 'SUPER') => 'ROLE_ADMIN',
                str_contains($role, 'ADMIN') => 'ROLE_ADMIN',
                str_contains($role, 'MANAGER') => 'ROLE_CLIENT_ADMIN',
                default => 'ROLE_CLIENT',
            };
        }

        // Never produce a ROLE_USER-only account (it can do nothing, not even log in).
        return array_unique($recoRoles) ?: ['ROLE_CLIENT'];
    }

    private function importAddresses(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Addresses');
        $source = $legacy->fetchAllAssociative('SELECT * FROM address_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];

        foreach ($source as $row) {
            $clientId = isset($row['account_id']) ? (int) $row['account_id'] : null;
            if (!$clientId) {
                continue;
            }
            // Only import addresses for imported clients
            if (!isset($this->importedIds['client'][$clientId])) {
                continue;
            }

            $city = isset($row['city_id']) && $row['city_id']
                ? ($this->cityMap[(int) $row['city_id']] ?? null)
                : null;

            $rows[] = [
                'id' => (int) $row['id'],
                'client_id' => $clientId,
                'country_id' => $city['country_id'] ?? null,
                'street' => $row['street'] ?? 'N/A',
                'city' => $city['name'] ?? 'Unknown',
                'postal_code' => $city['postal_code'] ?? null,
                'is_billing' => $this->toBool($row['billing'] ?? 0),
                'is_delivery' => $this->toBool($row['show_as_delivery'] ?? $row['default_shipping_address'] ?? 0),
                'is_active' => $this->toBool($row['active'] ?? $row['is_active'] ?? 1),
                'name' => $row['name'] ?? null,
                'phone' => $row['phone'] ?? null,
                'email' => $row['email'] ?? null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['address'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d addresses', count($rows)));
        $this->importBatch($conn, 'address', $rows);
        $this->resetAutoIncrement($conn, 'address');
        $this->stats['Address'] = count($rows);
    }

    // Level 4: depends on level 3

    private function importDeliveryTypes(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing DeliveryTypes');
        $source = $legacy->fetchAllAssociative('SELECT * FROM delivery_type_entity');
        $rows = [];

        foreach ($source as $row) {
            // Name may be JSON per store
            $name = $this->extractLocalizedName($row['name'] ?? null, 'DeliveryType-' . $row['id']);

            // use_as_default might be JSON or int
            $useAsDefault = false;
            if (isset($row['use_as_default'])) {
                $decoded = @json_decode($row['use_as_default'], true);
                if (is_array($decoded)) {
                    $useAsDefault = !empty($decoded[$this->preferredStore] ?? $decoded['3'] ?? false);
                } else {
                    $useAsDefault = $this->toBool($row['use_as_default']);
                }
            }

            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'short_description' => $this->extractLocalizedName($row['description'] ?? null, '') ?: null,
                'remote_code' => $row['remote_code'] ?? null,
                'remote_id' => $row['remote_id'] ?? null,
                'color' => $row['color'] ?? null,
                'max_weight' => $row['max_weight'] ?? null,
                'gross_factor' => $row['gross_factor'] ?? null,
                'hide_if_not_applicable' => $this->toBool($row['hide_if_not_applicable'] ?? 0),
                'allow_recurring_payment' => $this->toBool($row['allow_recurring_payment'] ?? 0),
                'use_as_default' => (int) $useAsDefault,
                'is_active' => $this->isLive($row) ? $this->toBool($row['active'] ?? 1) : 0,
                'sort_order' => (int) ($row['ord'] ?? 0),
                'warehouse_id' => isset($row['warehouse_id']) && $row['warehouse_id'] ? (int) $row['warehouse_id'] : null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['delivery_type'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d delivery types', count($rows)));
        $this->importBatch($conn, 'delivery_type', $rows);
        $this->resetAutoIncrement($conn, 'delivery_type');
        $this->stats['DeliveryType'] = count($rows);
    }

    private function importProductGroups(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ProductGroups');
        $source = $legacy->fetchAllAssociative('SELECT * FROM product_group_entity ORDER BY COALESCE(product_group_id, 0), id');
        $rows = [];
        $usedSlugs = [];

        foreach ($source as $row) {
            // Name may be JSON per store
            $name = $this->extractLocalizedName($row['name'] ?? null, 'Group-' . $row['id']);

            // Slug from url field (may be JSON)
            $slug = $this->extractLocalizedName($row['url'] ?? null, '');
            if (empty($slug)) {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
            }
            $slug = trim($slug, '-');
            if (empty($slug)) {
                $slug = 'group-' . $row['id'];
            }
            $baseSlug = $slug;
            $i = 1;
            while (isset($usedSlugs[$slug])) {
                $slug = $baseSlug . '-' . $i++;
            }
            $usedSlugs[$slug] = true;

            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'slug' => $slug,
                'description' => $this->extractLocalizedName($row['description'] ?? null, '') ?: null,
                'product_group_code' => $row['code'] ?? null,
                'level' => (int) ($row['level'] ?? 0),
                'total_products' => (int) ($row['products_in_group'] ?? 0),
                'show_on_homepage' => $this->toBool($row['show_on_homepage'] ?? 0),
                'is_active' => $this->isLive($row) ? $this->toBool($row['is_active'] ?? $row['active'] ?? 1) : 0,
                'sort_order' => (int) ($row['ord'] ?? 0),
                'meta_title' => $this->extractLocalizedName($row['meta_title'] ?? null, '') ?: null,
                'meta_description' => $this->extractLocalizedName($row['meta_description'] ?? null, '') ?: null,
                'meta_keywords' => $this->extractLocalizedName($row['meta_keywords'] ?? null, '') ?: null,
                'parent_id' => isset($row['product_group_id']) && $row['product_group_id'] ? (int) $row['product_group_id'] : null,
                'featured_image_id' => null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['product_group'][(int) $row['id']] = true;
        }

        $this->io->writeln(sprintf('  Found %d product groups', count($rows)));
        $this->importBatch($conn, 'product_group', $rows);
        $this->resetAutoIncrement($conn, 'product_group');
        $this->stats['ProductGroup'] = count($rows);
    }

    // Level 5: depends on level 4

    private function importDeliveryPrices(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing DeliveryPrices');
        $source = $legacy->fetchAllAssociative('SELECT * FROM delivery_prices_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];

        foreach ($source as $row) {
            $deliveryTypeId = isset($row['delivery_id']) && $row['delivery_id'] ? (int) $row['delivery_id'] : null;
            if (!$deliveryTypeId) {
                continue; // FK required
            }

            $rows[] = [
                'id' => (int) $row['id'],
                'delivery_type_id' => $deliveryTypeId,
                'name' => $row['name'] ?? null,
                'dhl_zone' => isset($row['dhl_zone_id']) && $row['dhl_zone_id'] ? (int) $row['dhl_zone_id'] : null,
                'postal_code_from' => $row['postal_code_from'] ?? null,
                'postal_code_to' => $row['postal_code_to'] ?? null,
                'exclude_postal_codes' => $row['exclude_postal_codes'] ?? null,
                'size_from' => $row['size_from'] ?? null,
                'size_to' => $row['size_to'] ?? null,
                'price_base' => $row['price_base'] ?? '0.00',
                'delivery_days' => isset($row['delivery_days']) ? (int) $row['delivery_days'] : null,
                'step_starts_at' => $row['step_starts_at'] ?? null,
                'for_every_next_size' => $row['for_every_next_size'] ?? null,
                'price_base_step' => $row['price_base_step'] ?? null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d delivery prices', count($rows)));
        $this->importBatch($conn, 'delivery_price', $rows);
        $this->resetAutoIncrement($conn, 'delivery_price');
        $this->stats['DeliveryPrice'] = count($rows);
    }

    private function importFuelSurcharges(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing FuelSurcharges');
        $source = $legacy->fetchAllAssociative('SELECT * FROM fuel_surcharge_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'delivery_type_id' => isset($row['delivery_type_id']) && $row['delivery_type_id'] ? (int) $row['delivery_type_id'] : null,
                'name' => null, // Not in legacy schema
                'date' => $row['date'] ?? null,
                'fuel_surcharge' => $row['fuel_surcharge'] ?? null,
                'size_from' => null,
                'size_to' => null,
                'price_base' => null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d fuel surcharges', count($rows)));
        $this->importBatch($conn, 'fuel_surcharge', $rows);
        $this->resetAutoIncrement($conn, 'fuel_surcharge');
        $this->stats['FuelSurcharge'] = count($rows);
    }

    private function importProducts(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Products');

        $offset = 0;
        $total = 0;
        $batch = [];
        $usedSlugs = [];

        // product id => its (first) group, from the old shop's link table
        $groupOfProduct = [];
        foreach ($legacy->fetchAllAssociative(
            'SELECT product_id, product_group_id FROM product_product_group_link_entity
             WHERE (entity_state_id = 1 OR entity_state_id IS NULL) AND product_group_id IS NOT NULL ORDER BY id'
        ) as $link) {
            if (isset($this->importedIds['product_group'][(int) $link['product_group_id']])) {
                $groupOfProduct[(int) $link['product_id']] ??= (int) $link['product_group_id'];
            }
        }

        while (true) {
            $source = $legacy->fetchAllAssociative(
                "SELECT * FROM product_entity ORDER BY id LIMIT {$this->batchSize} OFFSET {$offset}"
            );

            if (empty($source)) {
                break;
            }

            foreach ($source as $row) {
                if (!$this->matchesStoreFilter($row['show_on_store'] ?? null)) {
                    continue;
                }

                $currencyCode = 'EUR';
                if (isset($row['currency_id']) && $row['currency_id']) {
                    $currencyCode = $this->currencyMap[(int) $row['currency_id']] ?? 'EUR';
                }

                // Product name is JSON per store: {"3":"English","6":"German"}
                $name = $this->extractLocalizedName($row['name'] ?? null, 'Product-' . $row['id']);

                // Short description may also be JSON
                $shortDesc = $this->extractLocalizedName($row['short_description'] ?? null, '');
                if ($shortDesc === '') $shortDesc = null;

                // Technical description may be JSON
                $techDesc = $this->extractLocalizedName($row['description'] ?? null, '');
                if ($techDesc === '') $techDesc = null;

                // The old shop searched the meta description too (filled for every part,
                // unlike the description): kept for the shop search only.
                $searchText = trim($this->extractLocalizedName($row['meta_description'] ?? null, ''));
                if ($searchText === '') $searchText = null;

                // Slug from url field (may also be JSON)
                $slug = $this->extractLocalizedName($row['url'] ?? null, '');
                if (empty($slug)) {
                    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
                }
                $slug = trim($slug, '-');
                if (empty($slug)) {
                    $slug = 'product-' . $row['id'];
                }
                // Ensure uniqueness
                $baseSlug = $slug;
                $i = 1;
                while (isset($usedSlugs[$slug])) {
                    $slug = $baseSlug . '-' . $i++;
                }
                $usedSlugs[$slug] = true;

                // Weight is decimal in production, string in RECO
                $weight = null;
                if (isset($row['weight']) && $row['weight'] !== null && $row['weight'] !== '0.0000') {
                    // Keep the legacy precision (4 decimals): parts often weigh a few grams,
                    // and rounding to 2 decimals turned 0.003 kg into "0 kg" (shipping weight, ERP message).
                    $weight = rtrim(rtrim(sprintf('%.4f', $row['weight']), '0'), '.') . ' kg';
                }

                $batch[] = [
                    'id' => (int) $row['id'],
                    'name' => $name,
                    'slug' => $slug,
                    'part_no' => $row['code'] ?? null,
                    'short_description' => $shortDesc,
                    'unit' => $row['measure'] ?? null,
                    'price' => (float) ($row['price_base'] ?? 0),
                    'weight' => $weight,
                    'technical_description' => $techDesc,
                    'search_text' => $searchText,
                    'machine_text' => null,
                    'statistic' => null,
                    // Shown in the old shop: not deleted, active, visible.
                    'is_active' => (int) ($this->isLive($row) && $this->toBool($row['active'] ?? 1) && $this->toBool($row['is_visible'] ?? 1)),
                    // Legacy uses 9999 as an "unlimited" sentinel (136 of 137 products); it is not a real quantity.
                    'qty' => isset($row['qty']) && (float) $row['qty'] != 9999.0 ? (int) (float) $row['qty'] : null,
                    // Orderable in the old shop = is_saleable (active, quantity above 0, not
                    // price-on-request). Quantity 0 there means "not available".
                    'in_stock' => (int) ($this->toBool($row['is_saleable'] ?? 1) && (float) ($row['qty'] ?? 1) > 0 && !$this->toBool($row['price_inquiry'] ?? 0)),
                    'qty_step' => isset($row['qty_step']) ? (int) (float) $row['qty_step'] : null,
                    'quote_item_limit' => isset($row['quote_item_limit']) ? (int) (float) $row['quote_item_limit'] : null,
                    'fixed_qty' => isset($row['fixed_qty']) ? (int) (float) $row['fixed_qty'] : null,
                    // The old shop links products to groups through product_product_group_link_entity
                    // (product_groups_id is empty in production); one group per product here.
                    'product_group_id' => $groupOfProduct[(int) $row['id']]
                        ?? (isset($row['product_groups_id']) && $row['product_groups_id'] ? (int) $row['product_groups_id'] : null),
                    'catalog_code' => $row['catalog_code'] ?? null,
                    'currency' => $currencyCode,
                    'featured_image_id' => null,
                    'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                    'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
                ];
                $this->importedIds['product'][(int) $row['id']] = true;
                $total++;
            }

            if (!empty($batch)) {
                $this->importBatch($conn, 'product', $batch);
                $batch = [];
            }

            $offset += $this->batchSize;
            $this->io->writeln(sprintf('  Processed %d rows...', $offset));
        }

        $this->resetAutoIncrement($conn, 'product');
        $this->io->writeln(sprintf('  Imported %d products', $total));
        $this->stats['Product'] = $total;
    }

    /**
     * The old shop's product pictures (product_images_entity, files in
     * <old shop>/web/Documents/Products/<product id>/), stored like an admin upload
     * (MediaUploader) into the products' galleries in the old shop's order (ord, then id;
     * no ord first, as MySQL sorts it there). The main picture, the featured image, is the
     * selected one, else the first: CRM ProductEntity::getSelectedImage.
     *
     * The import owns the product pictures: every picture a product had is removed first,
     * row and file (unless another media row still uses the file), so a second run leaves
     * the same pictures and no orphan files.
     */
    private function importProductImages(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing product pictures (product_images_entity)');
        if ($this->imagesDir === null) {
            $this->io->writeln('  Skipped: pass --images-dir=<old shop>/web/Documents/Products to import them');

            return;
        }

        $source = $legacy->fetchAllAssociative(
            'SELECT id, product_id, file, selected FROM product_images_entity
             WHERE (entity_state_id = 1 OR entity_state_id IS NULL) AND product_id IS NOT NULL ORDER BY product_id, ord, id'
        );
        $pictures = [];
        foreach ($source as $row) {
            if (isset($this->importedIds['product'][(int) $row['product_id']])) {
                $pictures[(int) $row['product_id']][] = $row;
            }
        }

        $removed = $this->dryRun ? 0 : $this->removeProductPictures($conn);
        $imported = 0;
        $featured = 0;
        $missing = [];
        $refused = [];
        foreach ($pictures as $productId => $rows) {
            $main = array_values(array_filter($rows, fn (array $row): bool => $this->toBool($row['selected'] ?? 0) === 1))[0] ?? $rows[0];
            foreach ($rows as $row) {
                // basename(): the file name comes from the database, never a path
                $path = rtrim($this->imagesDir, '/') . '/' . $productId . '/' . basename((string) $row['file']);
                if (!is_file($path)) {
                    $missing[] = $productId . '/' . basename((string) $row['file']);
                    continue;
                }
                if ($this->dryRun) {
                    ++$imported;
                    $featured += (int) ($row === $main);
                    continue;
                }
                try {
                    $media = $this->mediaUploader->storeCopy($path, 5 * MediaUploader::MB, MediaUploader::IMAGE_TYPES, 'products');
                } catch (BadRequestHttpException $e) {
                    $refused[] = sprintf('%d/%s (%s)', $productId, basename((string) $row['file']), $e->getMessage());
                    continue;
                }
                $now = date('Y-m-d H:i:s');
                $conn->insert('media_item', [
                    'product_id' => $productId,
                    'filename' => $media->getFilename(),
                    'mime_type' => $media->getMimeType(),
                    'file_path' => $media->getFilePath(),
                    'file_size' => $media->getFileSize(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                ++$imported;
                if ($row === $main) {
                    $conn->update('product', ['featured_image_id' => (int) $conn->lastInsertId()], ['id' => $productId]);
                    ++$featured;
                }
            }
        }

        if ($missing !== []) {
            $this->io->warning(sprintf('%d picture file(s) not found in %s: %s', count($missing), $this->imagesDir, implode(', ', array_slice($missing, 0, 10))));
        }
        if ($refused !== []) {
            $this->io->warning(array_merge([sprintf('%d picture file(s) refused:', count($refused))], array_slice($refused, 0, 10)));
        }
        $this->io->writeln(sprintf(
            '  %d earlier product pictures removed; %d pictures imported for %d products (%d main pictures), %d files missing, %d refused',
            $removed,
            $imported,
            count($pictures),
            $featured,
            count($missing),
            count($refused)
        ));
        $this->stats['ProductImage'] = $imported;
    }

    /**
     * Removes every product picture: rows (a product's or a group's featured image that
     * points at one first) and their files, unless another media row still uses the file
     * (the rule of DeleteStoredMediaFileListener, which plain SQL does not trigger).
     */
    private function removeProductPictures(Connection $conn): int
    {
        $old = $conn->fetchAllAssociative('SELECT id, file_path FROM media_item WHERE product_id IS NOT NULL');
        if ($old === []) {
            return 0;
        }

        $conn->executeStatement('UPDATE product SET featured_image_id = NULL WHERE featured_image_id IN (SELECT id FROM media_item WHERE product_id IS NOT NULL)');
        $conn->executeStatement('UPDATE product_group SET featured_image_id = NULL WHERE featured_image_id IN (SELECT id FROM media_item WHERE product_id IS NOT NULL)');
        $conn->executeStatement('DELETE FROM media_item WHERE product_id IS NOT NULL');

        $stillUsed = array_flip($conn->fetchFirstColumn('SELECT DISTINCT file_path FROM media_item'));
        foreach (array_unique(array_column($old, 'file_path')) as $filePath) {
            if (isset($stillUsed[$filePath])) {
                continue;
            }
            $file = $this->mediaUploader->storedFileOf((new MediaItem())->setFilePath((string) $filePath));
            if ($file !== null) {
                @unlink($file);
            }
        }

        return count($old);
    }

    // Level 6: depends on level 5

    private function importProductProductLinks(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ProductProductLinks');
        $source = $legacy->fetchAllAssociative('SELECT * FROM product_product_link_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];
        $seenPairs = [];

        foreach ($source as $row) {
            $parentId = isset($row['parent_product_id']) ? (int) $row['parent_product_id'] :
                        (isset($row['product_id']) ? (int) $row['product_id'] : null);
            $childId = isset($row['child_product_id']) ? (int) $row['child_product_id'] :
                       (isset($row['linked_product_id']) ? (int) $row['linked_product_id'] : null);

            // Only import links for imported products
            if ($this->storeFilter) {
                if ($parentId && !isset($this->importedIds['product'][$parentId])) continue;
                if ($childId && !isset($this->importedIds['product'][$childId])) continue;
            }

            // A link needs both ends, may not point at itself, and a (parent, child)
            // pair exists at most once (uniq_ppl_parent_child); the first legacy row wins.
            if ($parentId === null || $childId === null || $parentId === $childId) continue;
            $pair = $parentId . ':' . $childId;
            if (isset($seenPairs[$pair])) continue;
            $seenPairs[$pair] = true;

            $rows[] = [
                'id' => (int) $row['id'],
                'parent_product_id' => $parentId,
                'child_product_id' => $childId,
                // The legacy link types (Related/Upsell/Crossell/Bundle/Configurable) have
                // no RECO counterpart; every imported link is an "alternative".
                'relation_type' => ProductLinkRelationType::Alternative->value,
                'ord' => isset($row['ord']) ? (int) $row['ord'] : null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d product links (filtered)', count($rows)));
        $this->importBatch($conn, 'product_product_link', $rows);
        $this->resetAutoIncrement($conn, 'product_product_link');
        $this->stats['ProductProductLink'] = count($rows);
    }

    /**
     * Customer prices. The old shop also writes every discount rule's result into this
     * table, one row per company and product (type = the rule's id, price = catalogue
     * price minus the rule's percent). Those rows are not customer prices: the rule is
     * imported as a discount and applied on the catalogue price, so importing them too
     * took the percent off twice. They are kept for the comparison in importProductDiscounts.
     */
    private function importClientProductPrices(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ClientProductPrices');

        $ruleIds = array_flip(array_map('intval', $legacy->fetchFirstColumn('SELECT id FROM discount_catalog_entity')));
        $offset = 0;
        $total = 0;
        $fromRules = 0;
        $batch = [];

        while (true) {
            $source = $legacy->fetchAllAssociative(
                "SELECT * FROM product_account_price_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL ORDER BY id LIMIT {$this->batchSize} OFFSET {$offset}"
            );

            if (empty($source)) {
                break;
            }

            foreach ($source as $row) {
                $clientId = isset($row['account_id']) ? (int) $row['account_id'] : (isset($row['client_id']) ? (int) $row['client_id'] : null);
                $productId = isset($row['product_id']) ? (int) $row['product_id'] : null;

                if (!$clientId || !$productId) continue;

                if (isset($row['type']) && isset($ruleIds[(int) $row['type']])) {
                    $fromRules++;
                    if (isset($this->importedIds['client'][$clientId], $this->importedIds['product'][$productId])) {
                        $this->legacyRulePrices[$clientId . ':' . $productId] = (int) $row['type'];
                    }
                    continue;
                }

                // Filter by imported entities
                if ($this->storeFilter) {
                    if (!isset($this->importedIds['client'][$clientId])) continue;
                    if (!isset($this->importedIds['product'][$productId])) continue;
                }

                $batch[] = [
                    'id' => (int) $row['id'],
                    'client_id' => $clientId,
                    'product_id' => $productId,
                    // The actual per-client price lives in discount_price_base;
                    // price_base is NULL for every row in production
                    'price' => (float) ($row['discount_price_base'] ?? $row['price_base'] ?? 0),
                    'discount_percentage' => isset($row['discount_percentage']) ? (float) $row['discount_percentage'] :
                                             (isset($row['discount']) ? (float) $row['discount'] : null),
                    'valid_from' => $row['valid_from'] ?? $row['date_valid_from'] ?? null,
                    'valid_until' => $row['valid_until'] ?? $row['date_valid_to'] ?? null,
                    'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                    'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
                ];
                $total++;
            }

            if (!empty($batch)) {
                $this->importBatch($conn, 'client_product_price', $batch);
                $batch = [];
            }

            $offset += $this->batchSize;
            if ($offset % 1000 === 0) {
                $this->io->writeln(sprintf('  Processed %d rows...', $offset));
            }
        }

        $this->resetAutoIncrement($conn, 'client_product_price');
        $this->io->writeln(sprintf('  Imported %d client product prices', $total));
        $this->io->writeln(sprintf('  Skipped %d rows the old shop generated from its discount rules (imported as discounts)', $fromRules));
        $this->stats['ClientProductPrice'] = $total;
    }

    private function importOrders(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing Orders');
        // Orders deleted in the old shop are hidden there (11 of 58 in July 2026, most
        // of them sent to abas: deleting was how orders were taken back). Skip them.
        $source = $legacy->fetchAllAssociative('SELECT * FROM order_entity WHERE entity_state_id = 1 OR entity_state_id IS NULL');
        $rows = [];
        $skippedNoUser = 0;

        // DHL shipment tracking numbers live in dhl_parcel_entity (order_id to tracking number)
        $trackingMap = [];
        try {
            $parcels = $legacy->fetchAllAssociative(
                "SELECT order_id, shipment_tracking_number FROM dhl_parcel_entity
                 WHERE (entity_state_id = 1 OR entity_state_id IS NULL)
                   AND shipment_tracking_number IS NOT NULL AND shipment_tracking_number <> ''
                   AND order_id IS NOT NULL"
            );
            foreach ($parcels as $p) {
                $trackingMap[(int) $p['order_id']] = $p['shipment_tracking_number'];
            }
            $this->io->writeln(sprintf('  DHL tracking numbers found: %d', count($trackingMap)));
        } catch (\Exception $e) {
            $this->io->note('dhl_parcel_entity not found in production, orders imported without tracking');
        }

        $netDiscounts = $this->legacyNetLineDiscounts($legacy);

        // When abas's order confirmation (the "cupo" PDF) first reached the old shop.
        $confirmedAt = array_column($legacy->fetchAllAssociative(
            "SELECT order_id, MIN(created) AS confirmed_at FROM order_document_entity
             WHERE file_source = 'cupo' AND (entity_state_id = 1 OR entity_state_id IS NULL) GROUP BY order_id"
        ), 'confirmed_at', 'order_id');

        // Dispatched = the first time the order entered the old shop's "shipped" state.
        $shippedStates = array_keys($this->orderStateMap, Order::STATUS_SHIPPED, true);
        $dispatchedAt = $shippedStates === [] ? [] : array_column($legacy->fetchAllAssociative(
            'SELECT order_id, MIN(created) AS dispatched_at FROM order_state_history_entity
             WHERE order_state_id IN (?) AND (entity_state_id = 1 OR entity_state_id IS NULL) GROUP BY order_id',
            [$shippedStates],
            [ArrayParameterType::INTEGER]
        ), 'dispatched_at', 'order_id');

        $placedByCompany = [];
        foreach ($source as $row) {
            $accountId = isset($row['account_id']) ? (int) $row['account_id'] : null;
            // Who placed it: the order's own contact, as its login or the user made from it.
            // A contact that became no user: the company's first user.
            $userId = $this->contactUserMap[(int) ($row['contact_id'] ?? 0)] ?? null;
            if ($userId === null && ($userId = $this->accountUserMap[$accountId] ?? null) !== null) {
                $placedByCompany[] = (int) $row['id'];
            }

            if (!$userId) {
                // The legacy created_by username is not resolved to a user
                $skippedNoUser++;
                continue; // Can't create order without user (FK constraint)
            }

            // Every state a live order uses is mapped (buildLookupMaps).
            $status = $this->orderStateMap[(int) $row['order_state_id']];

            // Compose "street, city", the app's canonical order-address format;
            // the admin UI matches order addresses against client addresses by street AND city
            $shippingAddr = $row['account_shipping_street'] ?? null;
            $shipCity = !empty($row['account_shipping_city_id'])
                ? ($this->cityMap[(int) $row['account_shipping_city_id']]['name'] ?? null)
                : null;
            if ($shippingAddr && $shipCity) {
                $shippingAddr .= ', ' . $shipCity;
            }

            $billingAddr = $row['account_billing_street'] ?? null;
            $billCity = !empty($row['account_billing_city_id'])
                ? ($this->cityMap[(int) $row['account_billing_city_id']]['name'] ?? null)
                : null;
            if ($billingAddr && $billCity) {
                $billingAddr .= ', ' . $billCity;
            }

            // Snapshot address FK: keep it only if that address was actually imported
            // (legacy may reference inactive addresses that were filtered out)
            $shippingAddressId = !empty($row['account_shipping_address_id']) ? (int) $row['account_shipping_address_id'] : null;
            if ($shippingAddressId && !isset($this->importedIds['address'][$shippingAddressId])) {
                $shippingAddressId = null;
            }

            // The legacy account is the company the order belongs to (client ids are the
            // legacy account ids); the old shop knew no agents, so it also placed it.
            $orderClientId = isset($this->importedIds['client'][$accountId]) ? $accountId : null;

            $rows[] = [
                'id' => (int) $row['id'],
                'user_id' => $userId,
                'client_id' => $orderClientId,
                'placed_by_client_id' => $orderClientId,
                'order_number' => $row['increment_id'] ? (string) $row['increment_id'] : 'ORD-' . $row['id'],
                'status' => $status,
                // Same meaning as a new order: total_amount = net items, delivery_cost = net
                // delivery (checked on the July 2026 copy: items = sum of the lines, net =
                // items + delivery for all 58 orders). total_tax keeps the old VAT incl.
                // delivery, so net + tax = the old gross total.
                'total_amount' => (float) ($row['base_price_items_without_tax'] ?? 0),
                'delivery_cost' => isset($row['base_price_delivery_without_tax']) ? (float) $row['base_price_delivery_without_tax'] : null,
                'subtotal_before_discount' => round((float) ($row['base_price_items_without_tax'] ?? 0) + ($netDiscounts[(int) $row['id']] ?? 0.0), 2),
                'total_discount' => $netDiscounts[(int) $row['id']] ?? 0.0,
                'total_tax' => (float) ($row['base_price_tax'] ?? 0),
                'payment_type_id' => !empty($row['payment_type_id']) ? (int) $row['payment_type_id'] : null,
                'delivery_type_id' => !empty($row['delivery_type_id']) ? (int) $row['delivery_type_id'] : null,
                'shipping_address_id' => $shippingAddressId,
                'notes' => null,
                // Legacy has no customer-entered reference; the ERP-side reference is remote_code.
                'customer_reference' => null,
                'erp_reference' => isset($row['remote_code']) && trim((string) $row['remote_code']) !== '' ? trim((string) $row['remote_code']) : null,
                'erp_sent_at' => !empty($row['date_sent_to_erp']) ? $row['date_sent_to_erp'] : null,
                // Sent by the old shop: never again (see ERP_STATUS_OF_SENT_ORDERS). Not sent: NULL, as a new order.
                'erp_status' => $this->toBool($row['sent_to_erp'] ?? 0) ? self::ERP_STATUS_OF_SENT_ORDERS : null,
                'erp_confirmed_at' => $this->toBool($row['sent_to_erp'] ?? 0) ? $this->legacyDateTime($confirmedAt[$row['id']] ?? null) : null,
                'currency' => !empty($row['currency_id']) ? ($this->currencyMap[(int) $row['currency_id']] ?? 'EUR') : 'EUR',
                'currency_rate' => !empty($row['currency_rate']) ? (float) $row['currency_rate'] : 1.0,
                'shipping_address' => $shippingAddr,
                'billing_address' => $billingAddr,
                'is_draft' => 0, // the old shop has no draft orders (its carts are quotes)
                'dispatched_at' => $this->legacyDateTime($dispatchedAt[$row['id']] ?? null),
                'tracking_number' => $trackingMap[(int) $row['id']] ?? null,
                'tracking_carrier' => isset($trackingMap[(int) $row['id']]) ? 'dhl' : null,
                'tracking_url' => isset($trackingMap[(int) $row['id']])
                    ? 'https://www.dhl.com/en/express/tracking.html?AWB=' . $trackingMap[(int) $row['id']]
                    : null,
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
            $this->importedIds['order'][(int) $row['id']] = true;
        }

        if ($skippedNoUser > 0) {
            $this->io->warning(sprintf('Skipped %d orders with no mapped user', $skippedNoUser));
        }
        $this->io->writeln(sprintf(
            '  %d orders whose contact is no imported user, placed by their company\'s first user instead: %s',
            count($placedByCompany),
            implode(', ', $placedByCompany) ?: '-'
        ));

        $this->io->writeln(sprintf('  Found %d orders', count($rows)));
        $this->io->writeln(sprintf(
            '  %d of them were sent to abas by the old shop: ERP state "%s", never sent again',
            count(array_filter($rows, static fn (array $order): bool => $order['erp_status'] !== null)),
            self::ERP_STATUS_OF_SENT_ORDERS
        ));
        $this->importBatch($conn, '`order`', $rows);
        $this->resetAutoIncrement($conn, '`order`');
        $this->stats['Order'] = count($rows);

        // Imported orders keep their legacy numbers; new orders must continue after the highest one
        if (!$this->dryRun) {
            $this->io->writeln(sprintf('  New orders will be numbered after %d', $this->orderNumbers->skipPastExistingOrders()));
        }
    }

    /**
     * The net prices of a legacy order line as an order item stores them. The old shop
     * stores every price with and without VAT. RECO order items are net (subtotal =
     * quantity x unit price, VAT separate in tax_amount), so take the *_without_tax
     * columns; the plain ones include VAT.
     *
     * @param array<string, mixed> $row an order_item_entity row
     * @return array{quantity: int, unitPrice: float, originalUnitPrice: ?float}
     */
    private function legacyLinePrices(array $row): array
    {
        $original = $row['original_base_price_item_without_tax'] ?? $row['original_price_item_without_tax'] ?? null;

        return [
            'quantity' => max(1, (int) (float) ($row['qty'] ?? 1)),
            'unitPrice' => (float) ($row['base_price_item_without_tax'] ?? $row['price_item_without_tax'] ?? 0),
            'originalUnitPrice' => $original !== null ? (float) $original : null,
        ];
    }

    /**
     * Each order's discount, net, from the lines the import keeps: the sum over its lines of
     * (original net unit price - net unit price) x quantity, as Order::calculateTotalAmount
     * has it. The old shop's base_price_discount includes VAT for companies that pay VAT.
     *
     * @return array<int, float> order id => net discount
     */
    private function legacyNetLineDiscounts(Connection $legacy): array
    {
        $discounts = [];
        foreach ($legacy->fetchAllAssociative('SELECT * FROM order_item_entity') as $row) {
            if (empty($row['order_id']) || !isset($this->importedIds['product'][(int) ($row['product_id'] ?? 0)])) {
                continue;
            }
            ['quantity' => $qty, 'unitPrice' => $unit, 'originalUnitPrice' => $original] = $this->legacyLinePrices($row);
            $discounts[(int) $row['order_id']] = ($discounts[(int) $row['order_id']] ?? 0.0) + (($original ?? $unit) - $unit) * $qty;
        }

        return array_map(static fn (float $discount): float => round(max(0.0, $discount), 2), $discounts);
    }

    private function importOrderItems(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing OrderItems');
        $source = $legacy->fetchAllAssociative('SELECT * FROM order_item_entity');
        $rows = [];

        foreach ($source as $row) {
            $orderId = isset($row['order_id']) ? (int) $row['order_id'] : null;
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : null;

            if (!$orderId || !$productId) continue;

            // Only import items for imported orders and products
            if (!isset($this->importedIds['order'][$orderId])) continue;
            if (!isset($this->importedIds['product'][$productId])) continue;

            ['quantity' => $qty, 'unitPrice' => $unitPrice, 'originalUnitPrice' => $originalUnitPrice] = $this->legacyLinePrices($row);
            $subtotal = (float) ($row['base_price_without_tax'] ?? ($qty * $unitPrice));

            $rows[] = [
                'id' => (int) $row['id'],
                'order_ref_id' => $orderId,
                'product_id' => $productId,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'is_custom_price' => 0,
                'original_unit_price' => $originalUnitPrice,
                'discount_percent' => (float) ($row['percentage_discount'] ?? 0),
                'tax_percent' => !empty($row['tax_type_id']) ? ($this->taxTypeMap[(int) $row['tax_type_id']] ?? 0) : 0,
                'tax_amount' => (float) ($row['base_price_tax'] ?? 0),
                'created_at' => $row['created'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? date('Y-m-d H:i:s'),
            ];
        }

        $this->io->writeln(sprintf('  Found %d order items (filtered)', count($rows)));
        $this->importBatch($conn, 'order_item', $rows);
        $this->resetAutoIncrement($conn, 'order_item');
        $this->stats['OrderItem'] = count($rows);
    }

    /**
     * The order history: order_state_history_entity, one row per state an order entered,
     * imported as order_log (what the admin and the webshop show as the order's history).
     * The first entry reads "draft -> new", as the webshop logs a placed order. The person
     * is the imported login whose username wrote the row; "system" and other names that
     * are no imported login stay in metadata.changed_by.
     */
    private function importOrderLogs(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing order history (order_state_history_entity)');

        $userOfName = [];
        foreach ($legacy->fetchAllAssociative('SELECT id, username, email FROM user_entity') as $user) {
            if (isset($this->importedIds['user'][(int) $user['id']])) {
                foreach ([$user['email'], $user['username']] as $name) {
                    if (is_string($name) && trim($name) !== '') {
                        $userOfName[strtolower(trim($name))] = (int) $user['id'];
                    }
                }
            }
        }
        $stateCodes = array_column($legacy->fetchAllAssociative('SELECT id, state_code FROM order_state_entity'), 'state_code', 'id');

        $rows = [];
        $lastStatus = [];
        $source = $legacy->fetchAllAssociative(
            'SELECT id, order_id, order_state_id, created, created_by FROM order_state_history_entity
             WHERE (entity_state_id = 1 OR entity_state_id IS NULL) AND order_id IS NOT NULL ORDER BY order_id, id'
        );
        foreach ($source as $row) {
            $orderId = (int) $row['order_id'];
            if (!isset($this->importedIds['order'][$orderId])) {
                continue;
            }
            // Every state an imported order's history uses is mapped (buildLookupMaps).
            $status = $this->orderStateMap[(int) $row['order_state_id']];
            $by = trim((string) $row['created_by']);
            $changedBy = $userOfName[strtolower($by)] ?? null;

            $rows[] = [
                'id' => (int) $row['id'],
                'order_id' => $orderId,
                'changed_by_id' => $changedBy,
                'previous_status' => $lastStatus[$orderId] ?? Order::STATUS_DRAFT,
                'new_status' => $status,
                'comment' => null,
                'metadata' => json_encode(array_filter([
                    'source' => 'old shop',
                    'legacy_id' => (int) $row['id'],
                    'legacy_state' => $stateCodes[$row['order_state_id']] ?? null,
                    'changed_by' => $changedBy === null && $by !== '' ? $by : null,
                ], static fn (mixed $value): bool => $value !== null)),
                'created_at' => $this->legacyDateTime($row['created']) ?? date('Y-m-d H:i:s'),
            ];
            $lastStatus[$orderId] = $status;
        }

        $this->io->writeln(sprintf('  Found %d history entries for %d orders', count($rows), count($lastStatus)));
        $this->importBatch($conn, 'order_log', $rows);
        $this->resetAutoIncrement($conn, 'order_log');
        $this->stats['OrderLog'] = count($rows);
    }

    /**
     * Links each imported discount rule to exactly the products its rule selects. A
     * discount with product links applies to those products only (DiscountResolver),
     * the percent comes from the discount, so the admin edits it in one place.
     */
    private function importProductDiscounts(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ProductDiscounts (the products each discount rule selects)');

        $rows = [];
        $selectsNothing = [];
        $now = date('Y-m-d H:i:s');
        foreach ($this->discountRuleConditions as $discountId => $conditions) {
            $productIds = array_filter(
                $this->legacyRuleProductIds($legacy, $conditions),
                fn (int $productId): bool => isset($this->importedIds['product'][$productId])
            );
            if ($productIds === []) {
                $selectsNothing[] = $discountId;
                continue;
            }
            foreach ($productIds as $productId) {
                $rows[] = ['discount_id' => $discountId, 'product_id' => $productId, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        $this->io->writeln(sprintf('  Linked %d discount rules to their products (%d links)', count($this->discountRuleConditions) - count($selectsNothing), count($rows)));
        $this->importBatch($conn, 'product_discount', $rows);
        $this->resetAutoIncrement($conn, 'product_discount');
        $this->stats['ProductDiscount'] = count($rows);

        if ($this->dryRun) {
            return;
        }
        // Without product links a discount applies to every product of its clients.
        if ($selectsNothing !== []) {
            $conn->executeStatement('UPDATE discount SET is_active = 0 WHERE id IN (?)', [$selectsNothing], [ArrayParameterType::INTEGER]);
            $this->io->writeln(sprintf('  Imported inactive, their rule selects no product: %s', implode(', ', $selectsNothing)));
        }
        $this->compareWithLegacyRulePrices($conn);
    }

    /**
     * The old shop stored each rule's result per company and product; where two rules
     * of a company cover the same product, `type` names the one that won. The webshop
     * applies the lowest-id active discount that lists the company and links the
     * product (DiscountResolver). Reports every company and product where the two differ.
     */
    private function compareWithLegacyRulePrices(Connection $conn): void
    {
        $applied = [];
        foreach ($conn->fetchAllAssociative(
            'SELECT dc.client_id, pd.product_id, MIN(d.id) AS discount_id FROM discount d'
            . ' JOIN discount_client dc ON dc.discount_id = d.id JOIN product_discount pd ON pd.discount_id = d.id'
            . ' WHERE d.is_active = 1 GROUP BY dc.client_id, pd.product_id'
        ) as $row) {
            $applied[$row['client_id'] . ':' . $row['product_id']] = (int) $row['discount_id'];
        }

        $differences = array_keys(array_filter(
            $this->legacyRulePrices + $applied,
            fn (string $key): bool => ($this->legacyRulePrices[$key] ?? null) !== ($applied[$key] ?? null),
            ARRAY_FILTER_USE_KEY
        ));
        if ($differences === []) {
            $this->io->writeln(sprintf('  Same discount as the old shop for all %d company/product prices it stored', count($this->legacyRulePrices)));

            return;
        }

        $lines = [sprintf(
            '%d company/product pairs get another discount than the old shop stored (its stored prices can be out of date; check these discounts in the admin):',
            count($differences)
        )];
        foreach (array_slice($differences, 0, 20) as $key) {
            [$clientId, $productId] = explode(':', $key);
            $old = $this->legacyRulePrices[$key] ?? null;
            $new = $applied[$key] ?? null;
            $lines[] = sprintf(
                'company %s, product %s: old shop %s, webshop %s',
                $clientId,
                $conn->fetchOne('SELECT part_no FROM product WHERE id = ?', [(int) $productId]) ?: $productId,
                $old !== null ? 'discount ' . $old : 'no discount',
                $new !== null ? 'discount ' . $new : 'no discount'
            );
        }
        $this->io->warning($lines);
    }

    private function importImportManuals(Connection $legacy, Connection $conn, string $defaultPassword): void
    {
        $this->io->section('Importing ImportManuals');
        $source = $legacy->fetchAllAssociative('SELECT * FROM import_manual_entity');
        $rows = [];

        foreach ($source as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'type_id' => !empty($row['import_manual_type_id']) ? (int) $row['import_manual_type_id'] : null,
                'status_id' => !empty($row['import_manual_status_id']) ? (int) $row['import_manual_status_id'] : null,
                'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : null,
                'file' => $row['file'] ?? null,
                'filename' => $row['filename'] ?? null,
                'file_type' => $row['file_type'] ?? null,
                'size' => $row['size'] ?? null,
                'file_source' => $row['file_source'] ?? null,
                'date_started' => $row['date_started'] ?? null,
                'date_finished' => $row['date_finished'] ?? null,
                'import_result' => $row['import_result'] ?? null,
                'rows_imported' => isset($row['rows_imported']) ? (int) $row['rows_imported'] : null,
                'input_parameters' => $row['input_parameters'] ?? null,
                'created_at' => $row['created'] ?? $row['created_at'] ?? date('Y-m-d H:i:s'),
                'updated_at' => $row['modified'] ?? $row['updated_at'] ?? date('Y-m-d H:i:s'),
                'created_by' => $row['created_by'] ?? null,
                'modified_by' => $row['modified_by'] ?? null,
            ];
        }

        $this->io->writeln(sprintf('  Found %d import manuals', count($rows)));
        $this->importBatch($conn, 'import_manual_entity', $rows);
        $this->resetAutoIncrement($conn, 'import_manual_entity');
        $this->stats['ImportManual'] = count($rows);
    }
}
