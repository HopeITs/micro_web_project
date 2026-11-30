<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Desk\DeskSummary;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * "My desk" (UX F4, X3; X6.2): the part of the home page that belongs to one account. Quick actions, the alert and what waits on the
 * account are drawn at once (a few aggregate queries and one short list); the saved views and reports load right after the first paint
 * (`wire:init`), so a slow report never holds the page.
 */
class MyDesk extends Component
{
    public bool $cardsLoaded = false;

    public function loadCards(): void
    {
        $this->cardsLoaded = true;
    }

    public function render(DeskSummary $desk): View
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return view('livewire.my-desk', [
            'board' => $desk->board($account),
            'actions' => array_slice($desk->quickActions($account), 0, DeskSummary::HOME_ACTIONS),
            'cards' => $this->cardsLoaded ? $desk->savedCards($account) : null,
            'savedTotal' => $this->cardsLoaded ? $desk->savedTotal($account) : 0,
        ]);
    }
}
