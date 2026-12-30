<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\OnOneFile;
use App\Livewire\Concerns\PicksForExcel;
use App\Livewire\Concerns\PicksProject;
use App\Services\AccountAccess;
use App\Services\Complaints\Complaints;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * X13.6 complaints on the shared list bar. The team adds one (area, text, date, and a project when it is about one, chosen by the shared
 * project picker); the logistician answers; the project manager confirms and it is closed. Every change is said on the page.
 * X17.3.3: drawn in the new list look (<x-list.plain>): the order from the column name, and one button at the end of a row for whoever has the
 * next step on it (answer or confirm); the rights are the service's, asked once per city.
 */
class ComplaintsPage extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;
    use HasTableSort;
    use OnOneFile;
    use PicksForExcel;
    use PicksProject;

    public string $q = '';

    #[Url(except: 'open')]
    public string $tab = 'open';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    public string $notice = '';

    public bool $adding = false;

    /** The complaint whose page (text, answers, answer form) is open. */
    public ?int $viewing = null;

    /** @var array{city: string, area: string, body: string, date: string} */
    public array $add = ['city' => '', 'area' => '', 'body' => '', 'date' => ''];

    /** @var array{outcome: string, body: string} */
    public array $reply = ['outcome' => 'solved', 'body' => ''];

    /** @var array<string, bool> rights already asked in this request */
    private array $rights = [];

    private const TABS = ['open', 'new', 'answered', 'closed', 'all'];

    private function service(): Complaints
    {
        return app(Complaints::class);
    }

    protected function projectCities(): array
    {
        return $this->service()->entryCities(auth()->user())->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function mount(): void
    {
        in_array($this->tab, self::TABS, true) || $this->tab = 'open';
    }

    public function selectTab(string $key): void
    {
        $this->tab = in_array($key, self::TABS, true) ? $key : 'open';
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    public function clearFilters(): void
    {
        $this->reset('q', 'file', 'cities', 'askNote');
        $this->tab = 'open';
    }

    public function openAdd(): void
    {
        $this->resetErrorBag();
        $this->resetProjectPick();
        $entry = $this->service()->entryCities(auth()->user());
        $this->add = ['city' => (string) ($entry->count() === 1 ? $entry->first()->id : ''), 'area' => '', 'body' => '', 'date' => now()->toDateString()];
        $this->adding = true;
        $this->viewing = null;
    }

    public function view(int $id): void
    {
        $this->resetErrorBag();
        $this->viewing = $id;
        $this->adding = false;
        $this->reply = ['outcome' => 'solved', 'body' => ''];
    }

    public function closeWindows(): void
    {
        $this->adding = false;
        $this->viewing = null;
        $this->resetErrorBag();
    }

    public function saveAdd(): void
    {
        $this->resetErrorBag();
        $account = auth()->user();
        $projectId = null;
        $city = (int) $this->add['city'];
        if ($this->pickedProjectId !== null || trim($this->projectQ) !== '') {
            $projectId = $this->chosenProject();
            if ($projectId === null) {
                return;
            }
            // A complaint about a project belongs to the project's city.
            $city = (int) DB::table('projects')->where('id', $projectId)->value('city_id');
        }
        $this->service()->entryCities($account)->contains('id', $city) || throw ValidationException::withMessages(['add.city' => __('complaints.errors.city')]);
        $done = $this->service()->add($account, $city, $projectId, $this->add);
        $this->notice = __('complaints.added', ['n' => $done['told']]);
        $this->adding = false;
        $this->resetProjectPick();
    }

    public function saveReply(): void
    {
        $this->resetErrorBag();
        $told = $this->service()->reply(auth()->user(), (int) $this->viewing, $this->reply['outcome'], $this->reply['body']);
        $this->notice = __('complaints.replied', ['n' => $told]);
        $this->viewing = null;
    }

    public function confirm(): void
    {
        $this->resetErrorBag();
        $this->service()->confirm(auth()->user(), (int) $this->viewing);
        $this->notice = __('complaints.closed_said');
        $this->viewing = null;
    }

    // ---------------------------------------------------------------- list bar and export

    private function filters(): array
    {
        return ['tab' => $this->tab, 'q' => $this->q, 'project' => $this->file, 'cities' => $this->cities];
    }

    protected function exportTarget(): array
    {
        return ['complaints', 'complaints.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return $this->service()->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    protected function sortableKeys(): array
    {
        return ['date', 'city', 'project', 'area', 'body', 'status'];
    }

    /** The rows in the chosen order; the service's own order (newest first) when none is chosen. @param list<array<string, mixed>> $rows */
    private function ordered(array $rows): array
    {
        ['sort' => $key, 'dir' => $dir] = $this->sortFilters();
        if ($key === null) {
            return $rows;
        }
        $states = array_flip(['new', 'answered', 'confirmed', 'closed']);
        $value = fn (array $r) => $key === 'status' ? ($states[$r['status']] ?? 9) : mb_strtolower((string) ($r[$key] ?? ''));

        return collect($rows)->sortBy($value, $key === 'project' ? SORT_NATURAL : SORT_REGULAR, $dir === 'desc')->values()->all();
    }

    /** What the account may do next on a complaint: 'reply', 'confirm' or null (the same conditions as in the window). */
    private function nextStep(array $r): ?string
    {
        $may = fn (string $capability) => $this->rights[$r['city_id'].$capability] ??= $this->service()->can(auth()->user(), (int) $r['city_id'], $capability);

        return match (true) {
            $r['status'] === 'answered' && ! in_array($r['latest'], [null, 'will_solve'], true) && $may('complaints.confirm') => 'confirm',
            $r['status'] !== 'closed' && $may('complaints.reply') => 'reply',
            default => null,
        };
    }

    protected function plainFilters(): array
    {
        return [];
    }

    protected function plainGet(string $key): array
    {
        return [];
    }

    protected function plainSet(string $key, array $values): void {}

    public function render(): View
    {
        $account = auth()->user();
        $all = $this->service()->rows($account, array_map('intval', $this->cities), ['tab' => 'all'] + $this->filters());
        $match = fn (array $r, string $t) => match ($t) {
            'open' => $r['status'] !== 'closed', 'all' => true, default => $r['status'] === $t,
        };
        $rows = $this->ordered(array_values(array_filter($all, fn ($r) => $match($r, $this->tab))));
        $tabs = array_map(fn ($t) => ['key' => $t, 'label' => __('complaints.tabs.'.$t), 'count' => count(array_filter($all, fn ($r) => $match($r, $t))), 'active' => $t === $this->tab,
            'tone' => $t === 'new' ? 'warn' : null], self::TABS);
        $en = app()->isLocale('en');
        $cityMenu = $this->service()->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => ($en && $c->name_en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
        $listBar = $this->plainBar($tabs, count($rows), $this->q, __('complaints.search'), $cityMenu, $this->cities, $this->canExportTable());
        $entryMenu = array_intersect_key($cityMenu, array_flip($this->service()->entryCities($account)->pluck('id')->map(fn ($i) => (int) $i)->all()));
        $open = $this->viewing === null ? null : collect($all)->firstWhere('id', $this->viewing);

        return view('livewire.complaints-page', ['rows' => $rows, 'steps' => array_map(fn ($r) => $this->nextStep($r), $rows), 'listBar' => $listBar, 'entryMenu' => $entryMenu, 'open' => $open,
            'projectResults' => $this->adding ? $this->projectResults() : [], 'canAdd' => $entryMenu !== [],
            'canReply' => $open !== null && $this->service()->can($account, (int) $open['city_id'], 'complaints.reply') && $open['status'] !== 'closed',
            'canConfirm' => $open !== null && $this->service()->can($account, (int) $open['city_id'], 'complaints.confirm') && $open['status'] === 'answered' && ! in_array($open['latest'], [null, 'will_solve'], true)]);
    }
}
