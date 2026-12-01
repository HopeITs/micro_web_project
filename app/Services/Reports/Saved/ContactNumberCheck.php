<?php

namespace App\Services\Reports\Saved;

/**
 * Finds a Syrian national number (11 digits) or a mobile number in text typed by a report's author (rule 2 of the approved `reports`
 * table). Arabic-Indic, Persian and full-width digits count, and so do digits split by spaces, dashes or dots. Ordinary figures
 * pass: dates, year ranges, decimals and amounts grouped in thousands (1,250,000,000 or 12 500 000 000). An 11-digit figure written
 * without separators cannot be told from a national number and is refused.
 */
final class ContactNumberCheck
{
    private const YEAR = '(?:19|20)\d\d';

    public static function found(string $text): bool
    {
        $text = self::normalize($text);

        // Dates and year ranges first: "09/12/2024" is not the start of a mobile number.
        $text = self::mask($text, '/(?<!\d)'.self::YEAR.'[\-\/.]\d{1,2}[\-\/.]\d{1,2}(?!\d)/');
        $text = self::mask($text, '/(?<!\d)\d{1,2}[\-\/.]\d{1,2}[\-\/.]'.self::YEAR.'(?!\d)/');
        $text = self::mask($text, '/(?<!\d)'.self::YEAR.' *- *'.self::YEAR.'(?!\d)/');

        // International forms (+963 9.., 00963 9.., 963 9..), before the thousands rule could read them as an amount.
        if (preg_match('/(?:\+|(?<!\d)00)[ \-.()]*963[ \-.()\/]*(?:0[ \-.()\/]*)?9(?:[ \-.()\/]*\d){8}(?!\d)/', $text) === 1
            || preg_match('/(?<![\d,.])(?<!\d[ \-])963[ \-]*9(?:[ \-]*\d){8}(?![\d,])/', $text) === 1) {
            return true;
        }

        // Amounts grouped in thousands with one separator throughout. An amount never starts with 0, so a run that does (the rest
        // of "0933 123 456" looks like one) is skipped whole.
        $text = self::mask($text, '/(?<!\d)0\d*(?:[ \-()\/]+\d+)*(*SKIP)(*FAIL)|(?<![\d,.\'])[1-9]\d{0,2}([ ,.\'])\d{3}(?:\1\d{3})*(?:\.\d{1,2})?(?!\d)/');

        // The local mobile: 09 and eight more digits, however they are spaced.
        if (preg_match('/(?<!\d)0[ \-()\/]*9(?:[ \-.,()\/]*\d){8}(?!\d)/', $text) === 1) {
            return true;
        }

        // A number with a single dot is a decimal.
        $text = self::mask($text, '/(?<![\d.])\d+\.\d+(?!\.?\d)/');

        preg_match_all('/\d+(?:(?: *- *| +|\.)\d+)*/', $text, $chains);
        foreach ($chains[0] as $chain) {
            if (self::holdsNationalNumber(preg_split('/\D+/', $chain, -1, PREG_SPLIT_NO_EMPTY) ?: [])) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $groups  the digit groups of one run of numbers */
    private static function holdsNationalNumber(array $groups): bool
    {
        foreach ($groups as $i => $group) {
            if (strlen($group) === 11) {
                return true;
            }
            // A split number that starts with 0 (governorates 01-09), even with other figures around it.
            if ($group[0] === '0') {
                $length = 0;
                for ($j = $i; $j < count($groups) && $length < 11; $j++) {
                    $length += strlen($groups[$j]);
                }
                if ($length === 11) {
                    return true;
                }
            }
        }
        // A year before or after a figure ("2024 1500000") is not part of it.
        $year = '/\A'.self::YEAR.'\z/';
        while ($groups !== [] && preg_match($year, $groups[0]) === 1) {
            array_shift($groups);
        }
        while ($groups !== [] && preg_match($year, $groups[count($groups) - 1]) === 1) {
            array_pop($groups);
        }

        return strlen(implode('', $groups)) === 11;
    }

    /** Western digits, one kind of space and dash, no invisible direction marks (they could split a number out of sight). */
    private static function normalize(string $text): string
    {
        $map = ['٫' => '.', '٬' => ',', '،' => ', ', 'ـ' => '-', '_' => '-', '＋' => '+'];
        foreach (['٠١٢٣٤٥٦٧٨٩', '۰۱۲۳۴۵۶۷۸۹', '０１２３４５６７８９'] as $digits) {
            foreach (mb_str_split($digits) as $value => $digit) {
                $map[$digit] = (string) $value;
            }
        }
        $text = strtr($text, $map);
        $text = preg_replace('/[\p{Cf}\p{Mn}]/u', '', $text) ?? $text;
        $text = preg_replace('/[\p{Zs}\t]/u', ' ', $text) ?? $text;

        return preg_replace('/[\p{Pd}\x{2212}]/u', '-', $text) ?? $text;
    }

    /** Replaces the matches with a mark that no number runs across. */
    private static function mask(string $text, string $pattern): string
    {
        return preg_replace($pattern, '|', $text) ?? $text;
    }
}
