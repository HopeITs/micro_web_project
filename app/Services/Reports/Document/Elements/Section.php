<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;

/** A section title; the contents page is generated from these. */
final readonly class Section extends Element
{
    private function __construct(public string $title) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type', 'title']);

        return new self(Input::line($data['title'], $path.'.title', Limits::TITLE));
    }

    public function characters(): int
    {
        return mb_strlen($this->title);
    }
}
