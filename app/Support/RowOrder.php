<?php

declare(strict_types=1);

namespace App\Support;

/** X17.3.2: the order of a list whose rows are put together in PHP (the queues, the tranches, the waivers), the same on the screen and in its Excel file. */
final class RowOrder
{
    /**
     * @param  array<int, array|object>  $rows
     * @param  string  $sort  a key of $columns, with "-" before it for descending; anything else keeps the rows as they are
     * @param  array<string, list<string>>  $columns  column => the fields it is ordered by, one after the other; a row without the last one goes to the end
     */
    public static function apply(array $rows, string $sort, array $columns): array
    {
        $fields = $columns[ltrim($sort, '-')] ?? null;
        if ($fields === null) {
            return $rows;
        }
        $way = str_starts_with($sort, '-') ? -1 : 1;
        $empty = fn ($row) => in_array(data_get($row, $fields[count($fields) - 1]), [null, ''], true);
        usort($rows, function ($a, $b) use ($fields, $way, $empty) {
            if ($empty($a) || $empty($b)) {
                return $empty($a) <=> $empty($b);
            }
            foreach ($fields as $field) {
                [$x, $y] = [data_get($a, $field), data_get($b, $field)];
                $order = is_numeric($x) && is_numeric($y) ? $x <=> $y : strnatcasecmp((string) $x, (string) $y);
                if ($order !== 0) {
                    return $order * $way;
                }
            }

            return 0;
        });

        return $rows;
    }
}
