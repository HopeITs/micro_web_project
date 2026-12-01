<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\NumberFormat;

/** A column ("bar"), horizontal bar ("hbar") or pie chart. */
final readonly class Chart extends Element
{
    public const KINDS = ['bar', 'hbar', 'pie'];

    /**
     * @param  list<string>  $categories
     * @param  list<Series>  $series
     */
    private function __construct(
        public string $kind,
        public ?string $title,
        public ?string $categoryLabel,
        public array $categories,
        public array $series,
        public NumberFormat $format,
    ) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type', 'kind', 'categories', 'series'], ['title', 'category_label', 'format']);
        $kind = Input::choice($data['kind'], $path.'.kind', self::KINDS);
        $max = $kind === 'pie' ? Limits::PIE_CATEGORIES : Limits::CATEGORIES;
        $categories = [];
        foreach (Input::list($data['categories'], $path.'.categories', $max, 1) as $i => $category) {
            $categories[] = Input::label($category, $path.'.categories.'.$i);
        }
        $series = [];
        foreach (Input::list($data['series'], $path.'.series', $kind === 'pie' ? 1 : Limits::SERIES, 1) as $i => $one) {
            $series[] = Series::read($one, $path.'.series.'.$i, count($categories));
        }
        if ($kind === 'pie' && array_filter($series[0]->values, fn ($value) => $value !== null && $value < 0) !== []) {
            Input::fail($path.'.series.0.values', 'a pie chart cannot show negative values');
        }

        return new self(
            $kind,
            Input::optionalLine($data['title'] ?? null, $path.'.title', Limits::TITLE),
            Input::optionalLine($data['category_label'] ?? null, $path.'.category_label', Limits::LABEL),
            $categories,
            $series,
            NumberFormat::fromInput($data['format'] ?? null, $path.'.format'),
        );
    }

    public function cellCount(): int
    {
        return (count($this->categories) + 1) * (count($this->series) + 1);
    }

    public function characters(): int
    {
        return mb_strlen($this->title.$this->categoryLabel.implode('', $this->categories))
            + array_sum(array_map(fn (Series $series) => mb_strlen($series->name), $this->series));
    }
}
