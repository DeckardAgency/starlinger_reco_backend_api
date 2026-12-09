<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Order;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Each Excel export is generated for real and read back: the header row, one data
 * row of a fixture, and the handling of text a spreadsheet would take for a formula.
 */
final class ExcelExportApiTest extends IsolationTestCase
{
    private const FORMULA = '=1+1';

    protected static function prefix(): string
    {
        return 'xls';
    }

    public function testClientExportListsClientsWithTheirColumns(): void
    {
        $this->clientA->setEmail('a-' . $this->key . '@example.test')->setVatNumber(self::FORMULA);
        $this->em->flush();

        $sheet = $this->export('/api/clients/export/excel', 'Clients');

        self::assertSame(
            ['ID', 'Name', 'Code', 'Email', 'Phone', 'Address', 'VAT Number', 'Account Type', 'Active', 'Archived', 'Users Count', 'Created At'],
            $this->row($sheet, 1)
        );
        $row = $this->rowWhere($sheet, 'C', $this->clientA->getCode());
        $cells = $this->row($sheet, $row);
        self::assertSame($this->clientA->getId(), (int) $cells[0]);
        self::assertSame($this->clientA->getName(), $cells[1]);
        self::assertSame('a-' . $this->key . '@example.test', $cells[3]);
        self::assertSame('Customer', $cells[7]);
        self::assertSame('Yes', $cells[8]);
        self::assertSame('No', $cells[9]);
        self::assertSame(3, (int) $cells[10], 'user, client admin and finance user of company A');
        $this->assertIsText($sheet, 'G' . $row, self::FORMULA);
    }

    public function testUserExportListsUsersWithTheirColumns(): void
    {
        $this->userA->setFirstName(self::FORMULA)->setLastLoginAt(new \DateTime('2026-11-30 08:15:00'));
        $this->makeOrder($this->userA);
        $this->em->flush();

        $sheet = $this->export('/api/users/export/excel', 'Users');

        self::assertSame(
            ['ID', 'Email', 'First Name', 'Last Name', 'Phone', 'Roles', 'Client', 'Active', 'Orders Count', 'Created At', 'Last Login'],
            $this->row($sheet, 1)
        );
        $row = $this->rowWhere($sheet, 'B', $this->userA->getEmail());
        $cells = $this->row($sheet, $row);
        self::assertSame($this->userA->getId(), (int) $cells[0]);
        self::assertSame('User-a', $cells[3]);
        self::assertStringContainsString('ROLE_CLIENT', (string) $cells[5]);
        self::assertSame($this->clientA->getName(), $cells[6]);
        self::assertSame('Yes', $cells[7]);
        self::assertSame(1, (int) $cells[8]);
        self::assertSame('2026-11-30 08:15:00', $cells[10]);
        $this->assertIsText($sheet, 'C' . $row, self::FORMULA);
    }

    public function testProductExportListsProductsWithTheirColumns(): void
    {
        $this->product->setShortDescription('@SUM(A1)')->setUnit('pcs');
        $this->em->flush();

        foreach (['/api/products/export/excel', '/api/v1/products/export/excel'] as $url) {
            $sheet = $this->export($url, 'Products');

            self::assertSame(
                ['ID', 'Name', 'Part Number', 'Short Description', 'Unit', 'Price', 'Weight', 'Technical Description', 'Featured Image', 'Created At', 'Updated At'],
                $this->row($sheet, 1),
                $url
            );
            $row = $this->rowWhere($sheet, 'C', 'PN-' . $this->key);
            $cells = $this->row($sheet, $row);
            self::assertSame($this->product->getId(), (int) $cells[0]);
            self::assertSame('Isolation Product ' . $this->key, $cells[1]);
            self::assertSame('pcs', $cells[4]);
            self::assertSame(100.0, (float) $cells[5]);
            $this->assertIsText($sheet, 'D' . $row, '@SUM(A1)');
        }
    }

