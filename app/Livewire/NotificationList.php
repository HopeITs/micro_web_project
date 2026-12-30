<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Services\Staff\NotificationInboxService;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The notification box (X7 T10b): the same unseen notices as before, live, on the shared list bar. Tabs = the kinds (with counts), search
 * (kept out of the address, it may be a name), cities, multi-choice filters (kinds, senders) and one Excel export. The old links
 * (?kind=visit&cities[]=1&sort=date) still work. Marking seen goes through NotificationInboxService::markSeen, as before.
 */
class NotificationList extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;
    use HasTableSort;
    use WithPagination;

    public string $search = '';

    /** @var list<string>|string a single value is what an old link carries */
    #[Url(as: 'kind', except: [])]
    public array|string $kind = [];

    /** @var list<int> */
    #[Url(as: 'cities', except: [])]
    public array $cities = [];

    /** @var list<string> sender account ids */
    public array $senders = [];

    /** @var list<string> notice ids ticked for "mark as seen" */
    public array $selected = [];

    public ?string $notice = null;

    public function updated(string $property): void
    {
        if ($property !== 'selected' && ! str_starts_with($property, 'selected.')) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    public function toggleCity(int $id): void
    {
        $this->cities = in_array($id, array_map('intval', $this->cities), true) ? array_values(array_diff(array_map('intval', $this->cities), [$id])) : [...array_map('intval', $this->cities), $id];
        $this->resetPage();
        $this->selected = [];
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'cities', 'senders', 'selected');
        $this->kind = [];
        $this->resetPage();
    }

    /** A kind tab; a second click on the open tab, or "all", shows every kind. */
    public function selectTab(string $key): void
    {
        $this->kind = $key === 'all' || $this->plainGet('kind') === [$key] || ! in_array($key, NotificationInboxService::KINDS, true) ? [] : [$key];
        $this->selected = [];
        $this->resetPage();
    }

    public function markSeen(NotificationInboxService $inbox): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->selected), fn ($id) => $id > 0)));
        if ($ids === []) {
            return;
        }
        $this->notice = __('staff.notifications.marked', ['count' => $inbox->markSeen(auth()->user(), $ids)]);
        $this->selected = [];
        $this->resetPage();
    }

    /** Ticks every notice the tab, search, cities and filters match, all pages (up to SELECT_LIMIT). */
    public function selectAll(NotificationInboxService $inbox): void
    {
        $this->selected = array_map('strval', $inbox->matchingIds(auth()->user(), $this->filters() + $this->sortFilters()));
    }

    protected function sortableKeys(): array
    {
        return NotificationInboxService::SORT_KEYS;
    }

    /** "Remove" in a column's own menu. */
    public function setColumnFilter(string $key, string $value = ''): void
    {
        $value === '' && $this->removeFilter($key);
    }

    protected function plainFilters(): array
    {
        return [
            'kind' => ['label' => __('staff.notifications.kind'), 'options' => collect(NotificationInboxService::KINDS)->mapWithKeys(fn ($k) => [$k => __('staff.notifications.kinds.'.$k)])->all()],
            'senders' => ['label' => __('staff.notifications.sent_by'), 'options' => app(NotificationInboxService::class)->senders(auth()->user())],
        ];
    }

    protected function plainGet(string $key): array
    {
        $value = $key === 'kind' ? $this->kind : $this->senders;

        return array_values(array_map('strval', array_filter((array) $value, fn ($v) => (string) $v !== '')));
    }

    protected function plainSet(string $key, array $values): void
    {
        $key === 'kind' ? $this->kind = $values : $this->senders = $values;
        $this->selected = [];
    }

    /** @return array<string, mixed> */
    private function filters(bool $withKind = true): array
    {
        return ['q' => mb_substr($this->search, 0, 100), 'cities' => array_map('intval', $this->cities), 'kind' => $withKind ? array_values(array_intersect(NotificationInboxService::KINDS, $this->plainGet('kind'))) : [],
            'senders' => array_map('intval', $this->senders)];
    }

    protected function exportTarget(): array
    {
        return ['notifications', 'notifications.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters() + $this->sortFilters();
    }

    public function canExportTable(): bool
    {
        return app(NotificationInboxService::class)->cities(auth()->user())->isNotEmpty();
    }

    /** One Excel file with every notice the tab, search, cities and filters match. */
    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    public function render(NotificationInboxService $inbox): View
    {
        $account = auth()->user();
        $data = $inbox->inbox($account, $this->filters() + $this->sortFilters());
        $counts = $inbox->kindCounts($account, $this->filters(false));
        $active = $this->plainGet('kind');
        $tabs = [['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => $counts['total'], 'active' => $active === [], 'tone' => null]];
        foreach (NotificationInboxService::KINDS as $kind) {
            $count = $counts['by_kind'][$kind] ?? 0;
            // Kinds with nothing in the box stay hidden, unless that kind is the open tab.
            if ($count > 0 || in_array($kind, $active, true)) {
                $tabs[] = ['key' => $kind, 'label' => __('staff.notifications.kinds.'.$kind), 'count' => $count, 'active' => $active === [$kind], 'tone' => null];
            }
        }
        $en = app()->isLocale('en');
        $cities = $data['cities']->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();

        return view('livewire.notification-list', $data + ['fileOrder' => app(FileOrder::class)->ofQuery($data['order']), 'listBar' => $this->plainBar($tabs, $data['rows']->total(), $this->search, __('tables.notifications_placeholder'), $cities, $this->cities, $this->canExportTable())]);
    }
}
