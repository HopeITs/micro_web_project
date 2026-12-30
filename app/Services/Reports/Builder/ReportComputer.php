<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\NumberFormat;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportTable;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\MoneyAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * X6.3 R3a: turns a report definition (ReportDefinition: the author's pages) into a computed ReportDocument for one viewer.
 *
 *   $scope = $computer->scope($account, ['cities' => [1, 2], 'year_from' => 2020, 'year_to' => 2024], export: false);
 *   $document = $computer->compute($account, $scope, $pages, 'ar', 'My report');
 *
 * - Every data block runs through the engine (ReportQuery::table()) inside the scope's cities AND the cities where the viewer holds
 *   the source's view capabilities (plus its export capabilities when the result is a file). A block covering fewer cities says so.
 * - The years are request years: every source keeps the rows of the projects requested in them (one plain query on the projects table,
 *   projectsInYears(), through Dataset::narrowToProjects()); a source not tied to projects says in the document that it counts every
 *   year. Years that hold every dated project narrow nothing and are not applied (yearsCoverAll()); otherwise a people or family
 *   source says that people tied to no project of those years are not counted.
 * - A block the viewer may not see, an empty or an unresolvable one becomes a short note, never an error.
 * - Money is never added across currencies: a money table, chart or card comes once per currency.
 * - The cover states the cities and years actually used.
 */
final class ReportComputer
{
    /** @var array<string, array{0: ?ReportTable, 1: list<string>, 2: ?Dataset}> */
    private array $cache = [];

    private int $charts = 0;

    /** Whether the report's years hold every project of its cities (null: not asked yet in this computation). */
    private ?bool $yearsCover = null;

    private int $dataElements = 0;

    private int $cells = 0;

    /** @var array<int, string> */
    private array $cityNames = [];

    public function __construct(
        private ReportQuery $query,
        private ReportStore $store,
        private AccountAccess $access,
        private ReportDefinition $definition,
    ) {}

    /**
     * The cities and years a report covers for the account: the chosen cities it may see (none chosen: all it may see), narrowed to
     * those where it holds reports.export when the result is a file. The years in order.
     *
     * @param  array{cities?: list<int|string>, year_from?: int|string|null, year_to?: int|string|null}  $params
     * @return array{cities: list<int>, chosen: bool, year_from: ?int, year_to: ?int, export: bool}
     */
    public function scope(WebAccount $account, array $params, bool $export = false): array
    {
        $visible = $this->store->cities($account);
        $chosen = array_values(array_unique(array_map('intval', array_filter((array) ($params['cities'] ?? []), 'is_numeric'))));
        $cities = $chosen === [] ? $visible : array_values(array_intersect($visible, $chosen));
        if ($export) {
            $exporting = $this->access->citiesWithAll($account, ['reports.export'])->pluck('id')->map(fn ($id) => (int) $id)->all();
            $cities = array_values(array_intersect($cities, $exporting));
        }
        sort($cities);
        $year = fn (mixed $v) => is_numeric($v) && (int) $v >= ReportStore::FIRST_YEAR && (int) $v <= ReportStore::LAST_YEAR ? (int) $v : null;
        [$from, $to] = [$year($params['year_from'] ?? null), $year($params['year_to'] ?? null)];
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return ['cities' => $cities, 'chosen' => $chosen !== [], 'year_from' => $from, 'year_to' => $to, 'export' => $export];
    }

    /**
     * @param  array{cities: list<int>, chosen: bool, year_from: ?int, year_to: ?int, export: bool}  $scope  from scope()
     * @param  list<array<string, mixed>>  $pages  a ReportDefinition
     *
     * @throws ValidationException when the pages are not a valid definition
     */
    public function compute(WebAccount $account, array $scope, array $pages, string $locale, ?string $title = null): ReportDocument
    {
        $locale = in_array($locale, ReportDocument::LOCALES, true) ? $locale : 'ar';
        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            $this->definition->validate($pages);
            $this->cache = [];
            $this->traces = [];
            $this->yearsCover = null;
            $this->charts = $this->dataElements = $this->cells = 0;
            $this->cityNames = DB::table('cities')->whereIn('id', $scope['cities'] ?: [0])->orderBy('id')->get(['id', 'name_ar', 'name_en'])
                ->mapWithKeys(fn ($c) => [(int) $c->id => $locale === 'en' && (string) $c->name_en !== '' ? $c->name_en : $c->name_ar])->all();

            $numbers = [];
            $out = [];
            foreach ($pages as $p => $page) {
                if ($page['type'] === 'cover') {
                    $out[] = ['type' => 'cover', 'title' => $page['title'], 'subtitle' => $this->coverLine($scope, $page['subtitle'] ?? null)];
                } elseif ($page['type'] === 'contents') {
                    $out[] = array_filter(['type' => 'contents', 'title' => $page['title'] ?? null], fn ($v) => $v !== null);
                } else {
                    $elements = [];
                    foreach ($page['items'] as $i => $item) {
                        array_push($elements, ...$this->item($account, $scope, $item, "p{$p}i{$i}", $numbers));
                    }
                    foreach (array_chunk($elements, Limits::ELEMENTS_PER_PAGE) ?: [[]] as $n => $chunk) {
                        $out[] = ['type' => 'page', 'title' => $n === 0 ? $page['title']
                            : mb_substr(trans('report_doc.continued', ['title' => $page['title']], $locale), 0, Limits::TITLE), 'elements' => $chunk];
                    }
                }
            }
            foreach ($pages as $page) {
                $title ??= $page['type'] === 'contents' ? null : $page['title'];
            }

            return ReportDocument::fromArray([
                'title' => mb_substr($title === null || trim($title) === '' ? __('report_compute.untitled') : $title, 0, Limits::TITLE),
                'subtitle' => $this->coverLine($scope, null),
                'locale' => $locale,
                'numbers' => $numbers,
                'pages' => $out,
            ]);
        } finally {
            app()->setLocale($previous);
        }
    }

    // ---------------------------------------------------------------- items

    /**
     * @param  array<string, string|int|float>  $numbers  the document's live numbers, filled here
     * @return list<array<string, mixed>> the document elements of one item
     */
    private function item(WebAccount $account, array $scope, array $item, string $prefix, array &$numbers): array
    {
        return match ($item['type']) {
            'section' => [['type' => 'section', 'title' => $item['title']]],
            'note' => $this->note($account, $scope, $item, $prefix, $numbers),
            'text' => $this->text($account, $scope, $item, $prefix, $numbers),
            'cards' => isset($item['data']) ? $this->rowCards($account, $scope, $item) : $this->cards($account, $scope, $item),
            'table' => $this->table($account, $scope, $item),
            'chart' => $this->chart($account, $scope, $item),
        };
    }

    private function note(WebAccount $account, array $scope, array $item, string $prefix, array &$numbers): array
    {
        [$text, $notes] = $this->withNumbers($account, $scope, [$item['text']], $item['numbers'] ?? [], $prefix, $numbers);

        return [['type' => 'note', 'text' => $text[0]], ...$this->notes($notes)];
    }

    private function text(WebAccount $account, array $scope, array $item, string $prefix, array &$numbers): array
    {
        if (isset($item['blocks'])) {
            [$lines, $notes] = $this->withNumbers($account, $scope, array_column($item['blocks'], 'text'), $item['numbers'] ?? [], $prefix, $numbers);
            $blocks = [];
            foreach ($item['blocks'] as $i => $block) {
                $blocks[] = ['kind' => $block['kind'], 'text' => $lines[$i]];
            }

            return [['type' => 'text', 'blocks' => $blocks], ...$this->notes($notes)];
        }
        $paragraphs = $item['paragraphs'] ?? [];
        $bullets = $item['bullets'] ?? [];
        [$lines, $notes] = $this->withNumbers($account, $scope, [...$paragraphs, ...$bullets], $item['numbers'] ?? [], $prefix, $numbers);

        return [array_filter([
            'type' => 'text',
            'paragraphs' => array_slice($lines, 0, count($paragraphs)),
            'bullets' => array_slice($lines, count($paragraphs)),
        ], fn ($v) => $v !== []), ...$this->notes($notes)];
    }

    /**
     * Resolves an item's numbers into the document's numbers under keys of their own (two items may use the same key).
     *
     * @param  list<string>  $lines
     * @return array{0: list<string>, 1: list<string>}
     */
    private function withNumbers(WebAccount $account, array $scope, array $lines, array $defined, string $prefix, array &$numbers): array
    {
        $notes = [];
        foreach ($defined as $number) {
            [$value, $more] = $this->reference($account, $scope, $number);
            $numbers["{$prefix}.{$number['key']}"] = $value ?? __('report_compute.no_value');
            array_push($notes, ...$more);
        }
        $lines = array_map(fn (string $line) => (string) preg_replace('/\{\{n:([a-z][a-z0-9_]*)\}\}/', '{{n:'.$prefix.'.$1}}', $line), $lines);

        return [$lines, $notes];
    }

    private function cards(WebAccount $account, array $scope, array $item): array
    {
        $cards = [];
        $hidden = false;
        $notes = [];
        foreach ($item['cards'] as $card) {
            [$value, $more] = $this->reference($account, $scope, $card, false);
            if ($value === null && $more !== []) {
                $hidden = true;

                continue;
            }
            array_push($notes, ...$more);
            $cards[] = ['value' => $value ?? __('report_compute.no_value'), 'label' => $card['label']];
        }
        if ($hidden) {
            $notes[] = __('report_compute.cards_hidden');
        }

        return [...($cards === [] ? [] : [['type' => 'cards', 'cards' => $cards]]), ...$this->notes($notes)];
    }

    /** One card per row of the data (per currency for money). */
    private function rowCards(WebAccount $account, array $scope, array $item): array
    {
        [$table, $notes] = $this->run($account, $scope, $item['data']);
        if ($table === null || $table->isEmpty()) {
            return $this->notes($table === null ? $notes : [...$notes, __('report_compute.no_data')]);
        }
        $measure = $item['measure'] ?? $table->measures[0]['key'];
        $cards = [];
        foreach (array_keys($table->slices) as $s) {
            $pivot = $table->pivot($s);
            foreach ($pivot['rows'] as $row) {
                $label = $table->byCurrency() ? __('report_compute.in_currency', ['label' => $row['label'], 'currency' => $pivot['currency']]) : $row['label'];
                $cards[] = ['value' => self::number($row['total'][$measure]['value'] ?? 0) ?? 0, 'label' => mb_substr($label, 0, Limits::LABEL)];
            }
        }
        if (count($cards) > Limits::CARDS) {
            $notes[] = __('report_compute.truncated_rows', ['rows' => Limits::CARDS]);
            $cards = array_slice($cards, 0, Limits::CARDS);
        }

        if (! $table->byCurrency()) {
            $this->trace($item['data'], $table, null, array_slice(array_column($table->pivot(0)['rows'], 'key'), 0, count($cards)), [[null, $measure, false]], 0);
        }

        return [['type' => 'cards', 'cards' => $cards], ...$this->notes($notes)];
    }

    /** @return list<string> the paid, left and overdue fields of a source that read nothing in the report's cities for this account (MoneyAccess) */
    private function hiddenMoney(WebAccount $account, array $scope, Dataset $dataset): array
    {
        $money = array_keys(array_filter($dataset->keepingHidden()->fields(), fn ($field) => $field->money));

        return $money === [] || array_intersect($scope['cities'], MoneyAccess::cities($account)) === [] ? $money : $dataset->hiddenKeys();
    }

    /**
     * A table without the values that read a money field the account may not see: the other values stay, under the keys they had. When
     * nothing would be left, or its rows, columns or conditions need such a field, it stays whole and run() refuses it: the same title
     * over other rows would say something else.
     *
     * @return array{0: array, 1: list<string>} the item and its notes
     */
    private function withoutHidden(WebAccount $account, array $scope, array $item): array
    {
        $hidden = $this->hiddenMoney($account, $scope, DatasetRegistry::find((string) $item['data']['source']));
        $kept = [];
        foreach (array_values($item['data']['measures']) as $i => $m) {
            $reads = [$m['field'] ?? null, ...array_column([...($m['filters'] ?? []), ...Conditions::filters($m['where'] ?? null)], 'field')];
            if (array_intersect($reads, $hidden) === []) {
                $kept[] = [...$m, 'key' => ($m['key'] ?? '') === '' ? 'm'.($i + 1) : $m['key']];
            }
        }
        if ($kept === [] || count($kept) === count($item['data']['measures'])) {
            return [$item, []];
        }
        $item['data']['measures'] = $kept;
        if (isset($item['sort']) && $item['sort']['by'] !== ReportDefinition::SORT_LABEL && ! in_array($item['sort']['by'], array_column($kept, 'key'), true)) {
            unset($item['sort']);
        }

        return [$item, [__('report_compute.money_dropped')]];
    }

    private function table(WebAccount $account, array $scope, array $item): array
    {
        [$item, $dropped] = $this->withoutHidden($account, $scope, $item);
        [$table, $notes] = $this->run($account, $scope, $item['data']);
        $notes = $table === null ? $notes : [...$notes, ...$dropped];
        if ($table === null || $table->isEmpty()) {
            return $this->notes($table === null ? $notes : [...$notes, __('report_compute.no_data')]);
        }
        $out = [];
        // X5.7: one label column per row field; an outer value's subtotal row names it in its own column.
        $rowHeads = array_map(fn (array $level) => $this->dimensionLabel($table->dataset, $level['field']), $table->spec->rowLevels($table->dataset));
        $labelColumns = count($rowHeads);
        foreach (array_keys($table->slices) as $s) {
            $pivot = self::sorted($table->pivot($s, isset($item['sort'])), $item['sort'] ?? null);
            $measures = $pivot['measures'];
            $headers = $rowHeads;
            $formats = array_fill(0, $labelColumns, 'auto');
            $pick = [];
            $add = function (string $header, ?string $col, string $measure, bool $pct) use (&$headers, &$formats, &$pick) {
                $headers[] = $header;
                $formats[] = $pct ? 'percent' : 'auto';
                $pick[] = [$col, $measure, $pct];
            };
            $several = count($measures) > 1;
            $truncated = false;
            if ($table->hasColumns) {
                foreach ($pivot['cols'] as $col) {
                    foreach ($measures as $m) {
                        $add($several ? $col['label'].' · '.$m['label'] : $col['label'], $col['key'], $m['key'], false);
                        if ($m['percent'] !== null) {
                            $add(__('report_compute.percent_header', ['measure' => $several ? $col['label'].' · '.$m['label'] : $col['label']]), $col['key'], $m['key'], true);
                        }
                    }
                }
                foreach ($measures as $m) {
                    $add($several ? __('report_builder.total').' · '.$m['label'] : __('report_builder.total'), null, $m['key'], false);
                }
                // Keep the row labels and the totals; drop the columns that do not fit.
                $totals = count($measures);
                if (count($headers) > Limits::TABLE_COLUMNS) {
                    $keep = Limits::TABLE_COLUMNS - $labelColumns - $totals;
                    $headers = [...array_slice($headers, 0, $labelColumns), ...array_slice($headers, $labelColumns, $keep), ...array_slice($headers, -$totals)];
                    $formats = [...array_slice($formats, 0, $labelColumns), ...array_slice($formats, $labelColumns, $keep), ...array_slice($formats, -$totals)];
                    $pick = [...array_slice($pick, 0, $keep), ...array_slice($pick, -$totals)];
                    $truncated = true;
                }
            } else {
                foreach ($measures as $m) {
                    $add($m['label'], null, $m['key'], false);
                    if ($m['percent'] !== null) {
                        $add(__('report_compute.percent_header', ['measure' => $m['label']]), null, $m['key'], true);
                    }
                }
                $headers = array_slice($headers, 0, Limits::TABLE_COLUMNS);
                $formats = array_slice($formats, 0, Limits::TABLE_COLUMNS);
                $pick = array_slice($pick, 0, Limits::TABLE_COLUMNS - $labelColumns);
            }
            $cell = function (array $source, ?string $col, string $measure, bool $pct) {
                $pair = $col === null ? ($source['total'] ?? $source) : ($source['cells'][$col] ?? null);
                $value = $pair[$measure] ?? null;

                return self::number($value === null ? null : ($pct ? $value['pct'] : $value['value']));
            };
            $rows = [];
            foreach ($pivot['rows'] as $row) {
                $labels = array_fill(0, $labelColumns, '');
                foreach ($row['labels'] as $n => $label) {
                    $labels[$n] = mb_substr($row['subtotal'] && $n === count($row['labels']) - 1 ? __('report_compute.subtotal', ['label' => $label]) : $label, 0, Limits::LABEL);
                }
                $rows[] = [...$labels, ...array_map(fn ($p) => $cell($row, ...$p), $pick)];
            }
            $grand = ['total' => $pivot['grand'], 'cells' => $pivot['colTotals']];
            $total = ($item['total'] ?? true) ? [__('report_builder.total'), ...array_fill(0, $labelColumns - 1, ''), ...array_map(fn ($p) => $cell($grand, ...$p), $pick)] : null;
            if (! $this->room(false, count($headers) * (count($rows) + 2))) {
                return $this->notes([...$notes, __('report_compute.too_many')]);
            }
            $out[] = array_filter([
                'type' => 'table',
                'title' => $this->title($item['title'] ?? null, $pivot['currency']),
                'headers' => $headers,
                'rows' => $rows,
                'total' => $total,
                'formats' => $formats,
            ], fn ($v) => $v !== null);
            $this->trace($item['data'], $table, $pivot['currency'], array_column($pivot['rows'], 'key'), $pick, $labelColumns);
            if ($pivot['truncated']) {
                $notes[] = __('report_compute.truncated_rows', ['rows' => ReportQuery::MAX_ROWS]);
            }
            if ($truncated) {
                $notes[] = __('report_compute.truncated_columns');
            }
        }

        return [...$out, ...$this->notes(array_values(array_unique($notes)))];
    }

    private function chart(WebAccount $account, array $scope, array $item): array
    {
        [$table, $notes] = $this->run($account, $scope, $item['data']);
        if ($table === null || $table->isEmpty()) {
            return $this->notes($table === null ? $notes : [...$notes, __('report_compute.no_data')]);
        }
        $percent = (bool) ($item['percent'] ?? false);
        $out = [];
        foreach (array_keys($table->slices) as $s) {
            $pivot = self::sorted($table->pivot($s, isset($item['sort'])), $item['sort'] ?? null);
            $kind = $item['chart'];
            $max = $kind === 'pie' ? Limits::PIE_CATEGORIES : Limits::CATEGORIES;
            $rows = $pivot['rows'];
            if (count($rows) > $max) {
                $rows = array_slice($rows, 0, $max);
                $notes[] = __('report_compute.truncated_categories', ['count' => $max]);
            }
            $first = $pivot['measures'][0];
            $value = fn (?array $pair) => $pair === null ? null : self::number($percent ? ($pair['pct'] ?? null) : $pair['value']);
            $series = [];
            if ($kind === 'pie') {
                $series[] = ['name' => $first['label'], 'values' => array_map(fn ($r) => $value($r['total'][$first['key']] ?? null) ?? 0, $rows)];
            } elseif ($table->hasColumns) {
                foreach (array_slice($pivot['cols'], 0, Limits::SERIES) as $col) {
                    $series[] = ['name' => mb_substr($col['label'], 0, Limits::LABEL),
                        'values' => array_map(fn ($r) => $value($r['cells'][$col['key']][$first['key']] ?? null), $rows)];
                }
            } else {
                foreach (array_slice($pivot['measures'], 0, Limits::SERIES) as $m) {
                    $series[] = ['name' => $m['label'], 'values' => array_map(fn ($r) => $value($r['total'][$m['key']] ?? null), $rows)];
                }
            }
            if ($kind === 'pie' && min($series[0]['values']) < 0) {
                $kind = 'bar';
            }
            if (! $this->room(true, (count($rows) + 1) * (count($series) + 1))) {
                return $this->notes([...$notes, __('report_compute.too_many')]);
            }
            $out[] = array_filter([
                'type' => 'chart',
                'kind' => $kind,
                'title' => $this->title($item['title'] ?? null, $pivot['currency']),
                'category_label' => mb_substr($this->dimensionLabel($table->dataset, $table->spec->rows), 0, Limits::LABEL),
                'categories' => array_map(fn ($r) => mb_substr($r['label'], 0, Limits::LABEL), $rows),
                'series' => $series,
                'format' => $percent ? 'percent' : 'auto',
            ], fn ($v) => $v !== null);
        }

        return [...$out, ...$this->notes(array_values(array_unique($notes)))];
    }

    // ---------------------------------------------------------------- data

    /**
     * One value of a data definition (ReportDefinition "ref"): text for a live number, a number or text for a card; null when it cannot be read.
     *
     * @return array{0: string|int|float|null, 1: list<string>}
     */
    private function reference(WebAccount $account, array $scope, array $ref, bool $asText = true): array
    {
        [$table, $notes] = $this->run($account, $scope, $ref['data']);
        if ($table === null) {
            return [null, $notes];
        }
        $measure = $ref['measure'] ?? $table->measures[0]['key'];
        $type = collect($table->measures)->firstWhere('key', $measure)['type'] ?? 'count';
        $show = $ref['show'] ?? 'value';
        if ($table->isEmpty()) {
            $zero = in_array($type, ['count', 'distinct', 'share', 'persons', 'families'], true) && $show !== 'label';

            return [$zero ? ($asText ? '0' : 0) : null, $notes];
        }
        $row = $ref['row'] ?? null;
        if ($row === ReportDefinition::TOP) {
            $row = null;
            $best = null;
            foreach ($table->pivot(0, true)['rows'] as $r) {
                $v = $r['total'][$measure]['value'] ?? null;
                if ($r['key'] !== '' && $v !== null && ($best === null || $v > $best)) {
                    [$best, $row] = [$v, $r['key']];
                }
            }
            if ($row === null) {
                return [null, $notes];
            }
        }
        $col = $ref['column'] ?? null;
        if ($show === 'label') {
            return [$row === null ? null : ($table->rowLabels[$row] ?? null), $notes];
        }
        $parts = [];
        foreach (array_keys($table->slices) as $s) {
            $value = $table->number($measure, $row, $col, $s, $show === 'percent');
            if ($value === null && $show === 'value' && in_array($type, ['count', 'distinct', 'share', 'persons', 'families'], true)) {
                $value = 0.0;
            }
            if ($value === null) {
                continue;
            }
            $text = $show === 'percent' ? NumberFormat::Percent->text($value) : NumberFormat::Auto->text(self::number($value));
            $parts[] = $table->byCurrency() ? $text.' '.$table->slices[$s]['currency'] : $text;
        }
        if ($parts === []) {
            return [null, $notes];
        }
        if (! $asText && count($parts) === 1 && ! $table->byCurrency() && $show === 'value') {
            return [self::number($table->number($measure, $row, $col, 0)) ?? 0, $notes];
        }

        return [implode(' · ', $parts), $notes];
    }

    /**
     * Computes a data definition once per report (the same definition in a chart, a table and a text shares one result).
     *
     * @return array{0: ?ReportTable, 1: list<string>} null and the reason when the block cannot be shown
     */
    private function run(WebAccount $account, array $scope, array $data): array
    {
        $key = md5((string) json_encode($data));
        if (isset($this->cache[$key])) {
            return [$this->cache[$key][0], $this->cache[$key][1]];
        }
        $dataset = DatasetRegistry::find((string) $data['source']);
        $notes = [];
        $table = null;
        $meta = ['cities' => [], 'years' => null];
        try {
            $spec = ReportDefinition::spec($dataset, $data);
            // X5.7: a "has / has not" condition needs the related records' own capabilities in a city.
            $extra = [...($scope['export'] ? $dataset->exportCapabilities() : []), ...$spec->relationCapabilities($dataset)];
            $covered = array_values(array_intersect($this->query->cityIds($account, $dataset, $extra), $scope['cities']));
            $money = array_filter($spec->fieldKeys(), fn (string $key) => $dataset->field($key)?->money);
            $moneyCities = $money === [] ? [] : array_values(array_intersect($covered, MoneyAccess::cities($account)));
            if ($covered !== [] && (array_intersect($spec->fieldKeys(), $this->hiddenMoney($account, $scope, $dataset)) !== [] || ($money !== [] && $moneyCities === []))) {
                $notes[] = __('report_compute.money_hidden');
            } elseif ($covered === []) {
                $notes[] = __($scope['export'] ? 'report_compute.not_exported' : 'report_compute.not_visible', ['source' => $dataset->label()]);
            } else {
                if (count($covered) < count($scope['cities'])) {
                    $notes[] = __('report_compute.cities_only', ['source' => $dataset->label(), 'cities' => $this->cityList($covered)]);
                }
                if (count($moneyCities) < count($covered) && $money !== []) {
                    $notes[] = __('report_compute.money_cities', ['cities' => $this->cityList($moneyCities)]);
                }
                $narrow = null;
                $meta['cities'] = $money === [] ? $covered : $moneyCities;
                if ($scope['year_from'] !== null || $scope['year_to'] !== null) {
                    if ($dataset->projectLink() === 'none') {
                        $notes[] = __('report_compute.years_not_applied', ['source' => $dataset->label()]);
                    } elseif (! $this->yearsCoverAll($scope)) {
                        // The projects requested in the years, as one plain indexed query on the projects table (the same rule as the
                        // projects source's request date), not the projects source's full query.
                        $meta['years'] = [$scope['year_from'], $scope['year_to']];
                        $narrow = fn (Builder $query) => $dataset->narrowToProjects($query, $this->projectsInYears($scope));
                        if ($dataset->projectLink() === 'person') {
                            $notes[] = __('report_compute.years_people', ['source' => $dataset->label()]);
                        }
                    }
                }
                $table = $this->query->table($account, $dataset, $spec, $extra, '', $covered, $narrow);
            }
        } catch (Throwable $e) {
            report($e);
            $table = null;
            $notes = [__('report_compute.failed')];
        }
        $this->cache[$key] = [$table, $notes, $meta];

        return [$table, $notes];
    }

    /** The ids of the live projects of the report's cities requested in its years (a query, run inside the element's own query). */
    private function projectsInYears(array $scope): QueryBuilder
    {
        $query = DB::table('projects')->whereNull('projects.deleted_at')->whereIn('projects.city_id', $scope['cities'] ?: [0]);
        if ($scope['year_from'] !== null) {
            $query->where('projects.request_date', '>=', $scope['year_from'].'-01-01');
        }
        if ($scope['year_to'] !== null) {
            $query->where('projects.request_date', '<', ($scope['year_to'] + 1).'-01-01');
        }

        return $query->select('projects.id');
    }

    /**
     * The years hold every dated project of the report's cities: they then narrow nothing, so they are not applied at all, and people and
     * families tied to no project (and a project without a request date) stay counted as they are without years. Asked once per
     * computation. Otherwise a person-linked source counts only the people of the projects requested in the years, and says so.
     */
    private function yearsCoverAll(array $scope): bool
    {
        if ($this->yearsCover === null) {
            $all = DB::table('projects')->whereNull('deleted_at')->whereIn('city_id', $scope['cities'] ?: [0])->whereNotNull('request_date')->count();
            $this->yearsCover = $all === $this->projectsInYears($scope)->count();
        }

        return $this->yearsCover;
    }

    // ---------------------------------------------------------------- helpers

    /** X17.4.2: what each table or cards element was made of, in the document's order (ReportNumberLinks makes the screen's links from it). */
    public array $traces = [];

    /**
     * @param  list<string>  $rows  the keys of the rows shown
     * @param  list<array{0: ?string, 1: string, 2: bool}>  $pick  the number columns: column key (null: the total), measure, share
     * @param  int  $offset  the label columns before them
     */
    private function trace(array $data, ReportTable $table, ?string $currency, array $rows, array $pick, int $offset): void
    {
        $this->traces[] = ['table' => $table, 'meta' => $this->cache[md5((string) json_encode($data))][2], 'currency' => $currency, 'rows' => $rows, 'pick' => $pick, 'offset' => $offset];
    }

    /**
     * X6.3: the rows of a pivot (read whole) in the item's order: by their labels or by a measure, ascending or descending; "not set"
     * stays last, rows of equal value keep their order. Then cut to ReportQuery::MAX_ROWS like an unsorted pivot.
     */
    private static function sorted(array $pivot, ?array $sort): array
    {
        if ($sort === null) {
            return $pivot;
        }
        $rows = $pivot['rows'];
        $sign = $sort['dir'] === 'desc' ? -1 : 1;
        usort($rows, function (array $a, array $b) use ($sort, $sign) {
            if (($a['key'] === '') !== ($b['key'] === '')) {
                return $a['key'] === '' ? 1 : -1;
            }
            if ($sort['by'] === ReportDefinition::SORT_LABEL) {
                return $sign * strnatcasecmp($a['label'], $b['label']);
            }
            $va = $a['total'][$sort['by']]['value'] ?? null;
            $vb = $b['total'][$sort['by']]['value'] ?? null;
            if ($va === null || $vb === null) {
                return ($va === null) <=> ($vb === null);
            }

            return $sign * ($va <=> $vb);
        });
        $pivot['truncated'] = $pivot['truncated'] || count($rows) > ReportQuery::MAX_ROWS;
        $pivot['rows'] = array_slice($rows, 0, ReportQuery::MAX_ROWS);

        return $pivot;
    }

    /** Whether one more table or chart of this size fits the document's limits (counted when it does). */
    private function room(bool $chart, int $cells): bool
    {
        if ($this->dataElements + 1 > Limits::DATA_ELEMENTS || ($chart && $this->charts + 1 > Limits::CHARTS) || $this->cells + $cells > Limits::CELLS) {
            return false;
        }
        $this->dataElements++;
        $this->charts += $chart ? 1 : 0;
        $this->cells += $cells;

        return true;
    }

    /** @return list<array{type: string, text: string}> */
    private function notes(array $notes): array
    {
        return array_map(fn (string $text) => ['type' => 'note', 'text' => $text], array_values(array_unique($notes)));
    }

    private function title(?string $title, ?string $currency): ?string
    {
        if ($currency === null) {
            return $title;
        }

        return mb_substr(__('report_compute.in_currency', ['label' => $title ?? '', 'currency' => $currency]), 0, Limits::TITLE);
    }

    private function dimensionLabel(Dataset $dataset, string $key): string
    {
        return (string) $dataset->field($key)?->label();
    }

    /** "Cities: …" and the years, as the cover and the document's subtitle state them. */
    private function coverLine(array $scope, ?string $subtitle): string
    {
        $years = match (true) {
            $scope['year_from'] !== null && $scope['year_to'] !== null => __('report_compute.cover_years', ['from' => $scope['year_from'], 'to' => $scope['year_to']]),
            $scope['year_from'] !== null => __('report_compute.cover_from', ['from' => $scope['year_from']]),
            $scope['year_to'] !== null => __('report_compute.cover_to', ['to' => $scope['year_to']]),
            default => __('report_compute.cover_all_years'),
        };
        $budget = Limits::TITLE - mb_strlen($years) - 6 - ($subtitle === null ? 0 : mb_strlen($subtitle) + 3);
        $cities = __('report_compute.cover_cities', ['cities' => $this->cityList($scope['cities'], max(20, $budget - 12))]);
        $line = ($subtitle === null ? '' : $subtitle.' — ').$cities.' · '.$years;

        return mb_strlen($line) > Limits::TITLE ? mb_substr($line, 0, Limits::TITLE - 1).'…' : $line;
    }

    /** The names of the cities, shortened to "A, B and 3 more" when they do not fit. */
    private function cityList(array $ids, int $max = 400): string
    {
        $names = array_values(array_filter(array_map(fn ($id) => $this->cityNames[(int) $id] ?? null, $ids)));
        $separator = app()->isLocale('ar') ? '، ' : ', ';
        $all = implode($separator, $names);
        if (mb_strlen($all) <= $max) {
            return $all;
        }
        for ($n = count($names) - 1; $n >= 1; $n--) {
            $text = __('report_compute.more', ['list' => implode($separator, array_slice($names, 0, $n)), 'count' => count($names) - $n]);
            if (mb_strlen($text) <= $max) {
                return $text;
            }
        }

        return __('report_compute.more', ['list' => $names[0] ?? '', 'count' => count($names) - 1]);
    }

    /** A whole float as an int, so it prints without decimals; null stays null. */
    private static function number(int|float|null $value): int|float|null
    {
        if ($value === null) {
            return null;
        }

        return is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }
}
