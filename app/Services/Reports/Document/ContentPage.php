<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

use App\Services\Reports\Document\Elements\Element;

final readonly class ContentPage extends Page
{
    /** @param  list<Element>  $elements */
    private function __construct(public string $title, public array $elements) {}

    /** @param  array<string, string>  $numbers */
    public static function read(array $data, string $path, array $numbers): self
    {
        $data = Input::object($data, $path, ['type', 'title', 'elements']);
        $elements = [];
        foreach (Input::list($data['elements'], $path.'.elements', Limits::ELEMENTS_PER_PAGE) as $i => $element) {
            $elements[] = Element::fromInput($element, $path.'.elements.'.$i, $numbers);
        }

        return new self(Input::line($data['title'], $path.'.title', Limits::TITLE), $elements);
    }
}
