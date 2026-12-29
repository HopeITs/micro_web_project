<?php

namespace App\Livewire;

use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\HasPlainListBar;
use App\Services\Papers\PaperLibrary;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * X7 T10d (owner, 4 Dec 2026): the official papers library on the shared list bar: tabs by paper kind with counts, search, cities, multi-choice
 * versions and kinds. The upload form and the hidden originals stay on the page; downloads, removals and restores are the library's own routes.
 * No Excel export: the list is a catalogue of blank forms (no records), and nothing in it needs to leave the page. PaperLibrary rechecks the
 * cities of the account on every round trip. X17.3: drawn with <x-list.plain>; the kind and the version are also filters in the column names.
 */
class PaperLibraryList extends Component
{
    use EasesSearching;
    use HasPlainListBar;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> ids of the cities (the old address carried the city code) */
    #[Url]
    public array $cities = [];

    /** @var list<string> */
    #[Url]
    public array $variants = [];

    /** @var list<string> */
    #[Url]
    public array $groups = [];

    /** Old addresses (?city=ALP, ?variant=) become the equivalent choices once, when the page opens. */
    public function mount(PaperLibrary $library): void
    {
        $query = request()->query();
        if (isset($query['city']) && is_string($query['city'])) {
            $id = $library->cities(auth()->user())->firstWhere('code', $query['city'])?->id;
            $id !== null && $this->cities = [(string) $id];
        }
        if (isset($query['variant']) && is_string($query['variant']) && $query['variant'] !== '') {
            $this->variants = [$query['variant']];
        }
        foreach (['cities', 'variants', 'groups'] as $property) {
            $this->{$property} = array_values(array_unique(array_map('strval', array_filter((array) $this->{$property}, 'is_scalar'))));
        }
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('strval', $this->cities);
        $this->cities = in_array((string) $city, $chosen, true) ? array_values(array_diff($chosen, [(string) $city])) : [...$chosen, (string) $city];
    }

    /** The tab sets the kind filter (a second click, or "all", removes it). */
    public function selectTab(string $key): void
    {
        $this->groups = in_array($key, PaperLibrary::GROUPS, true) && $this->groups !== [$key] ? [$key] : [];
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'cities', 'variants', 'groups']);
    }

    private const PROPS = ['variant' => 'variants', 'group' => 'groups'];

    private function groupLabel(string $group): string
    {
        return Lang::has('papers.groups.'.$group) ? __('papers.groups.'.$group) : $group;
    }

    protected function lastProperties(): array
    {
        return ['search', 'cities', 'variants', 'groups'];
    }

    protected function countMatching(): int
    {
        return count($this->index()['papers']);
    }

    /** The tabs set the kind. */
    protected function tabCondition(): ?string
    {
        return 'group';
    }

    /** The papers under the conditions as they are now. */
    private function index(): array
    {
        $library = app(PaperLibrary::class);
        $account = auth()->user();
        $codes = $library->cities($account)->whereIn('id', array_map('intval', $this->cities))->pluck('code')->all();

        return $library->index($account, ['city' => $codes, 'variant' => $this->variants, 'group' => $this->groups, 'q' => $this->search]);
    }

    protected function plainFilters(): array
    {
        return [
            'variant' => ['label' => __('papers.variant'), 'options' => __('papers.variants')],
            'group' => ['label' => __('papers.kind'), 'options' => collect(PaperLibrary::GROUPS)->mapWithKeys(fn ($g) => [$g => $this->groupLabel($g)])->all()],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $this->{self::PROPS[$key]});
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->{self::PROPS[$key]} = $values;
    }

    /** The columns of the table and the filter in the name of each. */
    private const COLUMN_FILTERS = ['paper' => 'group', 'files' => 'variant'];

    /** "Remove this column's condition" in the menu of a column name. */
    public function setColumnFilter(string $column, string $value = ''): void
    {
        $value === '' && isset(self::COLUMN_FILTERS[$column]) && $this->removeFilter(self::COLUMN_FILTERS[$column]);
    }

    public function render(PaperLibrary $library): View
    {
        $permitted = $library->cities(auth()->user());
        $data = $this->index();
        $en = app()->isLocale('en');
        $cityOptions = $permitted->mapWithKeys(fn ($c) => [(string) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $chosenCities = array_values(array_intersect(array_keys($cityOptions), $this->cities));
        $tabs = [['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => array_sum($data['groupCounts']), 'active' => $this->groups === [], 'tone' => null]];
        foreach (PaperLibrary::GROUPS as $group) {
            if (($data['groupCounts'][$group] ?? 0) > 0) {
                $tabs[] = ['key' => $group, 'label' => $this->groupLabel($group), 'count' => $data['groupCounts'][$group], 'active' => $this->groups === [$group], 'tone' => null];
            }
        }

        $columns = ['paper' => ['label' => __('papers.m_paper')], 'files' => ['label' => __('papers.files_col')]];
        foreach (self::COLUMN_FILTERS as $column => $key) {
            $chosen = $this->plainGet($key);
            $columns[$column]['filter'] = ['field' => $key, 'kind' => 'multi', 'options' => $this->plainFilters()[$key]['options'], 'selected' => $chosen, 'value' => implode(',', $chosen)];
        }

        return view('livewire.paper-library-list', [
            'columns' => $columns,
            'papers' => $data['papers'], 'manage' => $data['manage'], 'grouped' => collect($data['papers'])->groupBy('group'),
            'listBar' => $this->plainBar($tabs, count($data['papers']), $this->search, __('papers.search'), $cityOptions, $chosenCities, false),
        ]);
    }
}
