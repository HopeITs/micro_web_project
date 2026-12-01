<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\NumberFormat;

/** Headers, rows and an optional total row. Columns are listed in reading order: the first one is on the right in Arabic. */
final readonly class Table extends Element
{
    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string|int|float|null>|null  $total
     * @param  list<NumberFormat>  $formats  one per column
     */
    private function __construct(
        public ?string $title,
        public array $headers,
        public array $rows,
        public ?array $total,
        public array $formats,
    ) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type', 'headers', 'rows'], ['title', 'total', 'formats']);
        $headers = [];
        foreach (Input::list($data['headers'], $path.'.headers', Limits::TABLE_COLUMNS, 1) as $i => $header) {
            $headers[] = Input::label($header, $path.'.headers.'.$i);
        }
        $columns = count($headers);
        $row = function (mixed $cells, string $path) use ($columns): array {
            $cells = Input::list($cells, $path, Limits::TABLE_COLUMNS);
            if (count($cells) !== $columns) {
                Input::fail($path, $columns.' cells are needed, one per header');
            }

            return array_map(fn ($cell, $i) => Input::value($cell, $path.'.'.$i), $cells, array_keys($cells));
        };
        $rows = [];
        foreach (Input::list($data['rows'], $path.'.rows', Limits::TABLE_ROWS) as $i => $cells) {
            $rows[] = $row($cells, $path.'.rows.'.$i);
        }
        $formats = Input::list($data['formats'] ?? array_fill(0, $columns, 'auto'), $path.'.formats', Limits::TABLE_COLUMNS);
        if (count($formats) !== $columns) {
            Input::fail($path.'.formats', $columns.' formats are needed, one per header');
        }

        return new self(
            Input::optionalLine($data['title'] ?? null, $path.'.title', Limits::TITLE),
            $headers,
            $rows,
            isset($data['total']) ? $row($data['total'], $path.'.total') : null,
            array_map(fn ($format, $i) => NumberFormat::fromInput($format, $path.'.formats.'.$i), $formats, array_keys($formats)),
        );
    }

    /** The printed text of a cell. */
    public function display(string|int|float|null $value, int $column): string
    {
        return $this->formats[$column]->text($value);
    }

    /**
     * The share of the table width each column takes (they add up to 1), following the longest text of the column.
     *
     * @return list<float>
     */
    public function columnShares(): array
    {
        $weights = [];
        foreach ($this->headers as $column => $header) {
            // The header may wrap, so it counts for less than the data.
            $longest = max(6, (int) ceil(mb_strlen($header) * 0.7));
            foreach ([...$this->rows, $this->total ?? []] as $row) {
                if (array_key_exists($column, $row)) {
                    $longest = max($longest, mb_strlen($this->display($row[$column], $column)));
                }
            }
            $weights[] = min(36, $longest + 2);
        }
        $sum = array_sum($weights);

        return array_map(fn (int $weight) => $weight / $sum, $weights);
    }

    public function cellCount(): int
    {
        return count($this->headers) * (count($this->rows) + ($this->total === null ? 1 : 2));
    }

    public function characters(): int
    {
        $count = mb_strlen((string) $this->title);
        foreach ([$this->headers, ...$this->rows, $this->total ?? []] as $row) {
            foreach ($row as $cell) {
                $count += mb_strlen((string) $cell);
            }
        }

        return $count;
    }
}
