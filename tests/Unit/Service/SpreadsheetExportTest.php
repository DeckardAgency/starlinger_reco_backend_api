<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\SpreadsheetExport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpreadsheetExportTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function sizes(): iterable
    {
        yield 'megabytes' => ['256M', 256 * 1024 * 1024];
        yield 'gigabytes' => ['1G', 1024 * 1024 * 1024];
        yield 'kilobytes, lower case' => ['64k', 64 * 1024];
        yield 'bytes' => ['1048576', 1048576];
        yield 'unlimited' => ['-1', -1];
    }

    #[DataProvider('sizes')]
    public function testIniSizesAreReadAsBytes(string $size, int $bytes): void
    {
        self::assertSame($bytes, SpreadsheetExport::bytes($size));
    }

    public function testMemoryLimitIsRaisedButNeverLowered(): void
    {
        $before = (string) ini_get('memory_limit');

        try {
            ini_set('memory_limit', '900M');
            SpreadsheetExport::raiseMemoryLimit('256M');
            self::assertSame('900M', ini_get('memory_limit'), 'a higher limit is kept');

            SpreadsheetExport::raiseMemoryLimit('1G');
            self::assertSame('1G', ini_get('memory_limit'), 'a lower limit is raised');

            ini_set('memory_limit', '-1');
            SpreadsheetExport::raiseMemoryLimit('512M');
            self::assertSame('-1', ini_get('memory_limit'), 'unlimited stays unlimited');
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function formulaLikeText(): iterable
    {
        yield 'equals' => ['=HYPERLINK("http://example.test","x")'];
        yield 'plus' => ['+43 1 000'];
        yield 'minus' => ['-2+3'];
        yield 'at' => ['@SUM(A1)'];
    }

    #[DataProvider('formulaLikeText')]
    public function testFormulaLikeTextIsStoredAsAString(string $text): void
    {
        $sheet = (new Spreadsheet())->getActiveSheet();

        SpreadsheetExport::text($sheet, 'A1', $text);

        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A1')->getDataType());
        self::assertSame($text, $sheet->getCell('A1')->getValue());
    }

    public function testMissingTextIsAnEmptyString(): void
    {
        $sheet = (new Spreadsheet())->getActiveSheet();

        SpreadsheetExport::text($sheet, 'A1', null);

        self::assertSame('', $sheet->getCell('A1')->getValue());
    }
}
