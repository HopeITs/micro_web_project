<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\HasVisitListBar;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\Field\VisitorStatisticsService;
use App\Services\Finance\Fields;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Visitor statistics (M4.12, owner decision 7: administrator only) on the shared list bar (X7 T10c): tabs by stage group (openings, M1-M5,
 * closings) with the visit counts, cities, a drawer with multi-choice filters (period, project types, stages) and one Excel button. There is no
 * search box: the rows are the visitors' accounts. The old address (?type=) becomes the equivalent list once.
 * X17.3.3: drawn in the new list look (<x-list.plain>); the order of the visitors is chosen from a column name (it was the browser's own sorting).
 */
class VisitorStatistics extends Component
{
    use HasTableSort;
    use HasVisitListBar;
    use PicksForExcel;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** @var list<int|string> */
    #[Url]
    public array $types = [];

    /** @var list<string> */
    #[Url]
    public array $stages = [];

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    public function mount(): void
    {
        $defaults = VisitorStatisticsService::defaults();
        $this->from = $this->from ?: $defaults['from'];
        $this->to = $this->to ?: $defaults['to'];
        $old = request()->query('type');
        if (is_scalar($old) && $old !== '') {
            $this->types = array_values(array_unique([...array_map('strval', $this->types), (string) $old]));
        }
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    public function clearFilters(): void
    {
        $this->reset(['types', 'stages', 'cities', 'editingFilter']);
        [$this->from, $this->to] = array_values(VisitorStatisticsService::defaults());
        $this->resetErrorBag();
    }

    // ---------------------------------------------------------------- the shared list bar

    protected function plainFields(): array
    {
        $en = app()->isLocale('en');
        $types = DB::table('project_types')->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en']);

        return [
            'date' => ['label' => __('visits.statistics.period'), 'type' => 'date'],
            'types' => ['label' => __('visits.statistics.type'), 'type' => 'options', 'options' => $types->mapWithKeys(fn ($t) => [(string) $t->id => $en && $t->name_en ? $t->name_en : $t->name_ar])->all()],
            'stages' => ['label' => __('visits.statistics.stage'), 'type' => 'options', 'options' => array_combine(VisitorStatisticsService::STAGES, VisitorStatisticsService::STAGES)],
        ];
    }

    protected function plainDefault(string $key): array
    {
        return $key === 'date' ? array_values(VisitorStatisticsService::defaults()) : [];
    }

    protected function plainValues(string $key): array
    {
        return match ($key) {
            'date' => [$this->from, $this->to],
            default => array_map('strval', $this->{$key}),
        };
    }

    protected function setPlainValues(string $key, array $values): void
    {
        if ($key === 'date') {
            $defaults = VisitorStatisticsService::defaults();
            $valid = fn (string $d, string $fallback) => Fields::isDate($d) ? $d : $fallback;
            $this->from = $valid((string) ($values[0] ?? ''), $defaults['from']);
            $this->to = $valid((string) ($values[1] ?? ''), $defaults['to']);

            return;
        }
        if (in_array($key, ['types', 'stages'], true)) {
            $this->{$key} = array_values(array_unique(array_map('strval', $values)));
        }
    }

    protected function sortableKeys(): array
    {
        return ['visitor', ...VisitorStatisticsService::STAGES, 'total'];
    }

    /** The visitors in the chosen order; the report's own order (most visits first) when none is chosen. */
    private function ordered(Collection $rows): Collection
    {
        ['sort' => $key, 'dir' => $dir] = $this->sortFilters();
        if ($key === null) {
            return $rows;
        }
        $value = fn ($r) => $key === 'visitor' ? mb_strtolower($r->name) : ($key === 'total' ? $r->total : $r->stages[$key]);

        return $rows->sortBy($value, SORT_REGULAR, $dir === 'desc')->values();
    }

    /** "all" clears the stages; a group sets them to the group's stages, a second click on the same group clears them. */
    public function selectTab(string $key): void
    {
        $stages = VisitorStatisticsService::GROUPS[$key] ?? null;
        $chosen = array_map('strval', $this->stages);
        sort($chosen);
        $sorted = $stages ?? [];
        sort($sorted);
        $this->stages = $stages === null || $chosen === $sorted ? [] : $stages;
    }

    /** One Excel file of the statistics under the filters on screen (the stage tab included). */
    public function exportTable(string $format): void
    {
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 422);
        // The ticked visitors go through the server-side token; the whole list keeps its plain address.
        $filters = $this->picking() ? [ExportSnapshot::PARAMETER => ExportSnapshot::put((int) auth()->id(), 'visitor-statistics', $this->pickedForFile() + $this->exportFilters())] : array_filter($this->exportFilters());
        $this->redirect(route('visits.statistics.export', ['locale' => app()->getLocale(), 'format' => $format] + $filters));
    }

    protected function exportFilters(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'types' => $this->types, 'stages' => $this->stages, 'cities' => $this->cities];
    }

    public function render(VisitorStatisticsService $statistics): View
    {
        $this->resetErrorBag();
        $input = $this->exportFilters();
        try {
            $filters = VisitorStatisticsService::clean($input);
        } catch (ValidationException $e) {
            $this->addError('from', $e->errors()['from'][0]);
            $filters = VisitorStatisticsService::clean(['types' => $this->types, 'stages' => $this->stages, 'cities' => $this->cities]);
            $filters['invalid'] = true;
        }
        $report = $statistics->report(auth()->user(), $filters);
        if ($filters['invalid'] ?? false) {
            $report['rows'] = collect();
        }

        $report['rows'] = $this->ordered($report['rows']);

        $chosen = array_map('strval', $this->stages);
        sort($chosen);
        $tabs = [$this->plainTab('all', __('hc.list_bar.all'), $report['stageTotals']['total'], $chosen === [])];
        foreach (VisitorStatisticsService::GROUPS as $group => $stages) {
            $sorted = $stages;
            sort($sorted);
            $tabs[] = $this->plainTab($group, __('visits.statistics.groups.'.$group), (int) array_sum(array_map(fn ($s) => $report['stageTotals'][$s], $stages)), $chosen === $sorted);
        }

        return view('livewire.visitor-statistics', $report + ['filters' => $filters, 'listBar' => $this->plainBar([
            'total' => $report['rows']->count(), 'tabs' => $tabs, 'cities' => $this->plainCityMenu($report['cityOptions']),
            'can_export' => $report['canExport'] && ! ($filters['invalid'] ?? false), 'with_search' => false,
        ])]);
    }
}