    public function testOrderExportListsOrdersAndTheirItems(): void
    {
        $order = $this->makeOrder($this->userA);
        $this->em->flush();
        $number = (string) $order->getOrderNumber();

        foreach (['/api/orders/export/excel', '/api/v1/orders/export/excel'] as $url) {
            $sheet = $this->export($url . '?orderNumber=' . urlencode($number), 'Orders');

            self::assertSame(
                ['Order ID', 'Order Number', 'User Email', 'Status', 'Archived', 'Created At', 'Product ID', 'Product Name', 'Product Code', 'Quantity'],
                $this->row($sheet, 1),
                $url
            );
            $row = $this->rowWhere($sheet, 'B', $number);
            $cells = $this->row($sheet, $row);
            self::assertSame($order->getId(), (int) $cells[0]);
            self::assertSame($this->userA->getEmail(), $cells[2]);
            self::assertSame(Order::STATUS_NEW, $cells[3]);
            self::assertSame('No', $cells[4]);
            self::assertSame($this->product->getId(), (int) $cells[6]);
            self::assertSame('Isolation Product ' . $this->key, $cells[7]);
            self::assertSame('PN-' . $this->key, $cells[8]);
            self::assertSame(2, (int) $cells[9]);

            $items = $sheet->getParent()->getSheetByName('Order Items Detail');
            self::assertNotNull($items);
            self::assertSame(
                ['Order Number', 'User Email', 'Product ID', 'Product Name', 'Product Code', 'Quantity', 'Item Created At'],
                $this->row($items, 1)
            );
            self::assertSame($number, $this->row($items, 2)[0]);
        }
    }

    public function testExportsNeverLowerTheMemoryLimit(): void
    {
        $before = ini_get('memory_limit');
        // Above every limit an export asks for.
        ini_set('memory_limit', '2G');

        try {
            foreach (['/api/clients/export/excel', '/api/users/export/excel', '/api/products/export/excel', '/api/orders/export/excel'] as $url) {
                self::assertSame(200, $this->get($url, $this->admin)['status'], $url);
                self::assertSame('2G', ini_get('memory_limit'), $url);
            }
        } finally {
            ini_set('memory_limit', (string) $before);
        }
    }

    // --- helpers ------------------------------------------------------------------

    private function export(string $url, string $sheetName): Worksheet
    {
        $response = $this->get($url, $this->admin);
        self::assertSame(200, $response['status'], $url . ': ' . substr($response['raw'], 0, 300));
        self::assertStringStartsWith('PK', $response['raw'], 'expected an .xlsx document');

        $file = tempnam(sys_get_temp_dir(), 'xls-export-');
        try {
            file_put_contents($file, $response['raw']);
            $sheet = IOFactory::createReader('Xlsx')->load($file)->getSheetByName($sheetName);
        } finally {
            unlink($file);
        }
        self::assertNotNull($sheet, 'sheet "' . $sheetName . '"');

        return $sheet;
    }

    /** @return list<mixed> the raw cell values of a row, without trailing empty cells */
    private function row(Worksheet $sheet, int $row): array
    {
        $values = [];
        foreach ($sheet->getRowIterator($row, $row)->current()->getCellIterator('A', $sheet->getHighestDataColumn()) as $cell) {
            $values[] = $cell->getValue();
        }
        while ($values !== [] && ($values[array_key_last($values)] === null || $values[array_key_last($values)] === '')) {
            array_pop($values);
        }

        return $values;
    }

    private function rowWhere(Worksheet $sheet, string $column, string $value): int
    {
        for ($row = 2; $row <= $sheet->getHighestDataRow(); ++$row) {
            if ((string) $sheet->getCell($column . $row)->getValue() === $value) {
                return $row;
            }
        }
        self::fail(sprintf('No row with "%s" in column %s.', $value, $column));
    }

    /** The cell holds the text itself: a string cell, not a formula to evaluate. */
    private function assertIsText(Worksheet $sheet, string $cell, string $expected): void
    {
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell($cell)->getDataType(), $cell);
        self::assertSame($expected, $sheet->getCell($cell)->getValue(), $cell);
        self::assertSame($expected, $sheet->getCell($cell)->getCalculatedValue(), $cell);
    }
}
