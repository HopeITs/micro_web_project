<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\HasVisitListBar;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\AccountAccess;
use App\Services\Finance\Fields;
use App\Services\Kobo\KoboReadService;
use App\Services\Kobo\KoboResultsService;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The Kobo page (M4.14, read and review only): submissions, results, review queues and visitor names; both lists search and sort. On the shared
 * list bar (X7 T10c): the four parts are the tabs with counts; search, cities and the drawer (forms, visit types, statuses, dates, last visit only)
 * serve the two data tabs; one Excel button exports the beneficiaries' answers. The old addresses (?status=, ?type=, ?form=) become lists once.
 * X17.3.3: drawn in the new list look (<x-list.plain>); the queries, the numbers and the rights are unchanged.
 */
class KoboIndex extends Component
{
    use ExportsPrivately;
    use HasTableSort;
    use HasVisitListBar;
    use PicksForExcel;
    use WithPagination;

    public const TABS = ['submissions', 'results', 'reviews', 'visitors'];

    #[Url(except: 'submissions')]
    public string $tab = 'submissions';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** @var list<string> sync status groups (imported, error, deleted, reviewed) */
    #[Url(except: [])]
    public array $statuses = [];

    /** @var list<string> opening, monitoring, final */
    #[Url(except: [])]
    public array $types = [];

    /** @var list<string> form uids */
    #[Url(except: [])]
    public array $forms = [];

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /** Project number or name search; a project number is not personal data, names stay out of the URL. */
    public string $search = '';

    #[Url(except: 'counts')]
    public string $mode = 'counts';

    #[Url(except: false)]
    public bool $last = false;

    public ?int $open = null;

    private ?Collection $formCache = null;

