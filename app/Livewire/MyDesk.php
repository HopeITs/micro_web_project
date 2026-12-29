<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use App\Services\Desk\DeskFacts;
use App\Services\Desk\DeskSummary;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The pins of "Today" (X3, X11; X17.1.4): the projects the account follows and its own saved views and reports that are not hidden, in the
 * order it saved. The rest of the page is App\Services\Desk\Today. The saved views and reports load right after the first paint
 * (`wire:init`), so a slow report never holds the page.
 */
class MyDesk extends Component
{
    public bool $cardsLoaded = false;

    public function loadCards(): void
    {
        $this->cardsLoaded = true;
    }

    public function removeProject(int $project, DeskArrangement $arrangement): void
    {
        $arrangement->isPinned($this->account(), $project) && $arrangement->togglePin($this->account(), $project);
    }

    public function removeView(int $view, DeskArrangement $arrangement): void
    {
        $arrangement->removeView($this->account(), $view);
    }

    public function render(DeskSummary $desk, DeskArrangement $arrangement, DeskFacts $facts): View
    {
        $account = $this->account();
        // A followed project always shows: the page has no place to bring a hidden one back, and it counts among the pins.
        $shown = array_column(array_filter($arrangement->layout($account), fn (array $item) => ! $item['hidden'] || $arrangement->kind($item['key']) === 'project'), 'key');
        $ids = fn (string $kind) => array_values(array_map(fn (string $key) => (int) substr($key, strlen($kind) + 1), array_filter($shown, fn (string $key) => $arrangement->kind($key) === $kind)));
        $saved = $desk->savedItems($account)->keyBy('id');
        $views = $ids('saved');
        $followed = $facts->followed($ids('project'));
        $cards = $this->cardsLoaded && $views !== [] ? array_column($desk->savedCards($account, $views), null, 'id') : [];

        $pins = [];
        foreach ($shown as $key) {
            [$kind, $id] = array_pad(explode(':', $key, 2), 2, 0);
            if ($kind === 'project' && isset($followed[(int) $id])) {
                $pins[] = ['key' => $key, 'name' => '', 'project' => $followed[(int) $id], 'card' => null];
            } elseif ($kind === 'saved' && isset($saved[(int) $id])) {
                $pins[] = ['key' => $key, 'name' => $saved[(int) $id]->name, 'project' => null, 'card' => $cards[(int) $id] ?? null];
            }
        }

        return view('livewire.my-desk', ['pins' => $pins, 'waiting' => ! $this->cardsLoaded && $views !== [], 'more' => $desk->savedTotal($account) - $saved->count()]);
    }

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }
}
