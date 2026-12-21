<?php

namespace App\Livewire;

use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Add to my desk" for a saved view: <livewire:desk-view-pin :view-id="$id" :key="'desk-view-'.$id"/>. Draws nothing for a view that
 * is not the account's own (the desk never shows another account's).
 */
class DeskViewPin extends Component
{
    #[Locked]
    public int $viewId = 0;

    public bool $full = false;

    public function toggle(DeskArrangement $arrangement): void
    {
        $account = $this->account();
        abort_unless($this->own($account), 404);
        if ($arrangement->hasView($account, $this->viewId)) {
            $arrangement->removeView($account, $this->viewId);
            $this->full = false;
        } else {
            $this->full = ! $arrangement->addView($account, $this->viewId);
        }
    }

    public function render(DeskArrangement $arrangement): View
    {
        $account = $this->account();
        $own = $this->own($account);

        return view('livewire.desk-view-pin', ['own' => $own, 'pinned' => $own && $arrangement->hasView($account, $this->viewId)]);
    }

    private function own(WebAccount $account): bool
    {
        return SavedView::query()->where('account_id', $account->id)->whereKey($this->viewId)->exists();
    }

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }
}
