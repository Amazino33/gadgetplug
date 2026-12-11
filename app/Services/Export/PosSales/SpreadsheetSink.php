<?php

declare(strict_types=1);

namespace App\Services\Export\PosSales;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use ZipArchive;

/**
 * Several named tables written side by side, as one workbook or as CSVs in a zip.
 *
 * Rows can go to any sheet in any order. OpenSpout keeps one stream per XLSX
 * sheet, so the exporter walks the sales once and drops each sale's row, its
 * payment lines and its items onto their own sheets as it goes, then fills the
 * Summary — the first sheet — last, once every figure in it is known.
 *
 * Money is written as numbers with a ₦ format, never as text, so a column sums
 * in Excel. CSV carries the same numbers without the formatting.
 */
final class SpreadsheetSink
{
    public const TEXT = 'text';

    public const MONEY = 'money';

    public const INT = 'int';

    /** A quantity: whole for most shops, 0.5 for one that sells halves. */
    public const QTY = 'qty';

    public const NUMBER = 'number';

    /** Excel's own "light red fill". */
    private const HIGHLIGHT = 'FFC7CE';

    private const MONEY_FORMAT = '"₦"#,##0.00';

    private ?XlsxWriter $xlsx = null;

    /** @var array<string, array{title: string, columns: list<array{0: string, 1: string, 2: float}>, sheet: mixed, rows: int, csv: ?CsvWriter, csvPath: ?string}> */
    private array $sheets = [];

    /** @var array<string, Style> */
    private array $styles = [];

    private ?string $current = null;

    public function __construct(
        private readonly string $format,
        private readonly string $xlsxPath,
        private readonly string $workDir,
    ) {
        if ($format === PosSalesExportFilters::FORMAT_XLSX) {
            $this->xlsx = new XlsxWriter();
            $this->xlsx->openToFile($xlsxPath);
        }
    }

    /**
     * Open a sheet. With columns, it starts with a frozen, filterable header
     * row and every row after it takes its cell types from the columns.
     *
     * @param  list<array{0: string, 1: string, 2: float}>  $columns  [header, kind, width]
     * @param  list<float>  $widths  Column widths for a sheet without a header row.
     */
    public function sheet(string $key, string $title, array $columns = [], array $widths = []): void
    {
        $sheet = null;
        $csv = null;
        $csvPath = null;

        if ($this->xlsx) {
            $sheet = $this->sheets === [] ? $this->xlsx->getCurrentSheet() : $this->xlsx->addNewSheetAndMakeItCurrent();
            $sheet->setName(mb_substr($title, 0, 31));
            $this->current = $key;

            foreach ($columns !== [] ? array_column($columns, 2) : $widths as $i => $width) {
                $sheet->setColumnWidth($width, $i + 1);
            }

            if ($columns !== []) {
                $sheet->setSheetView((new SheetView())->setFreezeRow(2));
            }
        } else {
            $csvPath = $this->workDir.DIRECTORY_SEPARATOR.$key.'.csv';
            $csv = new CsvWriter();
            $csv->openToFile($csvPath);
        }

        $this->sheets[$key] = [
            'title'   => $title,
            'columns' => $columns,
            'sheet'   => $sheet,
            'rows'    => 0,
            'csv'     => $csv,
            'csvPath' => $csvPath,
        ];

        if ($columns !== []) {
            $this->row($key, array_column($columns, 0), array_fill(0, count($columns), self::TEXT), bold: true);
        }
    }

    /**
     * @param  list<mixed>  $values
     * @param  list<string>  $kinds  Per-cell types; defaults to the sheet's columns.
     * @param  list<int>  $highlightCells  Zero-based cells to highlight on their own.
     */
    public function row(
        string $key,
        array $values,
        array $kinds = [],
        bool $highlight = false,
        array $highlightCells = [],
        bool $bold = false,
    ): void {
        $sheet = $this->sheets[$key] ?? throw new RuntimeException("No sheet named {$key}.");
        $kinds = $kinds ?: array_column($sheet['columns'], 1);

        if ($sheet['csv']) {
            $sheet['csv']->addRow(Row::fromValues(array_map(
                fn ($value, $i) => $this->csvValue($value, $kinds[$i] ?? self::TEXT),
                $values,
                array_keys($values),
            )));
            $this->sheets[$key]['rows']++;

            return;
        }

        if ($this->current !== $key) {
            $this->xlsx->setCurrentSheet($sheet['sheet']);
            $this->current = $key;
        }

        $cells = [];

        foreach (array_values($values) as $i => $value) {
            $kind = $kinds[$i] ?? self::TEXT;
            $cells[] = Cell::fromValue(
                $this->xlsxValue($value, $kind),
                $this->style($kind, $highlight || in_array($i, $highlightCells, true), $bold),
            );
        }

        $this->xlsx->addRow(new Row($cells));
        $this->sheets[$key]['rows']++;
    }

    public function blank(string $key): void
    {
        $this->row($key, ['']);
    }

    /**
     * Close everything and leave the finished file at $path: the workbook, or
     * a zip holding one CSV per sheet named "{base}_{sheet}.csv".
     */
    public function finish(string $path, string $baseName): void
    {
        if ($this->xlsx) {
            foreach ($this->sheets as $sheet) {
                $count = count($sheet['columns']);

                if ($count > 0 && $sheet['rows'] > 1) {
                    $sheet['sheet']->setAutoFilter(new AutoFilter(0, 1, $count - 1, $sheet['rows']));
                }
            }

            $this->xlsx->close();

            if ($path !== $this->xlsxPath) {
                rename($this->xlsxPath, $path);
            }

            return;
        }

        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the export file.');
        }

        foreach ($this->sheets as $key => $sheet) {
            $sheet['csv']->close();
            $zip->addFile($sheet['csvPath'], $baseName.'_'.$key.'.csv');
        }

        $zip->close();

        foreach ($this->sheets as $sheet) {
            @unlink($sheet['csvPath']);
        }
    }

    private function xlsxValue(mixed $value, string $kind): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($kind) {
            self::MONEY  => round((float) $value, 2),
            self::INT    => (int) $value,
            self::QTY    => is_numeric($value) ? $value + 0 : (string) $value,
            self::NUMBER => is_numeric($value) ? round((float) $value, 1) : (string) $value,
            default      => is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value,
        };
    }

    private function csvValue(mixed $value, string $kind): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($kind) {
            self::MONEY  => number_format((float) $value, 2, '.', ''),
            self::NUMBER => is_numeric($value) ? (string) round((float) $value, 1) : (string) $value,
            self::QTY    => is_numeric($value) ? (string) ($value + 0) : (string) $value,
            default      => is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value,
        };
    }

    private function style(string $kind, bool $highlight, bool $bold): Style
    {
        $key = $kind.'|'.(int) $highlight.'|'.(int) $bold;

        if (isset($this->styles[$key])) {
            return $this->styles[$key];
        }

        $style = new Style();

        if ($kind === self::MONEY) {
            $style->setFormat(self::MONEY_FORMAT);
        } elseif ($kind === self::INT) {
            $style->setFormat('0');
        }

        if ($highlight) {
            $style->setBackgroundColor(self::HIGHLIGHT);
        }

        if ($bold) {
            $style->setFontBold();
        }

        return $this->styles[$key] = $style;
    }
}
