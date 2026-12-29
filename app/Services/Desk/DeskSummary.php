<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Reports\ReportQuery;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The account's own saved views and reports as live cards on its home page (UX F4, X3). Rules:
 *  - they are the account's own (`saved_views.account_id`), never another account's, shared or not;
 *  - a card counts or ranks only what the account may read now, because the dataset's own city rule is applied again each time.
 */
final class DeskSummary
{
    /** How many saved items the desk shows. */
    public const SAVED_LIMIT = 8;

    /** A saved analysis's card: outer rows and values shown. */
    public const ANALYSIS_ROWS = 5;

    public const ANALYSIS_VALUES = 3;

    public function __construct(private AccountAccess $access) {}

    /** @return list<int> */
    private function ids(WebAccount $account, array $capabilities): array
    {
        return $this->access->citiesWithAll($account, $capabilities)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function locale(): array
    {
        return ['locale' => app()->getLocale()];
    }

    // ------------------------------------------------------------------ saved views and reports

    /**
     * The account's own saved items, default ones first: the first SAVED_LIMIT, then those the account added to its desk itself
     * (`added` in the layout; no pin column: owner schema decision).
     *
     * @return Collection<int, SavedView>
     */
    public function savedItems(WebAccount $account): Collection
    {
        $all = SavedView::query()->where('account_id', $account->id)->orderByDesc('is_default')->orderBy('kind')->orderBy('name')->orderBy('id')->get();
        if ($all->count() <= self::SAVED_LIMIT) {
            return $all->values();
        }
        // The layout is only needed past the limit: what the account added itself shows too.
        $layout = json_decode((string) DB::table('desk_layouts')->where('account_id', $account->id)->value('layout'), true);
        $added = [];
        foreach (is_array($layout) ? $layout : [] as $item) {
            if (($item['added'] ?? false) === true && str_starts_with((string) ($item['key'] ?? ''), 'saved:')) {
                $added[] = (int) substr($item['key'], 6);
            }
        }

        return $all->take(self::SAVED_LIMIT)->merge($all->slice(self::SAVED_LIMIT)->whereIn('id', $added))->values();
    }

    public function savedTotal(WebAccount $account): int
    {
        return SavedView::query()->where('account_id', $account->id)->count();
    }

    /**
     * One live card per saved item. Each is ['id', 'kind', 'name', 'default', 'href', 'count' (view), 'rows' (report: label, value, share 0-100), 'unit',
     * 'tables' (saved analysis: analysisTables())]; what cannot be worked out now (no access, a field that no longer exists) is null.
     *
     * @param  list<int>|null  $only  work out these items only
     * @return list<array<string, mixed>>
     */
    public function savedCards(WebAccount $account, ?array $only = null): array
    {
        return $this->savedItems($account)->when($only !== null, fn ($items) => $items->whereIn('id', $only)->values())->map(function (SavedView $item) use ($account) {
            $card = ['id' => $item->id, 'kind' => $item->kind, 'name' => $item->name, 'default' => (bool) $item->is_default, 'dataset' => $item->dataset,
                'href' => $this->itemHref($item), 'count' => null, 'rows' => null, 'currency' => null,
                'analysis' => $item->kind === 'report' && is_array($item->spec['analyze'] ?? null), 'tables' => null];
            $dataset = DatasetRegistry::find($item->dataset);
            if ($dataset === null) {
                return $card; // the search and statistics pages keep their own view format: they open, they are not counted here
            }
            try {
                if ($card['analysis']) {
                    $card['tables'] = $this->analysisTables($account, $dataset, $item);
                } elseif ($item->kind === 'report') {
                    $this->reportRows($account, $dataset, $item, $card);
                } else {
                    $card['count'] = $this->viewCount($account, $dataset, $item);
                }
            } catch (InvalidQuerySpec) {
                // A stored item that no longer fits its dataset still opens; the page tells what was dropped.
            }

            return $card;
        })->all();
    }

    private function viewCount(WebAccount $account, Dataset $dataset, SavedView $item): ?int
    {
        $cities = $this->ids($account, $dataset->viewCapabilities());
        if ($cities === []) {
            return null;
        }
        $spec = QuerySpec::fromArray(['filters' => is_array($item->spec['filters'] ?? null) ? $item->spec['filters'] : []])->validate($dataset);
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities);
        $spec->apply($query, $dataset, [], false);

        return $query->count();
    }

