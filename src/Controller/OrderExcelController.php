<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\RequestInput;
use App\Service\SpreadsheetExport;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Annotation\Route;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class OrderExcelController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private Security $security
    ) {}

    #[Route('/api/orders/export/excel', name: 'orders_export_excel', methods: ['GET'])]
    // Any authenticated user; the rows are scoped to the orders the caller may see.
    #[IsGranted('ROLE_USER')]
    public function exportToExcel(
        OrderRepository $orderRepository,
        Request $request
    ): StreamedResponse {
        try {
            SpreadsheetExport::raiseMemoryLimit('512M');
            set_time_limit(300); // 5 minutes

            $spreadsheet = new Spreadsheet();

            // Create Orders sheet with items included
            $ordersSheet = $spreadsheet->getActiveSheet();
            $ordersSheet->setTitle('Orders');

            $orderHeaders = [
                'Order ID',
                'Order Number',
                'User Email',
                'Status',
                'Archived',
                'Created At',
                'Product ID',
                'Product Name',
                'Product Code',
                'Quantity'
            ];

            $this->writeHeaders($ordersSheet, $orderHeaders);

            $currentUser = $this->security->getUser();
            $isAdmin = $this->isGranted('ROLE_ADMIN');

            $orderNumberFilter = RequestInput::query($request, 'orderNumber');
            $statusFilters = array_filter($request->query->all('status'), 'is_string');
            $clientCodeFilter = RequestInput::query($request, 'user_client_code') ?? RequestInput::query($request, 'user.client.code');
            $archivedFilter = $this->booleanQuery($request, 'isArchived');
            // Drafts are left out unless they are asked for, as before.
            $draftFilter = $this->booleanQuery($request, 'isDraft') ?? false;

            $qb = $orderRepository->createQueryBuilder('o')
                ->leftJoin('o.user', 'u')
                ->leftJoin('o.items', 'i')
                ->leftJoin('i.product', 'p')
                ->select('o', 'u', 'i', 'p')
                ->where('o.isDraft = :isDraft')
                ->setParameter('isDraft', $draftFilter)
                ->orderBy('o.orderNumber', 'ASC')
                ->addOrderBy('i.id', 'ASC');

            if (!$isAdmin) {
                $this->scopeToCaller($qb, $currentUser);
            }

            if ($archivedFilter !== null) {
                $qb->andWhere('o.isArchived = :isArchived')
                   ->setParameter('isArchived', $archivedFilter);
            }

            if ($orderNumberFilter) {
                $qb->andWhere('o.orderNumber LIKE :orderNumber')
                   ->setParameter('orderNumber', '%' . $orderNumberFilter . '%');
            }

            if (!empty($statusFilters)) {
                $qb->andWhere('o.status IN (:statuses)')
                   ->setParameter('statuses', $statusFilters);
            }

            if ($clientCodeFilter) {
                $qb->leftJoin('u.client', 'c')
                   ->andWhere('c.code = :clientCode')
                   ->setParameter('clientCode', $clientCodeFilter);
            }

            // One result set serves both sheets. toIterable() is not an option here:
            // Doctrine forbids iterating queries with fetch-joined to-many collections.
            $orders = $qb->getQuery()->getResult();

            $row = 2;
            $lastOrderId = null;
            $orderStartRow = 2;

            foreach ($orders as $order) {
                if ($lastOrderId !== $order->getId()) {
                    // Apply merge styling to previous order if exists
                    if ($lastOrderId !== null && $row > $orderStartRow) {
                        $this->mergeOrderCells($ordersSheet, $orderStartRow, $row - 1);
                    }

                    $orderStartRow = $row;
                    $lastOrderId = $order->getId();
                }

                $user = $order->getUser();
                $items = $order->getItems();

                // If order has no items, write one row with empty item data
                if ($items->isEmpty()) {
                    $this->writeOrderRow($ordersSheet, $order, $user, null, $row);
                    $row++;
                } else {
                    foreach ($items as $item) {
                        $this->writeOrderRow($ordersSheet, $order, $user, $item, $row);
                        $row++;
                    }
                }
            }

            // Apply merge styling to the last order
            if ($lastOrderId !== null && $row > $orderStartRow) {
                $this->mergeOrderCells($ordersSheet, $orderStartRow, $row - 1);
            }

            // Apply borders to the whole data range in ONE call instead of one
            // applyFromArray per row (PhpSpreadsheet's worst-case pattern).
            if ($row > 2) {
                $ordersSheet->getStyle('A2:J' . ($row - 1))->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'D9D9D9']
                        ]
                    ]
                ]);
            }

            $ordersSheet->setAutoFilter('A1:J' . ($row - 1));

            // Create separate Order Items sheet for detailed view
            $itemsSheet = $spreadsheet->createSheet();
            $itemsSheet->setTitle('Order Items Detail');

            $itemHeaders = [
                'Order Number',
                'User Email',
                'Product ID',
                'Product Name',
                'Product Code',
                'Quantity',
                'Item Created At'
            ];

            $this->writeHeaders($itemsSheet, $itemHeaders);

            // Reuses the hydrated orders (same filters and ordering: orders by orderNumber,
            // items by id). The zebra fill array is built once and applied per row.
            $evenRowFill = [
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'F2F2F2']
                ]
            ];
            $row = 2;
            foreach ($orders as $order) {
                $user = $order->getUser();

                foreach ($order->getItems() as $orderItem) {
                    $product = $orderItem->getProduct();
                    if ($product === null) {
                        // Items without a product are left out of this sheet.
                        continue;
                    }

                    SpreadsheetExport::text($itemsSheet, 'A' . $row, $order->getOrderNumber());
                    SpreadsheetExport::text($itemsSheet, 'B' . $row, $user ? $user->getEmail() : '');
                    $itemsSheet->setCellValue('C' . $row, $product->getId());
                    SpreadsheetExport::text($itemsSheet, 'D' . $row, $product->getName());
                    SpreadsheetExport::text($itemsSheet, 'E' . $row, $product->getPartNo() ?? '');
                    $itemsSheet->setCellValue('F' . $row, $orderItem->getQuantity());
                    $itemsSheet->setCellValue('G' . $row, $orderItem->getCreatedAt() ? $orderItem->getCreatedAt()->format('Y-m-d H:i:s') : '');

                    if ($row % 2 == 0) {
                        $itemsSheet->getStyle('A' . $row . ':G' . $row)->applyFromArray($evenRowFill);
                    }

                    $row++;
                }
            }

            $itemsSheet->setAutoFilter('A1:G' . ($row - 1));

            // Create Summary sheet (only for bulk exports, not single-order)
            if (!$orderNumberFilter) {
                $summarySheet = $spreadsheet->createSheet();
                $summarySheet->setTitle('Summary');
                $this->createSummarySheet($summarySheet, $orderRepository, $isAdmin ? null : $currentUser);
            }

            // All cell data is copied into the spreadsheet; detach the managed entities
            // so the writer doesn't compete with the identity map for memory.
            $this->entityManager->clear();

            $writer = new Xlsx($spreadsheet);

            $response = new StreamedResponse();
            $response->setCallback(function () use ($writer) {
                $writer->save('php://output');
            });

            $filename = 'orders_' . date('Y-m-d_H-i-s') . '.xlsx';
            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;

        } catch (\Exception $e) {
            $this->logger->error('Error exporting orders to Excel: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * The same scope as the order list (OrderClientExtension): the orders of the
     * caller's company, or the caller's own orders when the account has no company.
     */
    private function scopeToCaller(QueryBuilder $qb, mixed $user): void
    {
        if (!$user instanceof User) {
            $qb->andWhere('1 = 0');

            return;
        }

        if ($user->getClient() !== null) {
            $qb->andWhere('IDENTITY(u.client) = :scopeClientId')
               ->setParameter('scopeClientId', $user->getClient()->getId());
        } else {
            $qb->andWhere('u.id = :scopeUserId')
               ->setParameter('scopeUserId', $user->getId());
        }
    }

    /** A "true"/"false" query parameter; null when absent. */
    private function booleanQuery(Request $request, string $name): ?bool
    {
        $value = RequestInput::query($request, $name);
        if ($value === null || $value === '') {
            return null;
        }

        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean === null) {
            throw new BadRequestHttpException(sprintf('Query parameter "%s" must be true or false.', $name));
        }

        return $boolean;
    }

    private function writeOrderRow($sheet, $order, $user, $item, int $row): void
    {
        $sheet->setCellValue('A' . $row, $order->getId());
        SpreadsheetExport::text($sheet, 'B' . $row, $order->getOrderNumber());
        SpreadsheetExport::text($sheet, 'C' . $row, $user ? $user->getEmail() : '');
        SpreadsheetExport::text($sheet, 'D' . $row, $order->getStatus());
        $sheet->setCellValue('E' . $row, $order->getIsArchived() ? 'Yes' : 'No');
        $sheet->setCellValue('F' . $row, $order->getCreatedAt() ? $order->getCreatedAt()->format('Y-m-d H:i:s') : '');

        $product = $item?->getProduct();
        $sheet->setCellValue('G' . $row, $product?->getId() ?? '');
        SpreadsheetExport::text($sheet, 'H' . $row, $product?->getName());
        SpreadsheetExport::text($sheet, 'I' . $row, $product?->getPartNo());
        $sheet->setCellValue('J' . $row, $item ? $item->getQuantity() : '');

        // Borders are applied once over the full data range after the loop (see exportToExcel).
    }

    private function mergeOrderCells($sheet, int $startRow, int $endRow): void
    {
        // Merge cells for order-level data (columns A-F)
        $columnsToMerge = ['A', 'B', 'C', 'D', 'E', 'F'];

        foreach ($columnsToMerge as $column) {
            $sheet->mergeCells("{$column}{$startRow}:{$column}{$endRow}");
        }

        // Vertical centering for the whole merged block in one call.
        $sheet->getStyle("A{$startRow}:F{$endRow}")->applyFromArray([
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ]);

        // Apply alternating row color to the entire order block
        if ($startRow % 2 == 0) {
            $sheet->getStyle("A{$startRow}:J{$endRow}")->applyFromArray([
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'F2F2F2']
                ]
            ]);
        }
    }

    private function createSummarySheet($sheet, OrderRepository $orderRepository, $filterUser = null): void
    {
        $sheet->setCellValue('A1', 'Order Export Summary');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);

        $sheet->setCellValue('A3', 'Export Date:');
        $sheet->setCellValue('B3', date('Y-m-d H:i:s'));

        // Calculate statistics (excluding draft orders)
        $totalQb = $orderRepository->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->leftJoin('o.user', 'u')
            ->where('o.status != :draftStatus')
            ->setParameter('draftStatus', 'draft');

        if ($filterUser) {
            $this->scopeToCaller($totalQb, $filterUser);
        }

        $totalOrders = $totalQb->getQuery()->getSingleScalarResult();

        // Count orders by status (excluding draft orders)
        $statusQb = $orderRepository->createQueryBuilder('o')
            ->select('o.status', 'COUNT(o.id) as count')
            ->leftJoin('o.user', 'u')
            ->where('o.status != :draftStatus')
            ->setParameter('draftStatus', 'draft')
            ->groupBy('o.status');

        if ($filterUser) {
            $this->scopeToCaller($statusQb, $filterUser);
        }

        $statusStats = $statusQb->getQuery()->getResult();

        $sheet->setCellValue('A5', 'Total Orders:');
        $sheet->setCellValue('B5', $totalOrders);

        $sheet->setCellValue('A7', 'Orders by Status');
        $sheet->getStyle('A7')->getFont()->setBold(true);

        $row = 8;
        foreach ($statusStats as $stat) {
            $sheet->setCellValue('A' . $row, $stat['status']);
            $sheet->setCellValue('B' . $row, $stat['count']);
            $row++;
        }

        $sheet->getColumnDimension('A')->setWidth(20);
        $sheet->getColumnDimension('B')->setWidth(15);
    }

    private function writeHeaders($sheet, array $headers): void
    {
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF']
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '4472C4']
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ]
        ];

        $column = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($column . '1', $header);
            $sheet->getStyle($column . '1')->applyFromArray($headerStyle);
            $sheet->getColumnDimension($column)->setAutoSize(true);
            $column++;
        }
    }
}
