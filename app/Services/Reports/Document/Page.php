<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

/** One page of a report: a cover, the generated contents, or a page of elements. */
abstract readonly class Page
{
    public const TYPES = ['cover', 'contents', 'page'];

    /** @param  array<string, string>  $numbers */
    public static function fromInput(mixed $data, string $path, array $numbers): self
    {
        if (! is_array($data)) {
            Input::fail($path, 'a page object is needed');
        }

        return match (Input::choice($data['type'] ?? null, $path.'.type', self::TYPES)) {
            'cover' => CoverPage::read($data, $path),
            'contents' => ContentsPage::read($data, $path),
            'page' => ContentPage::read($data, $path, $numbers),
        };
    }
}
