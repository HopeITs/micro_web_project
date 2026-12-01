<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;

/** One block of a report page, in the order the author placed it. */
abstract readonly class Element
{
    public const TYPES = ['section', 'text', 'cards', 'table', 'chart', 'note'];

    /** @param  array<string, string>  $numbers  the document's numbers for {{n:key}} */
    public static function fromInput(mixed $data, string $path, array $numbers): self
    {
        if (! is_array($data)) {
            Input::fail($path, 'an element object is needed');
        }

        return match (Input::choice($data['type'] ?? null, $path.'.type', self::TYPES)) {
            'section' => Section::read($data, $path),
            'text' => Text::read($data, $path, $numbers),
            'cards' => Cards::read($data, $path),
            'table' => Table::read($data, $path),
            'chart' => Chart::read($data, $path),
            'note' => Note::read($data, $path, $numbers),
        };
    }

    /** Characters of text held, counted against the document's limit. */
    abstract public function characters(): int;
}
