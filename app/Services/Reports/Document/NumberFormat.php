<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

/**
 * How a computed number is shown. Digits are Western in both languages. A percentage is given as the figure to show
 * (45.2 means 45.2%). "auto" groups thousands only from five digits, so a year stays 2026.
 */
enum NumberFormat: string
{
    case Auto = 'auto';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Percent = 'percent';

    public static function fromInput(mixed $value, string $path): self
    {
        return self::from(Input::choice($value ?? 'auto', $path, array_column(self::cases(), 'value')));
    }

    /** The value as it is printed in a slide or a Word page. Text passes through unchanged. */
    public function text(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }

        return match ($this) {
            self::Integer => number_format((float) $value, 0),
            self::Decimal => number_format((float) $value, 2),
            self::Percent => number_format((float) $value, 1).'%',
            self::Auto => is_int($value) || floor($value) === $value
                ? number_format((float) $value, 0, '.', abs($value) >= 10000 ? ',' : '')
                : rtrim(rtrim(number_format($value, 2, '.', abs($value) >= 10000 ? ',' : ''), '0'), '.'),
        };
    }

    /** The Excel format code with the same appearance, for cells and chart labels. */
    public function code(): string
    {
        return match ($this) {
            self::Auto => 'General',
            self::Integer => '#,##0',
            self::Decimal => '#,##0.00',
            self::Percent => '0.0"%"',
        };
    }
}