    /** Old addresses carried one value: ?status=error&type=opening&form=uid. */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['status' => 'statuses', 'type' => 'types', 'form' => 'forms'] as $old => $new) {
            if (isset($query[$old]) && is_scalar($query[$old]) && $query[$old] !== '') {
                $this->{$new} = array_values(array_unique([...array_map('strval', $this->{$new}), (string) $query[$old]]));
            }
        }
    }

    public function updated(string $property): void
    {
        $this->resetPage();
        if ($property !== 'open') {
            $this->open = null;
        }
        if ($property === 'mode') {
            $this->reset('sortKey', 'sortDir');
        }
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'submissions';
        $this->open = null;
        // Each tab has its own columns.
        $this->reset('sortKey', 'sortDir');
        $this->resetPage();
    }

    /** The tab chips of the list bar. */
    public function selectTab(string $key): void
    {
        $this->setTab($key);
    }

    public function toggleCity(int $id): void
    {
        $this->cities = in_array($id, $this->cities, true) ? array_values(array_diff($this->cities, [$id])) : [...$this->cities, $id];
        $this->resetPage();
    }

    public function show(int $id): void
    {
        $this->open = $this->open === $id ? null : $id;
    }

    public function clearFilters(): void
    {
        $this->reset('cities', 'statuses', 'types', 'forms', 'from', 'to', 'search', 'last', 'editingFilter');
        $this->resetPage();
    }

    protected function sortableKeys(): array
    {
        return $this->tab === 'results' ? KoboResultsService::sortKeys() : KoboReadService::SORT_KEYS;
    }

    protected function exportTarget(): array
    {
        return ['kobo-answers', 'kobo.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    /** The ticks belong to the answers (one row per form); another tab or display drops them. */
    protected function pickScope(): string
    {
        return (string) json_encode([$this->tab, $this->mode, Arr::except($this->filters(), ['sort', 'dir'])]);
    }

    /** The one Excel button: the beneficiaries' answers the filters match (every row, not only the first 300 shown), through a single-use token. */
    public function exportTable(string $format): void
    {
        $this->exportList($format);
    }

    private function filters(): array
    {
        $date = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;

        return $this->sortFilters() + ['cities' => $this->cities, 'statuses' => $this->statuses, 'types' => $this->types, 'forms' => $this->forms, 'from' => $date($this->from), 'to' => $date($this->to),
            'q' => $this->search, 'last' => $this->last];
    }

    // ---------------------------------------------------------------- the shared list bar

    private function data(): bool
    {
        return in_array($this->tab, ['submissions', 'results'], true);
    }

    private function formList(): Collection
    {
        return $this->formCache ??= app(KoboReadService::class)->forms(auth()->user());
    }

    protected function plainFields(): array
    {
        if (! $this->data()) {
            return [];
        }
        $forms = [];
        foreach ($this->formList() as $f) {
            $forms[(string) $f->form_uid] = $f->form_name.' · '.$f->city_code;
        }
        $fields = ['forms' => ['label' => __('kobo.form'), 'type' => 'options', 'options' => $forms]];
        if ($this->tab === 'submissions') {
            $fields['types'] = ['label' => __('kobo.type'), 'type' => 'options', 'options' => array_combine(['opening', 'monitoring', 'final'], array_map(fn ($t) => __('kobo.types.'.$t), ['opening', 'monitoring', 'final']))];
            $fields['statuses'] = ['label' => __('kobo.status'), 'type' => 'options', 'options' => array_combine(array_keys(KoboReadService::STATUSES), array_map(fn ($s) => __('kobo.statuses.'.$s), array_keys(KoboReadService::STATUSES)))];
        }
        $fields['date'] = ['label' => __('kobo.date'), 'type' => 'date'];
        if ($this->tab === 'results') {
            $fields['last'] = ['label' => __('kobo.last_filter'), 'type' => 'options', 'options' => ['1' => __('kobo.last_only')]];
        }

        return $fields;
    }

    protected function plainValues(string $key): array
    {
        return match ($key) {
            'date' => $this->from === '' && $this->to === '' ? [] : [$this->from, $this->to],
            'last' => $this->last ? ['1'] : [],
            default => array_map('strval', $this->{$key}),
        };
    }

    protected function setPlainValues(string $key, array $values): void
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        switch ($key) {
            case 'date':
                $valid = fn (string $d) => Fields::isDate($d) ? $d : '';
                [$this->from, $this->to] = [$valid((string) ($values[0] ?? '')), $valid((string) ($values[1] ?? ''))];
                break;
            case 'last':
                $this->last = $values !== [];
                break;
            case 'forms':
                $this->forms = $values;
                break;
            case 'types':
                $this->types = array_values(array_intersect($values, ['opening', 'monitoring', 'final']));
                break;
            case 'statuses':
                $this->statuses = array_values(array_intersect($values, array_keys(KoboReadService::STATUSES)));
                break;
        }
        $this->open = null;
    }

    public function render(KoboReadService $kobo, KoboResultsService $results, AccountAccess $access): View
    {
        $account = auth()->user();
        $cityOptions = $kobo->cities($account);
        $data = ['cityOptions' => $cityOptions, 'forms' => $this->formList(), 'counts' => $kobo->counts($account, $this->cities),
            'canExport' => $cityOptions->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))];
        match ($this->tab) {
            'results' => $data['results'] = $this->mode === 'answers' ? $results->answers($account, $this->filters()) : $results->counts($account, $this->filters()),
            'reviews' => $data += ['conflicts' => $kobo->conflicts($account, $this->cities), 'reviews' => $kobo->reviews($account, $this->cities)],
            'visitors' => $data['visitors'] = $kobo->visitors($account, $this->cities),
            default => $data += ['submissions' => $kobo->submissions($account, $this->filters()), 'detail' => $this->open ? $kobo->submission($account, $this->open) : null],
        };

        $counts = $data['counts'];
        $tabCounts = ['submissions' => $counts['all'], 'results' => $counts['imported'], 'reviews' => $counts['conflicts'] + $counts['reviews'], 'visitors' => $counts['visitors']];
        $tabs = array_map(fn ($t) => $this->plainTab($t, __('kobo.tabs.'.$t), (int) $tabCounts[$t], $this->tab === $t), self::TABS);
        $total = match ($this->tab) {
            'submissions' => $data['submissions']->total(),
            'results' => $this->mode === 'answers' ? count($data['results']['rows']) : (int) $data['results']['submissions'],
            'reviews' => $data['conflicts']->count() + $data['reviews']->count(),
            default => $data['visitors']['mappings']->count(),
        };

        $order = app(FileOrder::class);
        $fileOrder = match (true) {
            $this->tab === 'submissions' => $order->ofQuery($kobo->submissionQuery($account, $this->filters())->select('p.id as file_id')),
            $this->tab === 'results' && $this->mode === 'answers' => $order->ofIds(array_column($data['results']['rows'], 'project_id')),
            default => null,
        };

        $manage = $access->cities($account, 'visits.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return view('livewire.kobo-index', $data + ['fileOrder' => $fileOrder, 'menus' => ['date' => $this->columnFilter('date'), 'form' => $this->columnFilter('forms'), 'status' => $this->columnFilter('statuses')],
            'manageCities' => $manage, 'canAdd' => $manage !== [], 'listBar' => $this->plainBar([
                'total' => $total, 'search' => $this->search, 'tabs' => $tabs, 'cities' => $this->plainCityMenu($cityOptions), 'with_search' => $this->data(), 'with_filters' => $this->data(),
                'placeholder' => $this->tab === 'results' ? __($this->mode === 'answers' ? 'tables.kobo_answers_placeholder' : 'tables.kobo_counts_placeholder') : __('kobo.search_placeholder'),
                'can_export' => $data['canExport'] && $this->tab === 'results' && $this->mode === 'answers',
            ])]);
    }
}
