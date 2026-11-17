<?php

declare(strict_types=1);

namespace App\Service;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Shared rules of the Excel exports.
 */
final class SpreadsheetExport
{
    /**
     * Writes user-controlled text as an explicit string cell. A value starting
     * with "=", "+", "-" or "@" would otherwise be stored as a formula and
     * evaluated by the spreadsheet application of whoever opens the export.
     */
    public static function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
    }

    /**
     * Raises the memory limit to at least $limit (e.g. "256M"). Never lowers it:
     * a process that already runs with more keeps what it has.
     */
    public static function raiseMemoryLimit(string $limit): void
    {
        $current = self::bytes((string) ini_get('memory_limit'));
        if ($current === -1 || $current >= self::bytes($limit)) {
            return;
        }

        ini_set('memory_limit', $limit);
    }

    /** Bytes of a php.ini size ("512M", "1G", "-1" for unlimited). */
    public static function bytes(string $size): int
    {
        $size = trim($size);
        $number = (int) $size;

        return match (strtoupper(substr($size, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }

    private function __construct()
    {
    }
}
