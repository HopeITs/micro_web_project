<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\NumberFormat;
use App\Services\Reports\Document\ReportDocument;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The numbers of a report as an Excel workbook (.xlsx): a contents sheet, then one sheet per table and per chart, in the
 * report's order. Numbers are written as numbers; text is always text and guarded against formula injection. Text, cards
 * and notes are not part of the workbook.
 */
final class ExcelWriter extends ReportWriter
{
    public function extension(): string
    {
        return 'xlsx';
    }

    public function contentType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function toString(ReportDocument $document): string
    {
        $sheets = $this->sheets($document);

        return Workbook::build(function (Writer $writer) use ($document, $sheets) {
            $this->contents($writer, $document, $sheets);
            foreach ($sheets as $sheet) {
                $writer->addNewSheetAndMakeItCurrent();
                $this->data($writer, $document, $sheet);
            }
            $writer->setCurrentSheet($writer->getSheets()[0]);
        });
    }

    /** @return list<array{name: string, page: int, title: string, element: Table|Chart}> */
    private function sheets(ReportDocument $document): array
    {
        $sheets = [];
        foreach ($document->pages as $p => $page) {
            if (! $page instanceof ContentPage) {
                continue;
            }
            foreach ($page->elements as $element) {
                if ($element instanceof Table || $element instanceof Chart) {
                    $title = $element->title ?? $page->title;
                    $sheets[] = ['name' => $this->sheetName(count($sheets) + 1, $title), 'page' => $p + 1, 'title' => $title, 'element' => $element];
                }
            }
        }

        return $sheets;
    }

    /** At most 31 characters without []:*?/\ ; the leading number keeps every name unique. */
    private function sheetName(int $number, string $title): string
    {
        $title = (string) preg_replace('/[\[\]:*?\/\\\\\n]+/u', ' ', $title);

        return rtrim(mb_substr($number.' '.trim($title), 0, 31), " '");
    }

    private function contents(Writer $writer, ReportDocument $document, array $sheets): void
    {
        $name = $document->label('sheet_contents');
        $this->prepare($writer, $document, $name, 4, [8, 34, 10, 14, 70]);
        $writer->addRow(new Row([Workbook::text($document->title, $this->titleStyle())]));
        $writer->addRow(new Row($document->subtitle === null ? [] : [Workbook::text($document->subtitle)]));
        $writer->addRow(new Row(array_map(
            fn (string $key) => Workbook::text($document->label($key), $this->headerStyle()),
            ['number', 'sheet', 'page', 'type', 'title'],
        )));
        foreach ($sheets as $i => $sheet) {
            $writer->addRow(new Row([
                Workbook::cell($i + 1),
                Workbook::text($sheet['name']),
                Workbook::cell($sheet['page']),
                Workbook::text($document->label($sheet['element'] instanceof Table ? 'table' : 'chart')),
                Workbook::text($sheet['title']),
            ]));
        }
    }

    private function data(Writer $writer, ReportDocument $document, array $sheet): void
    {
        $element = $sheet['element'];
        if ($element instanceof Table) {
            $headers = $element->headers;
            $rows = $element->rows;
            $total = $element->total;
            $formats = $element->formats;
            $widths = array_map(fn (float $share) => max(12, min(50, (int) round($share * 18 * count($headers)))), $element->columnShares());
        } else {
            $headers = [$element->categoryLabel ?? $document->label('category'), ...array_column($element->series, 'name')];
            $rows = array_map(
                fn (string $category, int $i) => [$category, ...array_map(fn ($series) => $series->values[$i], $element->series)],
                $element->categories,
                array_keys($element->categories),
            );
            $total = null;
            $formats = [NumberFormat::Auto, ...array_fill(0, count($element->series), $element->format)];
            $widths = [34, ...array_fill(0, count($element->series), 18)];
        }

        $this->prepare($writer, $document, $sheet['name'], 3, $widths);
        $writer->addRow(new Row([Workbook::text($sheet['title'], $this->titleStyle())]));
        $writer->addRow(new Row(array_map(fn (string $header) => Workbook::text($header, $this->headerStyle()), $headers)));
        foreach ($rows as $row) {
            $writer->addRow($this->row($row, $formats));
        }
        if ($total !== null) {
            $writer->addRow($this->row($total, $formats, true));
        }
    }

    /**
     * @param  list<string|int|float|null>  $values
     * @param  list<NumberFormat>  $formats
     */
    private function row(array $values, array $formats, bool $total = false): Row
    {
        $cells = [];
        foreach ($values as $column => $value) {
            // openspout keeps one style object per cell, so each cell gets its own.
            $style = new Style;
            if ($total) {
                $style->setFontBold()->setBackgroundColor($this->colour(Brand::TOTAL));
            }
            if ((is_int($value) || is_float($value)) && $formats[$column] !== NumberFormat::Auto) {
                $style->setFormat($formats[$column]->code());
            }
            $cells[] = Workbook::cell($value, $style);
        }

        return new Row($cells);
    }

    /** @param  list<int>  $widths */
    private function prepare(Writer $writer, ReportDocument $document, string $name, int $freeze, array $widths): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName($name)->setSheetView((new SheetView)->setRightToLeft($document->isRtl())->setFreezeRow($freeze));
        foreach ($widths as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
    }

    private function titleStyle(): Style
    {
        return (new Style)->setFontBold()->setFontSize(14)->setFontColor($this->colour(Brand::RED));
    }

    private function headerStyle(): Style
    {
        return (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor($this->colour(Brand::RED));
    }

    private function colour(string $hex): string
    {
        return Color::rgb(...array_map(hexdec(...), str_split($hex, 2)));
    }
}
