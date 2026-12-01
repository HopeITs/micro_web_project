<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Series;
use App\Services\Reports\Document\ReportDocument;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A native, editable Office chart: the DrawingML chart part with its cached values, and the embedded workbook those values
 * come from, so "Edit data" opens them in Excel. The same two parts serve PowerPoint and Word.
 */
final class NativeChart
{
    private const SHEET = 'Sheet1';

    /**
     * Adds chart number $number below $root ("ppt" or "word") and returns the chart part's name, for the page to relate to.
     */
    public static function add(OfficePackage $package, string $root, int $number, Chart $chart, ReportDocument $document): string
    {
        $part = $root.'/charts/chart'.$number.'.xml';
        $workbook = $root.'/embeddings/Microsoft_Excel_Worksheet'.$number.'.xlsx';
        $package->addDefault('xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $package->add($workbook, self::workbook($chart, $document));
        // The id is the chart part's first relationship, which relate() below hands out as rId1.
        $package->add($part, self::xml($chart, $document, 'rId1'), 'drawingml.chart+xml');
        $package->relate($part, 'package', $workbook);

        return $part;
    }

    /** Column A holds the categories, one further column per series; row 1 holds the series names. */
    private static function workbook(Chart $chart, ReportDocument $document): string
    {
        return Workbook::build(function (Writer $writer) use ($chart, $document) {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(self::SHEET)->setSheetView((new SheetView)->setRightToLeft($document->isRtl()));
            $sheet->setColumnWidth(30, 1);
            $header = [Workbook::text($chart->categoryLabel ?? $document->label('category'))];
            foreach ($chart->series as $series) {
                $header[] = Workbook::text($series->name);
            }
            $writer->addRow(new Row($header));
            foreach ($chart->categories as $i => $category) {
                $row = [Workbook::text($category)];
                foreach ($chart->series as $series) {
                    $row[] = Workbook::cell($series->values[$i]);
                }
                $writer->addRow(new Row($row));
            }
        });
    }

    private static function xml(Chart $chart, ReportDocument $document, string $workbookId): string
    {
        $rtl = $document->isRtl();
        $pie = $chart->kind === 'pie';
        $horizontal = $chart->kind === 'hbar';

        $series = '';
        foreach ($chart->series as $i => $one) {
            $series .= self::series($chart, $one, $i, $rtl);
        }

        if ($pie) {
            $plot = '<c:pieChart><c:varyColors val="1"/>'.$series.'<c:firstSliceAng val="0"/></c:pieChart>';
        } else {
            $negative = false;
            foreach ($chart->series as $one) {
                foreach ($one->values as $value) {
                    $negative = $negative || ($value !== null && $value < 0);
                }
            }
            $plot = '<c:barChart><c:barDir val="'.($horizontal ? 'bar' : 'col').'"/><c:grouping val="clustered"/><c:varyColors val="0"/>'.$series
                .'<c:gapWidth val="60"/><c:axId val="50010001"/><c:axId val="50010002"/></c:barChart>'
                // Categories read from the right in Arabic; horizontal bars list them from the top in both languages.
                .'<c:catAx><c:axId val="50010001"/><c:scaling><c:orientation val="'.($horizontal || $rtl ? 'maxMin' : 'minMax').'"/></c:scaling>'
                .'<c:delete val="0"/><c:axPos val="'.($horizontal ? ($rtl ? 'r' : 'l') : 'b').'"/><c:numFmt formatCode="General" sourceLinked="0"/>'
                .'<c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="'.($negative ? 'low' : 'nextTo').'"/>'
                .'<c:spPr><a:ln w="9525"><a:solidFill><a:srgbClr val="'.Brand::GREY.'"/></a:solidFill></a:ln></c:spPr>'.self::textProperties($rtl, 1100)
                .'<c:crossAx val="50010002"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/><c:noMultiLvlLbl val="0"/></c:catAx>'
                // Horizontal bars grow from the right in Arabic.
                .'<c:valAx><c:axId val="50010002"/><c:scaling><c:orientation val="'.($horizontal && $rtl ? 'maxMin' : 'minMax').'"/></c:scaling>'
                .'<c:delete val="0"/><c:axPos val="'.($horizontal ? 'b' : ($rtl ? 'r' : 'l')).'"/>'
                .'<c:majorGridlines><c:spPr><a:ln w="6350"><a:solidFill><a:srgbClr val="'.Brand::LINE.'"/></a:solidFill></a:ln></c:spPr></c:majorGridlines>'
                .'<c:numFmt formatCode="'.Xml::esc($chart->format->code()).'" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/>'
                .'<c:spPr><a:ln><a:noFill/></a:ln></c:spPr>'.self::textProperties($rtl, 1000)
                // With the categories listed from the top, the value axis crosses at the last one to stay at the bottom.
                .'<c:crossAx val="50010001"/><c:crosses val="'.($horizontal ? 'max' : 'autoZero').'"/><c:crossBetween val="between"/></c:valAx>';
        }

        $title = $chart->title === null
            ? '<c:autoTitleDeleted val="1"/>'
            : '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr rtl="'.(int) $rtl.'">'.self::runProperties('defRPr', $rtl, 1400, true).'</a:pPr>'
                .'<a:r>'.self::runProperties('rPr', $rtl, 1400, true).'<a:t>'.Xml::esc($chart->title).'</a:t></a:r></a:p></c:rich></c:tx><c:overlay val="0"/></c:title><c:autoTitleDeleted val="0"/>';
        $legend = $pie || count($chart->series) > 1
            ? '<c:legend><c:legendPos val="'.($pie ? ($rtl ? 'l' : 'r') : 'b').'"/><c:overlay val="0"/>'.self::textProperties($rtl, 1100).'</c:legend>'
            : '';

        return Xml::DECLARATION.'<c:chartSpace xmlns:c="'.Xml::NS_C.'" xmlns:a="'.Xml::NS_A.'" xmlns:r="'.Xml::NS_R.'">'
            .'<c:date1904 val="0"/><c:lang val="'.($rtl ? 'ar-SA' : 'en-US').'"/><c:roundedCorners val="0"/>'
            .'<c:chart>'.$title.'<c:plotArea><c:layout/>'.$plot.'</c:plotArea>'.$legend.'<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart>'
            .'<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>'.self::textProperties($rtl, 1100)
            .'<c:externalData r:id="'.$workbookId.'"><c:autoUpdate val="0"/></c:externalData></c:chartSpace>';
    }

    private static function series(Chart $chart, Series $series, int $index, bool $rtl): string
    {
        $column = self::column($index + 1);
        $last = count($chart->categories) + 1;
        $pie = $chart->kind === 'pie';
        $fill = fn (int $i) => '<a:solidFill><a:srgbClr val="'.Brand::PALETTE[$i % count(Brand::PALETTE)].'"/></a:solidFill>';

        $xml = '<c:ser><c:idx val="'.$index.'"/><c:order val="'.$index.'"/>'
            .'<c:tx><c:strRef><c:f>'.self::SHEET.'!$'.$column.'$1</c:f><c:strCache><c:ptCount val="1"/><c:pt idx="0"><c:v>'.Xml::esc(SpreadsheetText::guard($series->name)).'</c:v></c:pt></c:strCache></c:strRef></c:tx>';
        $xml .= '<c:spPr>'.$fill($index).'</c:spPr>';
        if ($pie) {
            foreach (array_keys($chart->categories) as $i) {
                $xml .= '<c:dPt><c:idx val="'.$i.'"/><c:bubble3D val="0"/><c:spPr>'.$fill($i).'<a:ln w="12700"><a:solidFill><a:srgbClr val="'.Brand::WHITE.'"/></a:solidFill></a:ln></c:spPr></c:dPt>';
            }
        } else {
            $xml .= '<c:invertIfNegative val="0"/>';
        }

        // Figures are printed on the marks while there is room to read them.
        $labelled = $pie || count($chart->categories) * count($chart->series) <= 36;
        if ($labelled) {
            $xml .= '<c:dLbls>'.($pie ? '' : '<c:numFmt formatCode="'.Xml::esc($chart->format->code()).'" sourceLinked="0"/>')
                .'<c:spPr>'.($pie ? '<a:solidFill><a:srgbClr val="'.Brand::WHITE.'"/></a:solidFill>' : '<a:noFill/>').'<a:ln><a:noFill/></a:ln></c:spPr>'
                .self::textProperties($rtl, 1000)
                .'<c:dLblPos val="'.($pie ? 'bestFit' : 'outEnd').'"/><c:showLegendKey val="0"/><c:showVal val="'.($pie ? 0 : 1).'"/><c:showCatName val="0"/>'
                .'<c:showSerName val="0"/><c:showPercent val="'.($pie ? 1 : 0).'"/><c:showBubbleSize val="0"/></c:dLbls>';
        }

        $categories = '';
        foreach ($chart->categories as $i => $category) {
            $categories .= '<c:pt idx="'.$i.'"><c:v>'.Xml::esc(SpreadsheetText::guard($category)).'</c:v></c:pt>';
        }
        $values = '';
        foreach ($series->values as $i => $value) {
            if ($value !== null) {
                $values .= '<c:pt idx="'.$i.'"><c:v>'.$value.'</c:v></c:pt>';
            }
        }
        $count = '<c:ptCount val="'.count($chart->categories).'"/>';

        return $xml.'<c:cat><c:strRef><c:f>'.self::SHEET.'!$A$2:$A$'.$last.'</c:f><c:strCache>'.$count.$categories.'</c:strCache></c:strRef></c:cat>'
            .'<c:val><c:numRef><c:f>'.self::SHEET.'!$'.$column.'$2:$'.$column.'$'.$last.'</c:f><c:numCache><c:formatCode>'.Xml::esc($chart->format->code()).'</c:formatCode>'
            .$count.$values.'</c:numCache></c:numRef></c:val></c:ser>';
    }

    private static function textProperties(bool $rtl, int $size): string
    {
        return '<c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr rtl="'.(int) $rtl.'">'.self::runProperties('defRPr', $rtl, $size, false)
            .'</a:pPr><a:endParaRPr lang="'.($rtl ? 'ar-SA' : 'en-US').'"/></a:p></c:txPr>';
    }

    private static function runProperties(string $tag, bool $rtl, int $size, bool $bold): string
    {
        $font = ' typeface="'.Brand::FONT.'" pitchFamily="34" charset="0"/>';

        return '<a:'.$tag.($tag === 'rPr' ? ' lang="'.($rtl ? 'ar-SA' : 'en-US').'"' : '').' sz="'.$size.'" b="'.(int) $bold.'">'
            .'<a:solidFill><a:srgbClr val="'.Brand::INK.'"/></a:solidFill><a:latin'.$font.'<a:cs'.$font.'</a:'.$tag.'>';
    }

    /** Spreadsheet column letters for a zero-based index (never beyond Z here: Limits::SERIES). */
    private static function column(int $index): string
    {
        return chr(ord('A') + $index);
    }
}
