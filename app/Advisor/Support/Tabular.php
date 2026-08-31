<?php

namespace App\Advisor\Support;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Shared\File as SpreadsheetTemp;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;

final class Tabular
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function excelRows(string $path, string $sheet, int $headerRow = 1): array
    {
        return self::rowsFromGrid(self::excelGrid($path, $sheet), $sheet, $headerRow);
    }

    /**
     * Load several worksheets from the same workbook without reopening the file.
     *
     * @param  list<string>  $sheets
     * @return array<string, list<array<string, mixed>>>
     */
    public static function excelBook(string $path, array $sheets, int $headerRow = 1): array
    {
        try {
            $spreadsheet = self::openSpreadsheet($path);
            $result = [];
            foreach ($sheets as $sheet) {
                $result[$sheet] = self::rowsFromGrid(self::gridFromWorksheet($spreadsheet, $sheet, $path), $sheet, $headerRow);
            }
            $spreadsheet->disconnectWorksheets();

            return $result;
        } catch (RuntimeException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new RuntimeException('Impossibile leggere '.$path.': '.$error->getMessage(), 0, $error);
        }
    }

    /**
     * @return list<list<mixed>>
     */
    public static function excelGrid(string $path, string $sheet): array
    {
        try {
            $spreadsheet = self::openSpreadsheet($path);
            $grid = self::gridFromWorksheet($spreadsheet, $sheet, $path);
            $spreadsheet->disconnectWorksheets();

            return $grid;
        } catch (RuntimeException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new RuntimeException('Impossibile leggere '.$path.': '.$error->getMessage(), 0, $error);
        }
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
            if (isset($headers[0]) && str_starts_with((string) $headers[0], "\xEF\xBB\xBF")) {
                $headers[0] = substr((string) $headers[0], 3);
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

    /**
     * Replace non-finite floats so json_encode never emits invalid JSON.
     */
    public static function jsonSafe(mixed $value): mixed
    {
        if (is_float($value) && ! is_finite($value)) {
            return null;
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[$key] = self::jsonSafe($item);
            }

            return $clean;
        }

        return $value;
    }

    public static function cell(mixed $value): mixed
    {
        $value = self::plain($value);
        if ($value === null || $value === '') {
            return null;
        }
        if (is_float($value) && ! is_finite($value)) {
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

    /**
     * @param  list<list<mixed>>  $grid
     * @return list<array<string, mixed>>
     */
    private static function rowsFromGrid(array $grid, string $sheet, int $headerRow): array
    {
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
    private static function gridFromWorksheet(Spreadsheet $spreadsheet, string $sheet, string $path): array
    {
        $worksheet = $spreadsheet->getSheetByName($sheet);
        if ($worksheet === null) {
            throw new RuntimeException("Missing worksheet {$sheet} in {$path}");
        }
        $raw = $worksheet->toArray(null, true, false, false);
        $grid = [];
        foreach ($raw as $row) {
            $grid[] = array_map(self::plain(...), array_values($row));
        }

        return $grid;
    }

    private static function openSpreadsheet(string $path): Spreadsheet
    {
        SpreadsheetTemp::setUseUploadTempDirectory(true);
        $previousTmp = getenv('TMPDIR');
        putenv('TMPDIR='.self::hostTempDir());

        try {
            return self::withoutOpenBasedirWarnings(function () use ($path) {
                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);

                return $reader->load($path);
            });
        } finally {
            if ($previousTmp === false) {
                putenv('TMPDIR');
            } else {
                putenv('TMPDIR='.$previousTmp);
            }
        }
    }

    private static function hostTempDir(): string
    {
        $directory = storage_path('app/phpspreadsheet');
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            return sys_get_temp_dir();
        }

        return $directory;
    }

    /**
     * Shared hosting open_basedir treats zip-internal paths such as
     * /xl/tables/table1.xml as filesystem paths. PhpSpreadsheet then
     * trips file_exists(); Laravel turns that warning into an exception.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function withoutOpenBasedirWarnings(callable $callback): mixed
    {
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
            if (str_contains($message, 'open_basedir')) {
                return true;
            }
            if (is_callable($previous)) {
                return (bool) $previous($severity, $message, $file, $line);
            }

            return false;
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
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
