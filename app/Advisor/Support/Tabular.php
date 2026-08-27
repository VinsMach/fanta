<?php

namespace App\Advisor\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

final class Tabular
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function excelRows(string $path, string $sheet, int $headerRow = 1): array
    {
        $grid = self::excelGrid($path, $sheet);
        if ($grid === []) {
            return [];
        }
        $headerIndex = $headerRow - 1;
        if (! isset($grid[$headerIndex])) {
            throw new RuntimeException("{$sheet}: missing header row {$headerRow}");
        }
        $headers = array_map(fn ($value) => trim((string) $value), $grid[$headerIndex]);
        $rows = [];
        for ($i = $headerIndex + 1; $i < count($grid); $i++) {
            $row = [];
            $empty = true;
            foreach ($headers as $column => $header) {
                if ($header === '') {
                    continue;
                }
                $value = self::cell($grid[$i][$column] ?? null);
                if ($value !== null && $value !== '') {
                    $empty = false;
                }
                $row[$header] = $value;
            }
            if (! $empty) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<list<mixed>>
     */
    public static function excelGrid(string $path, string $sheet): array
    {
        $spreadsheet = IOFactory::load($path);
        $worksheet = $spreadsheet->getSheetByName($sheet);
        if ($worksheet === null) {
            throw new RuntimeException("Missing worksheet {$sheet} in {$path}");
        }
        $highestRow = $worksheet->getHighestRow();
        $highestColumn = Coordinate::columnIndexFromString($worksheet->getHighestColumn());
        $grid = [];
        for ($row = 1; $row <= $highestRow; $row++) {
            $values = [];
            for ($column = 1; $column <= $highestColumn; $column++) {
                $cell = $worksheet->getCell(Coordinate::stringFromColumnIndex($column).$row);
                $values[] = self::excelValue($cell->getValue());
            }
            $grid[] = $values;
        }
        $spreadsheet->disconnectWorksheets();

        return $grid;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function csvRows(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to read {$path}");
        }
        try {
            $headers = fgetcsv($handle);
            if ($headers === false) {
                return [];
            }
            $headers = array_map(fn ($value) => trim((string) $value), $headers);
            $rows = [];
            while (($data = fgetcsv($handle)) !== false) {
                $row = [];
                $empty = true;
                foreach ($headers as $index => $header) {
                    if ($header === '') {
                        continue;
                    }
                    $value = self::cell($data[$index] ?? null);
                    if ($value !== null && $value !== '') {
                        $empty = false;
                    }
                    $row[$header] = $value;
                }
                if (! $empty) {
                    $rows[] = $row;
                }
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    public static function requireColumns(array $rows, array $required, string $source): void
    {
        $available = $rows === [] ? [] : array_keys($rows[0]);
        $missing = array_values(array_diff($required, $available));
        if ($missing !== []) {
            sort($missing);
            throw new \InvalidArgumentException($source.': missing required columns ['.implode(', ', $missing).']');
        }
    }

    public static function cell(mixed $value): mixed
    {
        $value = self::plain($value);
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            if (is_numeric($value)) {
                return str_contains($value, '.') ? (float) $value : (int) $value;
            }
        }

        return $value;
    }

    public static function dateString(mixed $value): ?string
    {
        $value = self::plain($value);
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_numeric($value) && (float) $value > 20000) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                // fall through
            }
        }
        $text = (string) $value;

        return substr($text, 0, 10);
    }

    private static function excelValue(mixed $value): mixed
    {
        return self::plain($value);
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }
        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }
        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        return $value;
    }
}
