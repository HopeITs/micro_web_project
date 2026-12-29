<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Services\AccountAccess;
use App\Services\Agenda\ActivityProof;
use App\Services\Agenda\Agenda;
use App\Services\Agenda\MonthlyReport;
use App\Support\MoneyAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * X13.3 the monthly plan and report page. Tab "plan": target / scheduled / done / percent per activity kind, the targets written here
 * by the city manager (one city chosen). Tab "report": the month for the project manager. Rules in App\Services\Agenda\MonthlyReport.
 */
class PlanPage extends Component
{
    use ExportsPrivately;

    #[Url]
    public string $month = '';

    #[Url]
    public string $tab = 'plan';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** The targets being written (kind id => number), null when not editing. @var ?array<int|string, string> */
    public ?array $targets = null;

    /** The manager's note being written, null when not editing. */
    public ?string $note = null;

    public string $notice = '';

    /** What the automatic update of the agenda changed on opening (safety notice). */
    public string $auto = '';

    public function mount(): void
    {
        MonthlyReport::validMonth($this->month) || $this->month = now()->format('Y-m');
        in_array($this->tab, ['plan', 'report'], true) || $this->tab = 'plan';
        // The plan counts done activities: bring the agenda in line with the saved records first, and say what changed (safety notice).
        $agenda = app(Agenda::class);
        $auto = app(ActivityProof::class)->sync(auth()->user(), $agenda->cities(auth()->user())->pluck('id')->map(fn ($i) => (int) $i)->all(), $agenda);
        $n = count($auto['done']) + count($auto['created']);
        $this->auto = $n === 0 ? '' : __('plan.auto_synced', ['done' => count($auto['done']), 'created' => count($auto['created'])]);
    }

    public function shiftMonth(int $by): void
    {
        $this->month = Carbon::createFromFormat('Y-m-d', $this->month.'-01')->addMonthsNoOverflow($by > 0 ? 1 : -1)->format('Y-m');
        $this->stopEditing();
    }

    public function thisMonth(): void
    {
        $this->month = now()->format('Y-m');
        $this->stopEditing();
    }

    public function selectTab(string $tab): void
    {
        in_array($tab, ['plan', 'report'], true) && $this->tab = $tab;
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->stopEditing();
    }

    private function stopEditing(): void
    {
        $this->targets = null;
        $this->note = null;
        $this->resetErrorBag();
    }

    /** The one city whose plan may be written now (exactly one city read, and the account manages it), else null. */
    private function planCity(): ?int
    {
        $scope = app(MonthlyReport::class)->scope(auth()->user(), $this->cities);

        return count($scope) === 1 && app(MonthlyReport::class)->canPlan(auth()->user(), $scope[0]) ? $scope[0] : null;
    }

    public function editTargets(): void
    {
        $city = $this->planCity();
        abort_if($city === null, 403);
        $rows = app(MonthlyReport::class)->plan(auth()->user(), $this->month, [$city])['rows'];
        $this->targets = collect($rows)->mapWithKeys(fn ($r) => [(string) $r['id'] => $r['target'] === null ? '' : (string) $r['target']])->all();
    }

    public function saveTargets(): void
    {
        $city = $this->planCity();
        abort_if($city === null || $this->targets === null, 403);
        $this->resetErrorBag();
        app(MonthlyReport::class)->saveTargets(auth()->user(), $city, $this->month, $this->targets);
        $this->targets = null;
        $this->notice = __('plan.targets_saved');
    }

    public function copyPrevious(): void
    {
        $city = $this->planCity();
        abort_if($city === null, 403);
        $n = app(MonthlyReport::class)->copyPrevious(auth()->user(), $city, $this->month);
        $this->notice = $n === 0 ? __('plan.nothing_to_copy') : __('plan.copied', ['n' => $n]);
    }

    public function cancelTargets(): void
    {
        $this->targets = null;
        $this->resetErrorBag();
    }

    public function editNote(): void
    {
        $city = $this->planCity();
        abort_if($city === null, 403);
        $this->note = collect(app(MonthlyReport::class)->notes($this->month, [$city]))->first()['body'] ?? '';
    }

    public function saveNote(): void
    {
        $city = $this->planCity();
        abort_if($city === null || $this->note === null, 403);
        app(MonthlyReport::class)->saveNote(auth()->user(), $city, $this->month, $this->note);
        $this->note = null;
        $this->notice = __('plan.note_saved');
    }

    public function cancelNote(): void
    {
        $this->note = null;
    }

    // ---------------------------------------------------------------- export

    protected function exportTarget(): array
    {
        return ['plan', 'plan.export'];
    }

    protected function exportFilters(): array
    {
        return ['month' => $this->month, 'cities' => array_map('intval', $this->cities)];
    }

    public function canExport(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return collect(app(MonthlyReport::class)->scope($account, $this->cities))->contains(fn ($c) => $access->check($account, $c, 'reports.export'));
    }

    public function export(): void
    {
        abort_unless($this->canExport(), 403);
        $this->exportList('xlsx');
    }

    public function render(MonthlyReport $report): View
    {
        $account = auth()->user();
        $en = app()->isLocale('en');
        $scope = $report->scope($account, $this->cities);
        $plan = $report->plan($account, $this->month, $scope);
        $data = ['plan' => $plan];
        if ($this->tab === 'report') {
            $data += [
                'people' => $report->people($account, $this->month, $scope),
                'movement' => $report->movement($this->month, $scope),
                'committees' => $report->committees($account, $this->month, $scope),
                'late' => $report->late($account, $scope),
                'monitoring' => $report->monitoring($this->month, $scope, array_values(array_intersect($scope, MoneyAccess::cities($account)))),
                'notes' => $report->notes($this->month, $scope),
            ];
        }

        return view('livewire.plan-page', $data + [
            'allCities' => $report->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all(),
            'scope' => $scope, 'planCity' => $this->planCity(), 'canExport' => $this->canExport(),
            'monthName' => Carbon::createFromFormat('Y-m-d', $this->month.'-01')->locale($en ? 'en' : 'ar_SY')->translatedFormat('F Y'),
            'isPast' => $this->month < now()->format('Y-m'),
        ]);
    }
}
