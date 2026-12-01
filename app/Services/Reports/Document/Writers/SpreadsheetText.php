<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

/**
 * Defuses text that a spreadsheet could run as a formula (for instance after the sheet is saved as CSV), with the same rule
 * as the site's CSV export: a leading apostrophe. A plain signed number and a lone dash are left as they are.
 */
final class SpreadsheetText
{
    public static function guard(string $text): string
    {
        if (preg_match('/\A[\n\t\r]|\A\s*[=+\-@＝＋－＠]/u', $text) !== 1
            || preg_match('/\A[+-]?\d+(\.\d+)?%?\z/', $text) === 1
            || $text === '-' || $text === '+') {
            return $text;
        }

        return "'".$text;
    }
}