    /**
     * The small table of a saved analysis («تحليل»): per currency, the five first outer rows in the analysis's own order (else the
     * largest by its first value) and the total of every row, for the first ANALYSIS_VALUES values. The numbers are ReportQuery::table()'s
     * over the cities the account may read now; nothing is added up here.
     *
     * @return list<array{currency: ?string, heads: list<string>, rows: list<array{label: string, values: list<string>}>, total: list<string>}>
     */
    private function analysisTables(WebAccount $account, Dataset $dataset, SavedView $item): array
    {
        $extra = $item->spec['analyze'];
        $table = app(ReportQuery::class)->table($account, $dataset, ReportSpec::fromArray($item->spec))
            ->sorted(is_string($extra['sort'] ?? null) && $extra['sort'] !== '' ? $extra['sort'] : null,
                is_string($extra['dir'] ?? null) ? $extra['dir'] : 'desc', self::ANALYSIS_ROWS);
        $format = function (array $pair): string {
            $n = $pair['pct'] ?? $pair['value'];

            return $n === null ? '—' : number_format($n, fmod(round($n, 2), 1.0) === 0.0 ? 0 : 2).($pair['pct'] === null ? '' : '%');
        };
        $out = [];
        foreach (array_keys($table->slices) as $slice) {
            $pivot = $table->pivot($slice);
            $measures = array_slice($pivot['measures'], 0, self::ANALYSIS_VALUES);
            $values = fn (array $cells) => array_map(fn (array $m) => $format($cells[$m['key']]), $measures);
            $rows = array_values(array_filter($pivot['rows'], fn (array $row) => $row['level'] === 1));
            $out[] = ['currency' => $pivot['currency'], 'heads' => array_column($measures, 'label'),
                'rows' => array_map(fn (array $row) => ['label' => (string) $row['label'], 'values' => $values($row['total'])], $rows),
                'total' => $values($pivot['grand'])];
        }

        return $out;
    }

    /** Fills the top five rows of the report, by size, with their share of the largest. */
    private function reportRows(WebAccount $account, Dataset $dataset, SavedView $item, array &$card): void
    {
        $spec = ReportSpec::fromArray(is_array($item->spec) ? $item->spec : []);
        $result = app(ReportQuery::class)->run($account, $dataset, $spec);
        if ($result->isEmpty()) {
            $card['rows'] = [];

            return;
        }
        $pivot = $result->pivot(0);
        $rows = collect($pivot['rows'])->filter(fn ($row) => $row['total'] !== null)->sortByDesc('total')->take(5)->values();
        $max = (float) ($rows->max('total') ?: 0);
        $card['currency'] = $pivot['currency'];
        $card['unit'] = $result->measureLabel();
        $card['rows'] = $rows->map(fn ($row) => ['label' => (string) $row['label'], 'value' => (float) $row['total'], 'share' => $max > 0 ? (int) round($row['total'] / $max * 100) : 0])->all();
    }

    /** The page that opens the item, with its filters in the address when they can travel there (ids, codes, numbers and dates only). */
    private function itemHref(SavedView $item): string
    {
        $locale = $this->locale();
        $dataset = DatasetRegistry::find($item->dataset);
        if ($dataset === null) {
            return route('explore.index', $locale);
        }
        $spec = is_array($item->spec) ? $item->spec : [];
        if ($item->kind === 'report' && is_array($spec['analyze'] ?? null)) {
            return route('analyze', $locale + ['view' => $item->id]); // the workbench reads the view by its id
        }
        $filters = [];
        foreach (is_array($spec['filters'] ?? null) ? $spec['filters'] : [] as $filter) {
            $field = is_array($filter) && is_string($filter['field'] ?? null) ? $dataset->field($filter['field']) : null;
            if ($field === null || $field->type === 'text' || $field->sensitive) {
                $filters = null; // a name or national number never goes in an address: the page opens without this item's filters
                break;
            }
            $filters[$filter['field']] = ['op' => (string) ($filter['op'] ?? ''), 'values' => array_map('strval', array_values((array) ($filter['values'] ?? [])))];
        }
        $filters ??= [];

        if ($item->kind === 'report') {
            $rows = $spec['rows'] ?? null;
            $columns = $spec['columns'] ?? null;
            $measure = $spec['measure'] ?? null;
            // X6.4: a summary opens the quick summary under Reports (as a chart when it was saved as one); a list saved with this
            // kind on the data page opens there.
            $shown = $spec['explore_view'] ?? 'pivot';
            $query = $locale + ['ds' => $item->dataset, 'v' => $shown === 'chart' ? 'chart' : '', 'rows' => is_array($rows) ? (string) ($rows['field'] ?? '') : (string) $rows, 'rg' => is_array($rows) ? (string) ($rows['grain'] ?? '') : '',
                'pc' => is_array($columns) ? (string) ($columns['field'] ?? '') : (string) $columns, 'cg' => is_array($columns) ? (string) ($columns['grain'] ?? '') : '',
                'm' => is_array($measure) ? (string) ($measure['type'] ?? 'count') : (string) ($measure ?: 'count'), 'mf' => is_array($measure) ? (string) ($measure['field'] ?? '') : ''];

            return route($shown === 'list' ? 'explore.index' : 'analyze', array_filter($query, fn ($v) => $v !== '') + ($filters === [] ? [] : ['f' => $filters]));
        }

        $query = $locale;
        foreach ($filters as $key => $filter) {
            $param = $dataset->listParams()[$key] ?? null;
            if ($param !== null && $filter['op'] === 'in' && $filter['values'] !== []) {
                $query[$param[0]] = $param[1] ? $filter['values'] : $filter['values'][0];
                unset($filters[$key]);
            }
        }
        $filters === [] || $query['f'] = $filters;

        return route((string) $dataset->listRoute(), $query);
    }
}
