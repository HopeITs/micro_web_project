<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Reports\AllDataExport;
use App\Services\Reports\Search\SearchModes;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use App\Support\SharedFilters;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X5.6 "All data", a source of the search page: choose the data groups (any mix, or all of them) and the columns of each, narrow
 * them with the shared filters if wanted, preview one group at a time in pages, and download everything chosen as one Excel workbook
 * (a sheet per group and a definitions sheet) or a zip of CSV files. AllDataExport prepares the file in steps and holds the
 * permissions per group and per city; this component only keeps the choice.
 *
 * The address holds group keys, lookup ids and years; every one is checked against what the account may read on every request.
 */
class AllData extends Component
{
    use WithPagination;

    public const PER_PAGE_CHOICES = [25, 50, 100];

    /** The chosen groups, comma separated. */
    #[Url(as: 'g', except: '')]
    public string $groups = '';

    /** The shared filters (SharedFilters): lists of lookup ids and years. */
    #[Url(as: 'sf', except: [])]
    public array $filters = [];

    /** The group previewed. */
    #[Url(as: 'p', except: '')]
    public string $preview = '';

    /** @var array<string, list<string>> source key => the columns left in; a source that is absent keeps every column */
    public array $columns = [];

    public int $perPage = 25;

    /** The preparation of a file, and how far it is. */
    #[Locked]
    public ?string $token = null;

    #[Locked]
    public array $progress = [];

    /** @var array<string, int> rows of each chosen group for the filters in $countedFor */
    #[Locked]
    public array $counts = [];

    #[Locked]
    public string $countedFor = '';

    #[Locked]
    public string $auditedSignature = '';

