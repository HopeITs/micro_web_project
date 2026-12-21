<?php

namespace App\Livewire;

use App\Services\Finance\Fields;
use App\Services\Finance\InstallmentWaivers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/** X15: the instalment waivers page — fill, preview, apply, and the history with export, e-mail to IT and undo. Every write is rechecked in InstallmentWaivers (`finance.waive` per city). */
class WaiversPage extends Component
{
    public string $city = '';

    public string $scope = 'city';

    public string $groupId = '';

    public string $project = '';

    public string $from = '';

    public string $to = '';

    public string $reason = '';

    public string $message = '';

    public string $email = '';

    /** @var array<string, mixed> */
    public array $summary = [];

    /** The address typed per waiver in the history (id => e-mail). */
    public array $emails = [];

    public string $notice = '';

    public function mount(): void
    {
        $cities = $this->service()->cities(auth()->user());
        abort_if($cities->isEmpty(), 403);
        $this->city = (string) ($cities->count() === 1 ? $cities->first()->id : '');
        $next = CarbonImmutable::now()->addMonthNoOverflow();
        $this->from = $next->startOfMonth()->toDateString();
        $this->to = $next->endOfMonth()->toDateString();
    }

    private function service(): InstallmentWaivers
    {
        return app(InstallmentWaivers::class);
    }

    private function input(): array
    {
        return ['city' => $this->city, 'scope' => $this->scope, 'group_id' => $this->groupId, 'project' => $this->project, 'from' => $this->from, 'to' => $this->to,
            'reason' => $this->reason, 'message' => $this->message, 'email' => $this->email];
    }

    private function run(callable $action): bool
    {
        $this->resetErrorBag();
        $this->notice = '';
        try {
            $action();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return false;
        }

        return true;
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['city', 'scope', 'groupId', 'project', 'from', 'to'], true)) {
            $this->summary = [];
        }
    }

    public function previewWaiver(): void
    {
        $this->summary = [];
        $this->run(fn () => $this->summary = $this->service()->preview(auth()->user(), $this->input()));
    }

    public function applyWaiver(): void
    {
        if ($this->run(fn () => $this->service()->apply(auth()->user(), $this->input()))) {
            $this->summary = [];
            $this->reason = $this->message = $this->email = $this->project = '';
            $this->notice = __('finance.waivers.done_apply');
        }
    }

    public function revertWaiver(int $id): void
    {
        $this->run(fn () => $this->service()->revert(auth()->user(), $id)) && $this->notice = __('finance.waivers.done_revert');
    }

    public function sendWaiver(int $id): void
    {
        $email = trim((string) ($this->emails[$id] ?? DB::table('installment_waivers')->where('id', $id)->value('notify_email')));
        $this->run(fn () => $this->service()->mail(auth()->user(), $id, $email)) && $this->notice = __('finance.waivers.done_send');
    }

    public function render(): View
    {
        $en = app()->getLocale() === 'en';

        return view('livewire.waivers-page', [
            'cities' => $this->service()->cities(auth()->user()),
            'groups' => DB::table('donor_groups')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en']),
            'history' => $this->service()->history(auth()->user()),
            'en' => $en, 'day' => fn ($d) => Fields::day($d),
        ]);
    }
}
