<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

/**
 * Strict reading of the arrays a report document is built from: unknown keys, wrong types and oversized values are refused,
 * and every string is made safe for XML (valid UTF-8, no forbidden characters) before it is stored.
 */
final class Input
{
    /** Removes broken UTF-8 and the characters XML 1.0 forbids; line ends become "\n" and tabs become spaces. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);

        return (string) preg_replace('/[^\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }

    /**
     * @param  list<string>  $required
     * @param  list<string>  $optional
     * @return array<string, mixed>
     */
    public static function object(mixed $value, string $path, array $required, array $optional = []): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            self::fail($path, 'an object (keyed array) is needed');
        }
        foreach (array_keys($value) as $key) {
            if (! in_array($key, $required, true) && ! in_array($key, $optional, true)) {
                self::fail($path, 'unknown key "'.self::clean((string) $key).'"');
            }
        }
        foreach ($required as $key) {
            if (! array_key_exists($key, $value)) {
                self::fail($path, 'missing key "'.$key.'"');
            }
        }

        return $value;
    }

    /** @return list<mixed> */
    public static function list(mixed $value, string $path, int $max, int $min = 0): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            self::fail($path, 'a list is needed');
        }
        if (count($value) < $min) {
            self::fail($path, 'at least '.$min.' item(s) needed');
        }
        if (count($value) > $max) {
            self::fail($path, 'at most '.$max.' items allowed');
        }

        return $value;
    }

    /** A required one-line string. */
    public static function line(mixed $value, string $path, int $max): string
    {
        if (! is_string($value)) {
            self::fail($path, 'a string is needed');
        }
        $text = trim(str_replace("\n", ' ', self::bounded($value, $path, $max)));
        if ($text === '') {
            self::fail($path, 'must not be empty');
        }

        return $text;
    }

    /** A one-line string that may be absent (null or empty). */
    public static function optionalLine(mixed $value, string $path, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::line($value, $path, $max);
    }

    /** A header, category or series name: a string or a whole number (a year, say); it may be empty. */
    public static function label(mixed $value, string $path, int $max = Limits::LABEL): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (! is_string($value)) {
            self::fail($path, 'a string or whole number is needed');
        }

        return trim(self::bounded($value, $path, $max));
    }

    /**
     * A required paragraph; each {{n:key}} is replaced by the document's number of that key.
     *
     * @param  array<string, string>  $numbers
     */
    public static function paragraph(mixed $value, string $path, array $numbers): string
    {
        if (! is_string($value)) {
            self::fail($path, 'a string is needed');
        }
        $text = self::bounded($value, $path, Limits::PARAGRAPH);
        $text = (string) preg_replace_callback('/\{\{\s*n:([A-Za-z0-9_.-]+)\s*\}\}/', function (array $match) use ($numbers, $path) {
            if (! array_key_exists($match[1], $numbers)) {
                self::fail($path, 'no number was given for the key "'.$match[1].'"');
            }

            return $numbers[$match[1]];
        }, $text);
        $text = trim(self::bounded($text, $path, Limits::PARAGRAPH));
        if ($text === '') {
            self::fail($path, 'must not be empty');
        }

        return $text;
    }

    /**
     * The bold spans of a text: "**word**" is bold, nothing else is markup, an unmatched "**" stays literal.
     *
     * @return list<array{0: string, 1: bool}> pieces of text with their bold flag, in order
     */
    public static function spans(string $text): array
    {
        $spans = [];
        $at = 0;
        if (preg_match_all('/\*\*(.+?)\*\*/su', $text, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($found as $match) {
                if ($match[0][1] > $at) {
                    $spans[] = [substr($text, $at, $match[0][1] - $at), false];
                }
                $spans[] = [$match[1][0], true];
                $at = $match[0][1] + strlen($match[0][0]);
            }
        }
        if ($at < strlen($text)) {
            $spans[] = [substr($text, $at), false];
        }

        return $spans;
    }

    /** The text without its bold markers. */
    public static function plain(string $text): string
    {
        return implode('', array_column(self::spans($text), 0));
    }

    /** A finite number within Excel's precision, or null for "no value". */
    public static function number(mixed $value, string $path): int|float|null
    {
        if ($value === null) {
            return null;
        }
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || abs($value) > Limits::NUMBER) {
            self::fail($path, 'a finite number (or null) is needed');
        }

        return $value;
    }

    /** A table cell or card value: text, a number or null. */
    public static function value(mixed $value, string $path): string|int|float|null
    {
        if (is_string($value)) {
            return trim(self::bounded($value, $path, Limits::LABEL));
        }
        if ($value !== null && ! is_int($value) && ! is_float($value)) {
            self::fail($path, 'a string, a number or null is needed');
        }

        return self::number($value, $path);
    }

    /** @param  list<string>  $choices */
    public static function choice(mixed $value, string $path, array $choices): string
    {
        if (! is_string($value) || ! in_array($value, $choices, true)) {
            self::fail($path, 'one of '.implode(', ', $choices).' is needed');
        }

        return $value;
    }

    public static function fail(string $path, string $problem): never
    {
        throw new InvalidReportDocument($path.': '.$problem);
    }

    private static function bounded(string $value, string $path, int $max): string
    {
        // The byte check comes first so a huge string is refused before any work is done on it.
        if (strlen($value) > $max * 4) {
            self::fail($path, 'longer than '.$max.' characters');
        }
        $text = self::clean($value);
        if (mb_strlen($text) > $max) {
            self::fail($path, 'longer than '.$max.' characters');
        }

        return $text;
    }
}
