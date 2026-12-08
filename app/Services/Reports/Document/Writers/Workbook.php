<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use Closure;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/** The small amount of openspout set-up shared by the Excel report and the workbooks embedded in charts. */
final class Workbook
{
    /** @param  Closure(Writer): void  $fill */
    public static function build(Closure $fill): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($path === false) {
            throw new RuntimeException('The workbook could not be created.');
        }
        try {
            $writer = new Writer(new Options(FALLBACK_STYLE: self::style()));
            $writer->openToFile($path);
            $fill($writer);
            $writer->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** The base of every style: a cell with a style of its own does not take the fallback style's font. */
    public static function style(): Style
    {
        return new Style(fontSize: 11, fontName: Brand::FONT);
    }

    /** A text cell is always written as text (never as a formula) and guarded against formula injection. */
    public static function text(string $text, ?Style $style = null): Cell
    {
        return new StringCell(SpreadsheetText::guard($text), $style);
    }

    /** Numbers stay numbers; anything else is guarded text. */
    public static function cell(string|int|float|null $value, ?Style $style = null): Cell
    {
        return is_string($value) ? self::text($value, $style) : Cell::fromValue($value, $style);
    }
}
