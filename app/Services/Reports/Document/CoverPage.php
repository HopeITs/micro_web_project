<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

final readonly class CoverPage extends Page
{
    private function __construct(public string $title, public ?string $subtitle) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type', 'title'], ['subtitle']);

        return new self(
            Input::line($data['title'], $path.'.title', Limits::TITLE),
            Input::optionalLine($data['subtitle'] ?? null, $path.'.subtitle', Limits::TITLE),
        );
    }
}