    /** @var array<string, Dataset>|null */
    private ?array $readableInstances = null;

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }

    private function exporter(): AllDataExport
    {
        return app(AllDataExport::class);
    }

    /** @return array<string, Dataset> */
    private function readable(): array
    {
        return $this->readableInstances ??= DatasetRegistry::readableBy($this->account());
    }

    /** @return list<string> the chosen groups the account may read, in the page's order */
    private function selected(): array
    {
        return array_values(array_intersect(array_keys($this->readable()), explode(',', $this->groups)));
    }

    /** @return list<string> the columns of a group that go to the preview and the file */
    private function columnsOf(string $key): array
    {
        $all = array_keys($this->readable()[$key]->columns());
        $chosen = array_values(array_intersect($all, array_filter((array) ($this->columns[$key] ?? []), 'is_string')));

        return $chosen === [] ? $all : $chosen;
    }

    public function mount(): void
    {
        abort_if($this->readable() === [], 403);
        $this->exporter()->purge();
        if ($this->groups === '') {
            $this->groups = (string) array_key_first($this->readable());
        }
        $this->normalize();
    }

    private function normalize(): void
    {
        $selected = $this->selected();
        $this->groups = implode(',', $selected);
        if (! in_array($this->preview, $selected, true)) {
            $this->preview = $selected[0] ?? '';
        }
        $this->filters = SharedFilters::clean($this->filters);
        if (! in_array($this->perPage, self::PER_PAGE_CHOICES, true)) {
            $this->perPage = self::PER_PAGE_CHOICES[0];
        }
    }

    /** The choice changed: a file being prepared (or ready) no longer matches the screen. */
    private function changed(): void
    {
        $this->cancel();
        $this->normalize();
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage') {
            $this->normalize();
            $this->resetPage();
        } elseif (str_starts_with($property, 'filters')) {
            $this->changed();
        }
    }

    // ---------------------------------------------------------------- the choice

    public function toggleGroup(string $key): void
    {
        $selected = $this->selected();
        $this->groups = implode(',', in_array($key, $selected, true) ? array_diff($selected, [$key]) : [...$selected, $key]);
        $this->changed();
    }

    public function selectAllGroups(): void
    {
        $this->groups = implode(',', array_filter(array_keys($this->readable()), DatasetRegistry::listed(...)));
        $this->changed();
    }

    public function selectNoGroups(): void
    {
        $this->groups = '';
        $this->changed();
    }

    public function showGroup(string $key): void
    {
        $this->preview = $key;
        $this->normalize();
        $this->resetPage();
    }

    public function toggleColumn(string $key, string $column): void
    {
        if (! isset($this->readable()[$key])) {
            return;
        }
        $chosen = $this->columnsOf($key);
        $chosen = in_array($column, $chosen, true) ? array_values(array_diff($chosen, [$column])) : [...$chosen, $column];
        if ($chosen === []) {
            return; // a group keeps at least one column
        }
        $this->columns[$key] = $chosen;
        if (count($this->columnsOf($key)) === count($this->readable()[$key]->columns())) {
            unset($this->columns[$key]);
        }
        $this->changed();
    }

    public function allColumns(string $key): void
    {
        unset($this->columns[$key]);
        $this->changed();
    }

    /** Only the columns the source's own list shows. */
    public function mainColumns(string $key): void
    {
        if (isset($this->readable()[$key])) {
            $this->columns[$key] = $this->readable()[$key]->defaultColumns();
            $this->changed();
        }
    }

    public function toggleFilter(string $filter, string $value): void
    {
        if (! array_key_exists($filter, SharedFilters::LISTS)) {
            return;
        }
        $values = array_map('strval', (array) ($this->filters[$filter] ?? []));
        $this->filters[$filter] = in_array($value, $values, true) ? array_values(array_diff($values, [$value])) : [...$values, $value];
        $this->changed();
    }

    public function clearFilters(): void
    {
        $this->filters = [];
        $this->changed();
    }

    // ---------------------------------------------------------------- the file

    /** @return list<string> the chosen groups the account may download */
    private function downloadable(): array
    {
        return array_values(array_filter($this->selected(), fn ($key) => $this->exporter()->exportCities($this->account(), $this->readable()[$key]) !== []));
    }

    public function prepare(string $format): void
    {
        $this->normalize();
        $selection = [];
        foreach ($this->downloadable() as $key) {
            $selection[$key] = $this->columnsOf($key);
        }
        abort_if($selection === [], 403);
        $this->token = $this->exporter()->start($this->account(), $selection, $this->filters, $format);
        $this->progress = ['status' => 'preparing', 'group' => array_key_first($selection), 'finished' => 0, 'groups' => count($selection),
            'rows' => 0, 'done' => 0, 'total' => null];
    }

    /** Called by the page while a file is being prepared. */
    public function step(): void
    {
        if ($this->token === null || ($this->progress['status'] ?? '') === 'ready' || $this->gone()) {
            return;
        }
        $this->progress = $this->exporter()->step($this->account(), $this->token);
    }

    public function download(): void
    {
        abort_unless($this->token !== null && ($this->progress['status'] ?? '') === 'ready', 404);
        if ($this->gone()) {
            return;
        }
        $url = route('data.all', ['locale' => app()->getLocale(), 'token' => $this->token]);
        $this->token = null; // the file can be taken once
        $this->progress = ['status' => 'taken'];
        // The page is drawn again first (a redirect would leave the old button on screen: a file does not replace the page).
        $this->js('window.location.assign('.Js::from($url).')');
    }

    /** The preparation was removed meanwhile (another one began, or it expired): the page says so and offers a new one. */
    private function gone(): bool
    {
        if ($this->exporter()->exists($this->account(), (string) $this->token)) {
            return false;
        }
        $this->token = null;
        $this->progress = ['status' => 'gone'];

        return true;
    }

    public function cancel(): void
    {
        if ($this->token !== null) {
            $this->exporter()->discard($this->account(), $this->token);
        }
        $this->token = null;
        $this->progress = [];
    }

    // ---------------------------------------------------------------- render

    /** Audited once per previewed group and set of filter names (never values). */
    private function audit(): void
    {
        $signature = $this->preview.'|'.implode('.', array_keys($this->filters));
        if ($this->preview === '' || $signature === $this->auditedSignature) {
            return;
        }
        $this->auditedSignature = $signature;
        app(AccountAuditTrail::class)->record($this->account()->id, 'reports.statistics', 'succeeded', decision: implode('/', array_filter([
            'explore', 'ds:all', 'view:list', 'group:'.$this->preview, 'fields:'.implode('.', array_keys($this->filters)),
        ])));
    }

    /** Counted once per choice of filters, so turning a page does not count every group again. */
    private function countRows(array $selected): void
    {
        $signature = md5(json_encode($this->filters));
        if ($signature !== $this->countedFor) {
            $this->counts = [];
            $this->countedFor = $signature;
        }
        foreach ($selected as $key) {
            if (! isset($this->counts[$key])) {
                $dataset = $this->readable()[$key];
                $this->counts[$key] = (int) $this->exporter()->query($dataset, $this->exporter()->viewCities($this->account(), $dataset), $this->filters)
                    ->toBase()->count();
            }
        }
    }

    public function render(): View
    {
        $this->normalize();
        $account = $this->account();
        $selected = $this->selected();
        $this->countRows($selected);
        $rows = null;
        $table = null;
        $preview = $this->preview === '' ? null : $this->readable()[$this->preview];
        $previewCities = [];
        if ($preview !== null) {
            $columns = $this->columnsOf($this->preview);
            $previewCities = $this->exporter()->viewCities($account, $preview);
            $query = $this->exporter()->query($preview, $previewCities, $this->filters);
            $rows = $preview->order($preview->selectColumns($query, $columns), new QuerySpec)->toBase()
                ->paginate($this->perPage, ['*'], 'page', null, $this->counts[$this->preview]);
            $table = ['columns' => array_map(fn ($c) => ['key' => $c, 'field' => $preview->field($c), 'label' => $preview->field($c)->label(),
                'sortable' => false, 'dir' => null, 'priority' => null], $columns)];
        }
        $this->audit();

        // The groups as the source switch offers them: the main sources first, then the search page's groups.
        $sections = ['' => []];
        foreach (SearchModes::GROUPS as $group) {
            $sections[$group] = [];
        }
        $downloadable = [];
        foreach ($this->readable() as $key => $dataset) {
            $canExport = $this->exporter()->exportCities($account, $dataset) !== [];
            $canExport && $downloadable[] = $key;
            // A source a main one covers is offered only while an old address has it chosen (DatasetRegistry::UNLISTED).
            if (! DatasetRegistry::listed($key) && ! in_array($key, $selected, true)) {
                continue;
            }
            $sections[$dataset->group()][$key] = ['label' => $dataset->label(), 'export' => $canExport, 'link' => $dataset->projectLink()];
        }
        $en = app()->isLocale('en');
        $options = SharedFilters::options();
        $projectFilters = array_diff(array_keys($this->filters), ['city']) !== [];

        return view('livewire.all-data', [
            'sections' => array_filter($sections),
            'selected' => $selected,
            'exportable' => array_values(array_intersect($selected, $downloadable)),
            'withoutExport' => array_map(fn ($k) => $this->readable()[$k]->label(), array_values(array_diff($selected, $downloadable))),
            'labels' => array_map(fn (Dataset $d) => $d->label(), $this->readable()),
            'options' => $options,
            'projectFilters' => $projectFilters,
            'cityOnly' => $projectFilters ? array_map(fn ($k) => $this->readable()[$k]->label(),
                array_values(array_filter($selected, fn ($k) => $this->readable()[$k]->projectLink() === 'none'))) : [],
            'previewDataset' => $preview,
            'previewColumns' => $preview === null ? [] : $this->columnsOf($this->preview),
            'cityNames' => DB::table('cities')->whereIn('id', $previewCities)->orderBy('id')->get(['name_ar', 'name_en'])
                ->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode($en ? ', ' : '، '),
            'rowsPage' => $rows,
            'table' => $table,
        ]);
    }
}
