<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** "Add to my desk" on a project page (X11): follows the project on the account's own home page, pressed again unfollows it. */
class DeskPin extends Component
{
    #[Locked]
    public int $projectId = 0;

    public bool $full = false;

    public function toggle(DeskArrangement $arrangement): void
    {
        $this->full = ! $arrangement->togglePin($this->account(), $this->projectId);
    }

    public function render(DeskArrangement $arrangement): View
    {
        return view('livewire.desk-pin', ['pinned' => $arrangement->isPinned($this->account(), $this->projectId)]);
    }

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }
}
