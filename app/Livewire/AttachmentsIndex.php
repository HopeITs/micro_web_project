<?php

namespace App\Livewire;

use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\OnOneFile;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\AccountAccess;
use App\Services\Attachments\AttachmentService;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The attachments page (M4.11): every file the account may see across its cities, newest first or by a column header. X7 T10b: the
 * shared list bar: tabs = the categories the account holds (with counts), search, cities, multi-choice filters, one Excel export of
 * names and metadata (never contents). Visibility is AttachmentService's: the category grants are unchanged. X17.3: drawn with <x-list.plain>.
 */
class AttachmentsIndex extends Component
{
    use EasesSearching;
    use ExportsPrivately;
    use HasPlainListBar;
    use HasTableSort;
    use OnOneFile;
    use PicksForExcel;
    use WithPagination;

    /** Kept out of the address: it may be a person's name. */
    public string $search = '';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    #[Url(except: '')]
    public string $category = '';

    /** @var list<string> attachment type ids */
    #[Url(as: 'type', except: [])]
    public array $types = [];

    /** @var list<string> project / person */
    #[Url(as: 'owner', except: [])]
    public array $owners = [];

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $id): void
    {
        $this->cities = in_array($id, $this->cities, true) ? array_values(array_diff($this->cities, [$id])) : [...$this->cities, $id];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'file', 'cities', 'category', 'types', 'owners');
        $this->resetPage();
    }

    /** A category tab (a second click on the open tab, or "all", shows every category). */
    public function selectTab(string $key): void
    {
        $this->category = $key === 'all' || $this->category === $key || ! in_array($key, app(AttachmentService::class)->categoryOptions(auth()->user()), true) ? '' : $key;
        $this->resetPage();
    }

    protected function sortableKeys(): array
    {
        return AttachmentService::SORT_KEYS;
    }

    protected function plainFilters(): array
    {
        $service = app(AttachmentService::class);

        return [
            'owners' => ['label' => __('attachments.owner'), 'options' => ['project' => __('attachments.owner_project'), 'person' => __('attachments.owner_person')]],
            'types' => ['label' => __('attachments.type'), 'options' => $service->typeOptions(auth()->user())],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_values(array_map('strval', $key === 'types' ? $this->types : $this->owners));
    }

    protected function plainSet(string $key, array $values): void
    {
        $key === 'types' ? $this->types = $values : $this->owners = $values;
    }

    /** The column names that hold a filter of the list, and which one. */
    private const COLUMN_FILTERS = ['type' => 'types', 'owner' => 'owners', 'city' => 'city'];

    /**
     * The filters in the column names (x-list.column-menu): the same choices as the conditions panel.
     *
     * @param  array<int, string>  $cities  the city menu
     * @return array<string, array<string, mixed>>
     */
    private function columnFilters(array $cities): array
    {
        $lists = array_map(fn (array $f) => $f['options'], $this->plainFilters()) + (count($cities) > 1 ? ['city' => $cities] : []);
        $out = [];
        foreach (self::COLUMN_FILTERS as $column => $field) {
            if (isset($lists[$field])) {
                $chosen = $field === 'city' ? array_map('strval', $this->cities) : $this->plainGet($field);
                $out[$column] = ['field' => $field, 'kind' => 'multi', 'options' => $lists[$field], 'selected' => $chosen, 'value' => implode(',', $chosen)];
            }
        }

        return $out;
    }

    public function toggleColumnValue(string $field, string $value): void
    {
        $field === 'city' ? $this->toggleCity((int) $value) : $this->togglePick($field, $value);
    }

    /** "Remove this column's condition" in the menu of a column name. */
    public function setColumnFilter(string $field, string $value = ''): void
    {
        if ($value !== '' || ! in_array($field, self::COLUMN_FILTERS, true)) {
            return;
        }
        if ($field === 'city') {
            $this->cities = [];
            $this->resetPage();
        } else {
            $this->removeFilter($field);
        }
    }

    /** @return array<string, mixed> the page's filters, as the service reads them */
    private function filters(string $category = ''): array
    {
        return ['q' => $this->search, 'project' => $this->file, 'cities' => array_map('intval', $this->cities), 'category' => $category, 'types' => array_map('intval', $this->types), 'owners' => $this->owners];
    }

    protected function lastProperties(): array
    {
        return ['search', 'cities', 'category', 'types', 'owners'];
    }

    protected function countMatching(): int
    {
        return app(AttachmentService::class)->searchQuery(auth()->user(), $this->exportFilters(), false)->count();
    }

    protected function lastWords(): array
    {
        return [...($this->category === '' ? [] : [__('attachments.categories.'.$this->category)]), ...$this->plainWords()];
    }

    protected function exportTarget(): array
    {
        return ['attachments', 'attachments.export'];
    }

    protected function exportFilters(): array
    {
        $categories = app(AttachmentService::class)->categoryOptions(auth()->user());

        return $this->filters(in_array($this->category, $categories, true) ? $this->category : '') + $this->sortFilters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return $access->cities($account, 'reports.export')->isNotEmpty();
    }

    /** One Excel file with every file the tab, search, cities and filters match (names and details only). */
    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    public function render(AttachmentService $service): View
    {
        $account = auth()->user();
        $categories = $service->categoryOptions($account);
        $category = in_array($this->category, $categories, true) ? $this->category : '';
        $rows = $service->search($account, $this->filters($category) + $this->sortFilters());
        $counts = $service->categoryCounts($account, $this->filters());
        $tabs = [['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => $counts['total'], 'active' => $category === '', 'tone' => null]];
        foreach ($categories as $c) {
            $tabs[] = ['key' => $c, 'label' => __('attachments.categories.'.$c), 'count' => $counts['by_category'][$c] ?? 0, 'active' => $category === $c, 'tone' => null];
        }
        $cityOptions = $service->cityOptions($account);
        $en = app()->isLocale('en');
        $cities = $cityOptions->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();

        return view('livewire.attachments-index', [
            'rows' => $rows,
            'fileOrder' => app(FileOrder::class)->ofQuery($service->searchQuery($account, $this->filters($category) + $this->sortFilters())->select('a.project_id as file_id')),
            'filters' => $this->columnFilters($cities),
            'listBar' => $this->plainBar($tabs, $rows->total(), $this->search, __('attachments.search_placeholder'), $cities, $this->cities, $this->canExportTable()),
        ]);
    }
}
