<?php

declare(strict_types=1);

namespace App\Services\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a table as an Excel workbook (.xlsx, the default) or a CSV, chosen by the `format` query value. */
final class TableExport
{
    public const FORMATS = ['xlsx', 'csv'];

    private const XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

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
     * Several tables in one workbook, one sheet each (Excel only).
     *
     * @param  list<array{name: string, headings: list<string>, rows: iterable<list<scalar|null>>, numeric?: list<int>}>  $sheets
     */
    public function streamSheets(string $name, array $sheets, bool $rightToLeft = false): StreamedResponse
    {
        return new StreamedResponse(function () use ($sheets, $rightToLeft) {
            $writer = new Writer(new Options);
            $writer->openToFile('php://output');
            $bold = new Style(fontBold: true);
            foreach (array_values($sheets) as $index => $sheet) {
                $current = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $current->setName(mb_substr(str_replace(['\\', '/', '?', '*', ':', '[', ']'], ' ', $sheet['name']), 0, 31))
                    ->setSheetView((new SheetView(rightToLeft: $rightToLeft))->withFreezeRow(2));
                foreach (array_values($sheet['headings']) as $column => $heading) {
                    $current->setColumnWidth(max(12, min(40, mb_strlen($heading) + 6)), $column + 1);
                }
                $writer->addRow(new Row(array_map(fn ($heading) => $this->text($heading, $bold), array_values($sheet['headings']))));
                foreach ($sheet['rows'] as $values) {
                    $cells = [];
                    foreach (array_values($values) as $column => $value) {
                        $cells[] = $this->cell($value, in_array($column, $sheet['numeric'] ?? [], true));
                    }
                    $writer->addRow(new Row($cells));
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
