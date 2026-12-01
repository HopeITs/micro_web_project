<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;

/** One named set of values, one value (or null for a gap) per chart category. */
final readonly class Series
{
    /** @param  list<int|float|null>  $values */
    private function __construct(public string $name, public array $values) {}

    public static function read(mixed $data, string $path, int $points): self
    {
        $data = Input::object($data, $path, ['name', 'values']);
        $values = Input::list($data['values'], $path.'.values', $points);
        if (count($values) !== $points) {
            Input::fail($path.'.values', $points.' values are needed, one per category');
        }

        return new self(
            Input::label($data['name'], $path.'.name'),
            array_map(fn ($value, $i) => Input::number($value, $path.'.values.'.$i), $values, array_keys($values)),
        );
    }
}
