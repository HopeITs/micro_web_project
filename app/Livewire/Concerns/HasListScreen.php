<?php

namespace App\Livewire\Concerns;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Support\Datasets\ListTitle;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Renderless;

/**
 * X17.2.4: a list that is a page of its own (loans, instalments, purchases) in the look of the data page: everything <x-list.screen> draws
 * around the rows. It brings the list bar, the filters, the columns and the picked rows together; the list keeps its query, `$search`,
 * `$cities` with toggleCity(), clearFilters() and its tabs.
 *
 * The list gives phoneCard() and figureFields(), selects withCurrency() on its rows, and passes listBar() and listScreen() to its view.
 * A row action works on the picked rows when it runs through onPicked(); exportTable() does.
 */
trait HasListScreen
{
    use EasesSearching;
    use HasDatasetColumns {
        exportTable as private exportShownRows;
    }
    use HasListBar;
    use HasSmartFilters;
    use PicksRows;

    public ?string $error = null;

    /** @return array{title: string, sub: list<string>, state: ?string} the columns a phone card is made of, when they are shown */
    abstract protected function phoneCard(): array;

    /** @return list<string> the amounts added up under the table; one the account may not see is left out by the dataset itself */
    abstract protected function figureFields(): array;

    /** The Excel file holds the picked rows, or the whole list when none is picked. */
    public function exportTable(string $format): void
    {
        $this->error = null;
        $this->onPicked(fn () => $this->exportShownRows($format));
    }

    /** @return list<array{label: string, value: string, hint: ?string}> */
    #[Renderless]
    public function pickedFigures(): array
    {
        return $this->picking() ? ($this->onPicked(fn () => $this->figures($this->sums($this->exportQuery()))) ?? []) : [];
    }

    protected function pickScope(): string
    {
        return (string) json_encode([$this->sanitizeFilters($this->filters, false), $this->sanitizeFilters($this->textFilters, true), trim($this->search),
            array_map('intval', $this->cities), property_exists($this, 'tab') ? $this->tab : null]);
    }

    /** The currency of every row as `row_currency`, so an amount is never shown without it. */
    protected function withCurrency(Builder $query): Builder
    {
        return $query->addSelect(DB::raw($this->dataset()->field('currency')->sql.' as row_currency'));
    }

    /**
     * @param  array  $bar  listBar()
     * @param  Collection|null  $sums  sums() of the whole list when the page has them already
     * @param  list<array{label: string, summary: string}>  $said  conditions the filters do not hold (the view of the payment schedule)
     */
    protected function listScreen(LengthAwarePaginator $rows, array $bar, ?Collection $sums = null, array $said = []): array
    {
        $this->keepPicked();
        foreach ($rows->items() as $row) {
            $row->row_currency = (string) $row->row_currency !== '' ? $row->row_currency : __('lists.no_currency');
        }
        $chips = [];
        if (trim($this->search) !== '') {
            $chips[] = ['key' => 'search', 'label' => __('lists.search_chip'), 'summary' => $this->search, 'remove' => "\$set('search', '')", 'edit' => null];
        }
        $filters = array_map(fn (array $f) => ['op' => $f['op'], 'values' => $f['values']], array_column($this->querySpec()->filters, null, 'field'));
        $cities = array_intersect_key($bar['cities'], array_flip($bar['chosen_cities']));
        if ($cities !== []) {
            $filters['city'] = ['op' => 'in', 'values' => array_map('strval', array_keys($cities))];
            $chips[] = ['key' => 'city', 'label' => __('hc.city'), 'summary' => implode(app()->isLocale('en') ? ', ' : '، ', $cities), 'remove' => "setColumnFilter('city', '')", 'edit' => ''];
        }
        foreach ($bar['chips'] as $chip) {
            $chips[] = [...$chip, 'remove' => "removeFilter('{$chip['key']}')", 'edit' => "\$wire.openFilter('{$chip['key']}')"];
        }

        return [
            'title' => ListTitle::make($this->dataset(), $filters, $bar['chips'], $this->search, $said, count($said)),
            'count' => ListTitle::count($this->dataset(), $rows->total()),
            'chips' => $chips,
            // On a calendar the rows are those of one day: an empty day does not mean an empty list.
            'without' => $rows->total() === 0 && ! (method_exists($this, 'onCalendar') && $this->onCalendar()) ? $this->withoutOne($chips, $bar['tabs']) : [],
            'filters' => $this->columnMenus(),
            'card' => $this->card(),
            'currency' => in_array('currency', $this->visibleColumns(), true) ? null : 'row_currency', // the column says it already
            'figures' => [['label' => __('lists.count_label'), 'value' => number_format($rows->total()), 'hint' => null], ...array_slice($this->figures($sums ?? $this->sums($this->exportQuery())), 1)],
        ];
    }

