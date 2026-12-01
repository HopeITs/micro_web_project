<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\NumberFormat;

/** One number card: a large value and what it counts. */
final readonly class Card
{
    private function __construct(public string|int|float $value, public string $label, public NumberFormat $format) {}

    public static function read(mixed $data, string $path): self
    {
        $data = Input::object($data, $path, ['value', 'label'], ['format']);
        $value = Input::value($data['value'], $path.'.value');
        if ($value === null || $value === '') {
            Input::fail($path.'.value', 'a value is needed');
        }

        return new self($value, Input::line($data['label'], $path.'.label', Limits::LABEL),
            NumberFormat::fromInput($data['format'] ?? null, $path.'.format'));
    }

    public function display(): string
    {
        return $this->format->text($this->value);
    }
}
