<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use App\Services\Desk\DeskArrangement;
use App\Services\Desk\DeskFacts;
use App\Services\Desk\DeskSummary;
use App\Services\FollowUp\FollowPath;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * "My desk" (UX F4, X3; X6.2; X11): the home page of one account. The actions and the alert stay on top; below them the account's
 * own arrangement of cards (DeskArrangement). Only shown cards are worked out. The saved views and reports load right after the
 * first paint (`wire:init`), so a slow report never holds the page.
 */
class MyDesk extends Component
{
    public bool $cardsLoaded = false;

    public bool $editing = false;

    /**
     * X13.1: the "my files" card shows the team's files (every file of the cities the account manages) or the account's own.
     * Null = not chosen: a manager sees the team's files first (owner, 15 Dec 2026), a volunteer their own.
     */
    public ?bool $allFiles = null;

    public function loadCards(): void
    {
        $this->cardsLoaded = true;
    }

    public function showAllFiles(bool $all): void
    {
        $this->allFiles = $all;
    }

    public function edit(bool $editing = true): void
    {
        $this->editing = $editing;
    }

    public function reorder(array $keys, DeskArrangement $arrangement): void
    {
        $arrangement->reorder($this->account(), $keys);
    }

    public function move(string $key, int $step, DeskArrangement $arrangement): void
    {
        $arrangement->move($this->account(), $key, $step);
    }

    public function hide(string $key, DeskArrangement $arrangement): void
    {
        $arrangement->setHidden($this->account(), $key, true);
    }

    public function show(string $key, DeskArrangement $arrangement): void
    {
        $arrangement->setHidden($this->account(), $key, false);
    }

    public function preset(string $name, DeskArrangement $arrangement): void
    {
        $arrangement->preset($this->account(), $name);
    }

    public function resetLayout(DeskArrangement $arrangement): void
    {
        $arrangement->reset($this->account());
    }

    public function render(DeskSummary $desk, DeskArrangement $arrangement, DeskFacts $facts): View
    {
        $account = $this->account();
        $layout = $arrangement->layout($account);
        $keys = fn (bool $hidden) => array_column(array_filter($layout, fn ($item) => $item['hidden'] === $hidden), 'key');
        $shown = $keys(false);
        $ids = fn (string $kind) => array_values(array_map(fn ($key) => (int) substr($key, strlen($kind) + 1), array_filter($shown, fn ($key) => str_starts_with($key, $kind.':'))));
        $hidden = $keys(true);

        // Names of the saved items and followed projects, for the cards still loading and the "add" strip.
        $saved = $desk->savedItems($account)->keyBy('id');
        $followed = $facts->followed(array_values(array_unique([...$ids('project'), ...array_map(
            fn ($key) => (int) substr($key, 8), array_filter($hidden, fn ($key) => str_starts_with($key, 'project:')),
        )])));

        return view('livewire.my-desk', [
            'board' => $desk->board($account),
            'actions' => array_slice($desk->quickActions($account), 0, DeskSummary::HOME_ACTIONS),
            'shown' => $shown,
            'hidden' => $hidden,
            'overview' => in_array('facts', $shown, true) ? $facts->overview() : null,
            'cities' => in_array('cities', $shown, true) ? $facts->cities() : null,
            'states' => in_array('states', $shown, true) ? $facts->stateChanges() : null,
            'recent' => in_array('recent', $shown, true) ? $facts->recent() : null,
            'files' => in_array('files', $shown, true) ? app(FollowPath::class)->files($account, $this->allFiles ?? true) : null,
            // X13.2: the account's activities of the coming week and the late ones.
            'agenda' => in_array('agenda', $shown, true) && app(Agenda::class)->cities($account)->isNotEmpty() ? app(Agenda::class)->mine($account) : null,
            'followed' => $followed,
            'saved' => $saved,
            'cards' => $this->cardsLoaded && $ids('saved') !== [] ? array_column($desk->savedCards($account, $ids('saved')), null, 'id') : [],
            'savedTotal' => $desk->savedTotal($account),
        ]);
    }

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }
}