    /** What the button that adds a record needs; null when the account may record in no city. $reads: what the opened page needs too. */
    protected function addButton(string $route, string $capability, array $reads, string $label): ?array
    {
        $account = auth()->user();

        return $account instanceof WebAccount && app(AccountAccess::class)->citiesWithAll($account, [$capability, ...$reads])->isNotEmpty()
            ? ['target' => $route, 'capability' => $capability, 'label' => $label] : null;
    }

    protected function lastProperties(): array
    {
        return array_values(array_diff($this->exportStateProperties(), ['tableSort']));
    }

    protected function countMatching(): int
    {
        return $this->dataset()->countRows($this->exportQuery()->toBase()->reorder());
    }

    protected function cleanLast(): void
    {
        $this->cleanKeptFilters();
    }

    protected function lastCities(): array
    {
        return $this->listBarCities();
    }

    protected function lastWords(): array
    {
        return $this->filterWords();
    }

    /** @return list<string> the search, the cities and the filters as they are now, in words */
    protected function filterWords(): array
    {
        $cities = array_map(fn ($name) => explode(' · ', $name)[0], array_intersect_key($this->listBarCities(), array_flip($this->cities)));
        $chips = $this->filterChips($this->offeredFields(), [...$this->filters, ...$this->textFilters]);

        return [...(trim($this->search) === '' ? [] : [__('lists.search_chip').': '.$this->search]),
            ...($cities === [] ? [] : [__('hc.city').': '.implode(app()->isLocale('en') ? ', ' : '، ', $cities)]),
            ...array_map(fn (array $c) => $c['label'].': '.$c['summary'], $chips)];
    }

    /** @return Collection<int, object> one line per currency: currency, installments (rows) and sum_<field>; currencies are never added together */
    protected function sums(Builder $query): Collection
    {
        $query = $query->toBase()->reorder()->select(DB::raw($this->dataset()->field('currency')->sql.' as figure_currency'))->selectRaw('COUNT(*) as figure_rows');
        foreach ($this->figureFields() as $key) {
            if ($field = $this->dataset()->field($key)) {
                $query->selectRaw("SUM({$field->sql}) as sum_{$key}");
            }
        }

        return $this->dataset()->lean($query->groupBy('figure_currency')->orderBy('figure_currency'))->get();
    }

    /** @return list<array{label: string, value: string, hint: ?string}> the number of rows first, then every amount in every currency */
    protected function figures(Collection $sums): array
    {
        $out = [['label' => __('lists.count_label'), 'value' => number_format((int) $sums->sum('figure_rows')), 'hint' => null]];
        foreach ($this->figureFields() as $key) {
            foreach ($sums as $line) {
                $sum = $line->{'sum_'.$key} ?? null;
                if ($sum !== null && ((string) $line->figure_currency !== '' || (float) $sum !== 0.0)) {
                    $out[] = ['label' => $this->figureLabel($key, $line), 'hint' => null,
                        'value' => number_format((float) $sum, fmod((float) $sum, 1.0) === 0.0 ? 0 : 2).' '.match ((string) $line->figure_currency) {
                            'SYP', 'SP' => __('lists.syp'), '' => __('lists.no_currency'), default => $line->figure_currency,
                        }];
                }
            }
        }

        return $out;
    }

    protected function figureLabel(string $key, object $line): string
    {
        return $this->dataset()->field($key)->label();
    }

    /** columnFilters() with what the menu of a column name fills its boxes with. "Not X" ticks every other value: what is ticked is what the list shows. */
    private function columnMenus(): array
    {
        $active = [...$this->filters, ...$this->textFilters];

        return array_map(function (array $menu) use ($active) {
            $op = (string) ($active[$menu['field']]['op'] ?? '');
            $values = array_map('strval', (array) ($active[$menu['field']]['values'] ?? []));
            $two = $op === 'between' && count($values) === 2;
            if ($op === 'not_in' && $menu['kind'] === 'multi') {
                $menu['selected'] = array_values(array_diff(array_map('strval', array_keys($menu['options'])), $values));
            }

            return [...$menu, 'words' => in_array($op, ['contains', 'in'], true) ? implode(', ', $values) : '', 'from' => $two ? $values[0] : '', 'to' => $two ? $values[1] : ''];
        }, $this->columnFilters());
    }

    /** @return array{title: string, sub: list<string>, state: ?string, all: bool, units: string} phoneCard() kept to the shown columns; all of them once the person chose the columns */
    private function card(): array
    {
        $columns = $this->visibleColumns();
        ['title' => $title, 'sub' => $sub, 'state' => $state] = $this->phoneCard();
        $state = in_array($state, $columns, true) ? $state : null;
        $title = in_array($title, $columns, true) ? $title : (array_values(array_diff($columns, [$state]))[0] ?? $columns[0]);
        $state = $state === $title ? null : $state;
        $sub = array_values(array_diff(array_intersect($sub, $columns), [$title]));

        return ['title' => $title, 'state' => $state, 'all' => $this->tableColumns !== '', 'units' => 'row_currency',
            'sub' => $sub !== [] ? $sub : array_slice(array_values(array_diff($columns, [$title, $state])), 0, 2)];
    }
}
