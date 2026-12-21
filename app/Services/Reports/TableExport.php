<?php

declare(strict_types=1);

namespace App\Services\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a table as an Excel workbook (.xlsx, the default) or a CSV, chosen by the `format` query value. */
final class TableExport
{
    public const FORMATS = ['xlsx', 'csv'];

    private const XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Hope Center typeface; Excel shows its own default where Somar Sans is not installed. */
    private const FONT = 'Somar Sans';

    public function __construct(private CsvExport $csv) {}

    public static function format(?string $requested): string
    {
        return in_array($requested, self::FORMATS, true) ? $requested : 'xlsx';
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<list<scalar|null>>  $rows
     * @param  list<int>  $numeric  zero-based columns written as numbers when the value is a plain decimal of at most 15 digits
     * @param  list<array{0: string, 1: string}>  $definitions  X4: [term, explanation] lines written on a second "Definitions" sheet (Excel only)
     */
    public function stream(string $format, string $name, array $headings, iterable $rows, array $numeric = [], bool $rightToLeft = false, array $definitions = []): StreamedResponse
    {
        if ($format === 'csv') {
            return $this->csv->stream($name.'.csv', $headings, $rows);
        }

        return new StreamedResponse(function () use ($headings, $rows, $numeric, $rightToLeft, $definitions) {
            $options = new Options;
            foreach (array_keys($headings) as $column) {
                $options->setColumnWidth(max(12, min(40, mb_strlen($headings[$column]) + 6)), $column + 1);
            }
            $writer = new Writer($options);
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Export')->setSheetView((new SheetView(rightToLeft: $rightToLeft))->withFreezeRow(2));
            $bold = new Style(fontBold: true);
            $writer->addRow(new Row(array_map(fn ($heading) => $this->text($heading, $bold), array_values($headings))));
            foreach ($rows as $values) {
                $cells = [];
                foreach (array_values($values) as $index => $value) {
                    $cells[] = $this->cell($value, in_array($index, $numeric, true));
                }
                $writer->addRow(new Row($cells));
            }
            if ($definitions !== []) {
                $sheet = $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName(mb_substr(__('data.definitions_sheet'), 0, 31))->setSheetView(new SheetView(rightToLeft: $rightToLeft));
                foreach ($definitions as [$term, $text]) {
                    $writer->addRow(new Row([$this->text($term, $bold), $this->text($text)]));
                }
            }
            $writer->close();
        }, 200, [
            'Content-Type' => self::XLSX_TYPE,
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'.xlsx"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * A branded workbook (Hope Center identity: red #BE1F24 headers, the shared neutrals, Somar Sans), one table per sheet: a title row,
     * an optional subtitle, then the header row (frozen, with filters) and bordered, striped data rows. Columns are sized to their content.
     *
     * Text sits at the reading start (right in Arabic); numbers and the columns listed in `center` (phones, codes, dates) are centred.
     * Printing gives the table fitted to the page width.
     *
     * @param  list<array{name: string, title?: string, subtitle?: string, headings: list<string>, rows: iterable<list<scalar|null>>, numeric?: list<int>, center?: list<int>}>  $sheets
     */
    public function streamWorkbook(string $name, array $sheets, bool $rightToLeft = false): StreamedResponse
    {
        return new StreamedResponse(function () use ($sheets, $rightToLeft) {
            // Printing: landscape A4, the table fitted to the page width.
            $options = new Options(new Style(fontSize: 11, fontName: self::FONT, fontColor: '414042'),
                pageSetup: new PageSetup(PageOrientation::LANDSCAPE, PaperSize::A4, fitToHeight: 0, fitToWidth: 1));
            $prepared = [];
            foreach (array_values($sheets) as $index => $sheet) {
                $rows = [];
                foreach ($sheet['rows'] as $values) {
                    $rows[] = array_values($values);
                }
                $columns = max(1, count($sheet['headings']));
                $top = 1 + (empty($sheet['title']) ? 0 : 1) + (empty($sheet['subtitle']) ? 0 : 1) + (empty($sheet['title']) && empty($sheet['subtitle']) ? 0 : 1);
                foreach (array_filter([empty($sheet['title']) ? null : 1, empty($sheet['subtitle']) ? null : (empty($sheet['title']) ? 1 : 2)]) as $merged) {
                    $columns > 1 && $options->mergeCells(0, $merged, $columns - 1, $merged, $index);
                }
                $prepared[] = [$sheet, $rows, $columns, $top];
            }
            $writer = new Writer($options);
            $writer->openToFile('php://output');
            $border = new Border(...array_map(fn (BorderName $side) => new BorderPart($side, 'BCBEC0', BorderWidth::THIN, BorderStyle::SOLID), BorderName::cases()));
            $start = $rightToLeft ? CellAlignment::RIGHT : CellAlignment::LEFT;
            $title = new Style(fontBold: true, fontSize: 15, fontColor: 'BE1F24', fontName: self::FONT, cellAlignment: $start,
                cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true);
            $subtitle = new Style(fontSize: 10, fontColor: '6D6E71', fontName: self::FONT, cellAlignment: $start, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true);
            $head = new Style(fontBold: true, fontColor: 'FFFFFF', fontName: self::FONT, backgroundColor: 'BE1F24', border: $border,
                cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true);
            foreach ($prepared as $index => [$sheet, $rows, $columns, $top]) {
                $current = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $current->setName(self::sheetName($sheet['name'], $index))
                    ->setSheetView((new SheetView(rightToLeft: $rightToLeft))->withFreezeRow($top + 1));
                foreach (array_values($sheet['headings']) as $column => $heading) {
                    $longest = mb_strlen((string) $heading) + 4;
                    foreach ($rows as $row) {
                        $longest = max($longest, mb_strlen((string) ($row[$column] ?? '')) + 3);
                    }
                    $current->setColumnWidth(max(10, min(48, $longest)), $column + 1);
                }
                if (! empty($sheet['title'])) {
                    $writer->addRow(new Row([$this->text($sheet['title'], $title)], mb_strlen($sheet['title']) > 70 ? 42 : 28));
                }
                if (! empty($sheet['subtitle'])) {
                    $writer->addRow(new Row([$this->text($sheet['subtitle'], $subtitle)], 20));
                }
                if (! empty($sheet['title']) || ! empty($sheet['subtitle'])) {
                    $writer->addRow(new Row([Cell::fromValue('')], 8));
                }
                $writer->addRow(new Row(array_map(fn ($heading) => $this->text($heading, $head), array_values($sheet['headings'])), 30));
                $centred = array_merge($sheet['numeric'] ?? [], $sheet['center'] ?? []);
                foreach ($rows as $number => $values) {
                    $style = new Style(fontName: self::FONT, fontColor: '414042', border: $border, cellVerticalAlignment: CellVerticalAlignment::CENTER,
                        shouldWrapText: true, backgroundColor: $number % 2 === 1 ? 'F4F4F5' : null, cellAlignment: $start);
                    $middle = $style->withCellAlignment(CellAlignment::CENTER);
                    $cells = [];
                    foreach (array_pad($values, $columns, null) as $column => $value) {
                        $cells[] = $this->cell($value, in_array($column, $sheet['numeric'] ?? [], true))->withStyle(in_array($column, $centred, true) ? $middle : $style);
                    }
                    $writer->addRow(new Row($cells, 20));
                }
                $rows !== [] && $current->setAutoFilter(new AutoFilter(0, $top, $columns - 1, $top + count($rows)));
            }
            $writer->close();
        }, 200, [
            'Content-Type' => self::XLSX_TYPE,
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'.xlsx"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Excel's limits on a sheet name: 31 characters, none of \ / ? * : [ ], and unique (the index is added when one is empty). */
    private static function sheetName(string $name, int $index): string
    {
        $clean = trim(mb_substr(str_replace(['\\', '/', '?', '*', ':', '[', ']'], ' ', $name), 0, 31));

        return $clean !== '' ? $clean : 'Sheet '.($index + 1);
    }

    /** Text stays text (a worksheet never runs it as a formula); only flagged plain decimals become numbers. */
    public function cell(mixed $value, bool $numeric): Cell
    {
        if ($value === null || $value === '') {
            return Cell::fromValue('');
        }
        if ($numeric && preg_match('/\A-?\d{1,15}(\.\d{1,6})?\z/', (string) $value) && strlen(str_replace(['-', '.'], '', (string) $value)) <= 15) {
            return Cell::fromValue(str_contains((string) $value, '.') ? (float) $value : (int) $value);
        }

        return $this->text($value);
    }

    /** Always a text cell: the library would write a value that starts with "=" as a formula. */
    private function text(mixed $value, ?Style $style = null): Cell
    {
        return new StringCell((string) $value, $style);
    }
}
