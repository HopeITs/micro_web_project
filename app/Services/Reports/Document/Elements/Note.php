<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;

/** A short explanation printed small under or between the figures. */
final readonly class Note extends Element
{
    private function __construct(public string $text) {}

    /** @param  array<string, string>  $numbers */
    public static function read(array $data, string $path, array $numbers): self
    {
        $data = Input::object($data, $path, ['type', 'text']);

        return new self(Input::paragraph($data['text'], $path.'.text', $numbers));
    }

    public function characters(): int
    {
        return mb_strlen($this->text);
    }
}
