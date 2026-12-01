<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;

/** Paragraphs followed by bullet points, with the live numbers already filled in. */
final readonly class Text extends Element
{
    /**
     * @param  list<string>  $paragraphs
     * @param  list<string>  $bullets
     */
    private function __construct(public array $paragraphs, public array $bullets) {}

    /** @param  array<string, string>  $numbers */
    public static function read(array $data, string $path, array $numbers): self
    {
        $data = Input::object($data, $path, ['type'], ['paragraphs', 'bullets']);
        $blocks = [];
        foreach (['paragraphs', 'bullets'] as $key) {
            $blocks[$key] = [];
            foreach (Input::list($data[$key] ?? [], $path.'.'.$key, Limits::TEXT_BLOCKS) as $i => $text) {
                $blocks[$key][] = Input::paragraph($text, $path.'.'.$key.'.'.$i, $numbers);
            }
        }
        $count = count($blocks['paragraphs']) + count($blocks['bullets']);
        if ($count === 0) {
            Input::fail($path, 'a paragraph or a bullet is needed');
        }
        if ($count > Limits::TEXT_BLOCKS) {
            Input::fail($path, 'at most '.Limits::TEXT_BLOCKS.' paragraphs and bullets allowed');
        }

        return new self($blocks['paragraphs'], $blocks['bullets']);
    }

    public function characters(): int
    {
        return array_sum(array_map(mb_strlen(...), [...$this->paragraphs, ...$this->bullets]));
    }
}
