<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;

/**
 * Either paragraphs followed by bullet points, or ordered blocks (paragraph, sub-heading, bullet), with the live numbers
 * already filled in. "**word**" in a paragraph or bullet marks bold.
 */
final readonly class Text extends Element
{
    public const KINDS = ['p', 'h', 'li'];

    /**
     * @param  list<string>  $paragraphs
     * @param  list<string>  $bullets
     * @param  list<array{kind: string, text: string}>  $blocks
     */
    private function __construct(public array $paragraphs, public array $bullets, public array $blocks = []) {}

    /** @param  array<string, string>  $numbers */
    public static function read(array $data, string $path, array $numbers): self
    {
        $data = Input::object($data, $path, ['type'], ['paragraphs', 'bullets', 'blocks']);
        if (array_key_exists('blocks', $data)) {
            return self::readBlocks($data, $path, $numbers);
        }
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

    /** @param  array<string, string>  $numbers */
    private static function readBlocks(array $data, string $path, array $numbers): self
    {
        foreach (['paragraphs', 'bullets'] as $key) {
            if (($data[$key] ?? []) !== []) {
                Input::fail($path, '"blocks" cannot be combined with "'.$key.'"');
            }
        }
        $blocks = [];
        foreach (Input::list($data['blocks'], $path.'.blocks', Limits::TEXT_BLOCKS, 1) as $i => $block) {
            $at = $path.'.blocks.'.$i;
            $block = Input::object($block, $at, ['kind', 'text']);
            $kind = Input::choice($block['kind'], $at.'.kind', self::KINDS);
            $blocks[] = ['kind' => $kind, 'text' => Input::paragraph($block['text'], $at.'.text', $numbers)];
        }

        return new self([], [], $blocks);
    }

    /**
     * Every block in reading order: the blocks as written, or the old paragraphs followed by the old bullets.
     *
     * @return list<array{kind: string, text: string}>
     */
    public function ordered(): array
    {
        if ($this->blocks !== []) {
            return $this->blocks;
        }

        return [
            ...array_map(fn (string $text) => ['kind' => 'p', 'text' => $text], $this->paragraphs),
            ...array_map(fn (string $text) => ['kind' => 'li', 'text' => $text], $this->bullets),
        ];
    }

    public function characters(): int
    {
        return array_sum(array_map(mb_strlen(...), [...$this->paragraphs, ...$this->bullets, ...array_column($this->blocks, 'text')]));
    }
}
