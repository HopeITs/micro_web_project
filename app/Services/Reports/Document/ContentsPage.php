<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

/** The list of sections; the writers generate its lines and page numbers. */
final readonly class ContentsPage extends Page
{
    private function __construct(public ?string $title) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type'], ['title']);

        return new self(Input::optionalLine($data['title'] ?? null, $path.'.title', Limits::TITLE));
    }
}
