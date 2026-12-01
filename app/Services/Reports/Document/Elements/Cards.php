<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Elements;

use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;

final readonly class Cards extends Element
{
    /** @param  list<Card>  $cards */
    private function __construct(public array $cards) {}

    public static function read(array $data, string $path): self
    {
        $data = Input::object($data, $path, ['type', 'cards']);
        $cards = [];
        foreach (Input::list($data['cards'], $path.'.cards', Limits::CARDS, 1) as $i => $card) {
            $cards[] = Card::read($card, $path.'.cards.'.$i);
        }

        return new self($cards);
    }

    public function characters(): int
    {
        return array_sum(array_map(fn (Card $card) => mb_strlen($card->display().$card->label), $this->cards));
    }
}
