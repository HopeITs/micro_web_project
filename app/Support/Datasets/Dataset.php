<?php

namespace App\Support\Datasets;

use App\Models;
use App\Services\People\Households;
use App\Support\ContactAccess;
use App\Support\MoneyAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * A searchable entity described once (smart-search plan 2026-11): its base query, which always starts from a
 * city-scoped model so CityScope applies, its fields and its free-text search. Filters, facet counts, columns,
 * export and the AI assistant all read the same registry.
 */
abstract class Dataset
{
    /** X17.2: the hidden filter field that names rows of this source by their own id (rows picked in a list); see rowField(). */
    public const ROW = 'row';

    /** @var array<string, Field>|null */
    private ?array $fields = null;

    /** See keepingHidden(). */
    private bool $keepsHidden = false;

    private ?Field $rowField = null;

    abstract public function key(): string;

    /** The visible name of the source. */
    public function label(): string
    {
        return __('report_builder.dataset_'.$this->key());
    }

    /** One line saying what one row of the source is (the source switch shows it); '' when none is written. */
    public function description(): string
    {
        $key = 'data.source_desc.'.$this->key();

        return Lang::has($key) ? (string) __($key) : '';
    }

    /** Whole months from $from to $to (dates), cut toward zero as Carbon's diffInMonths and MariaDB's TIMESTAMPDIFF. */
    public static function wholeMonthsSql(string $from, string $to): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return "TIMESTAMPDIFF(MONTH, {$from}, {$to})";
        }
        $m = "((CAST(strftime('%Y', {$to}) AS INTEGER) - CAST(strftime('%Y', {$from}) AS INTEGER)) * 12 + CAST(strftime('%m', {$to}) AS INTEGER) - CAST(strftime('%m', {$from}) AS INTEGER))";
        $d = fn (string $x) => "strftime('%d', {$x})";

        return "(CASE WHEN {$m} > 0 AND {$d($to)} < {$d($from)} THEN {$m} - 1 WHEN {$m} < 0 AND {$d($to)} > {$d($from)} THEN {$m} + 1 ELSE {$m} END)";
    }

    /** Whole years from $from to $to (dates), cut toward zero as Carbon's diffInYears and MariaDB's TIMESTAMPDIFF. */
    public static function wholeYearsSql(string $from, string $to): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return "TIMESTAMPDIFF(YEAR, {$from}, {$to})";
        }
        $y = "(CAST(strftime('%Y', {$to}) AS INTEGER) - CAST(strftime('%Y', {$from}) AS INTEGER))";
        $md = fn (string $x) => "strftime('%m-%d', {$x})";

        return "(CASE WHEN {$y} > 0 AND {$md($to)} < {$md($from)} THEN {$y} - 1 WHEN {$y} < 0 AND {$md($to)} > {$md($from)} THEN {$y} + 1 ELSE {$y} END)";
    }

    /** The group a source is offered under: '' for the main sources, a search page group for the search types. */
    public function group(): string
    {
        return '';
    }

    /** The query every list, count and facet starts from. Must start from a city-scoped model. */
    abstract public function query(): Builder;

    /** @return list<Field> */
    abstract protected function define(): array;

    // ---------------------------------------------------------------- counts and sums without the joins they do not read (X17.2.6)

    /**
     * Aliases of query()'s LEFT joins that can never change the number of rows: joined on a primary or unique key, or on the column a
     * derived table is grouped by. A join that may meet two rows (the current state: nothing in the schema keeps it single) is never named.
     *
     * @return list<string>
     */
    protected function optionalJoins(): array
    {
        return [];
    }

    /**
     * The same rows without the optional joins nothing reads, for a query whose select is only counts, sums and groupings. A join stays
     * when its alias appears anywhere else in the statement (a select, condition, search word, group, order or another join), when it is not a LEFT
     * join, when a selected `*` could read it, or when the values bound to the joins cannot be told apart.
     */
    public function lean(QueryBuilder $query): QueryBuilder
    {
        $joins = array_values($query->joins ?? []);
        $grammar = $query->getGrammar();
        $select = array_map(fn ($c) => (string) ($c instanceof Expression ? $c->getValue($grammar) : $c), $query->columns ?? ['*']);
        if ($joins === [] || $this->optionalJoins() === [] || $query->unions !== null || preg_grep('/^\s*\*|[.,]\s*\*/', $select) !== []) {
            return $query;
        }
        $with = function (QueryBuilder $base, array $joins): string {
            $copy = clone $base;
            $copy->joins = $joins === [] ? null : $joins;

            return $copy->toSql();
        };
        $marks = array_map(fn ($join) => substr_count($with($query->newQuery()->from('x'), [$join]), '?'), $joins);
        $bound = $query->bindings['join'];
        if (array_sum($marks) !== count($bound)) {
            return $query;
        }
        $values = [];
        foreach ($marks as $i => $n) {
            $values[$i] = array_splice($bound, 0, $n);
        }
        do {
            $dropped = false;
            foreach ($joins as $i => $join) {
                $table = (string) ($join->table instanceof Expression ? $join->table->getValue($grammar) : $join->table);
                $alias = preg_match('/\sas\s+[`"]?(\w+)[`"]?\s*\z/i', $table, $m) === 1 ? $m[1] : null;
                $others = array_diff_key($joins, [$i => true]);
                if ($join->type === 'left' && in_array($alias, $this->optionalJoins(), true) && preg_match('/\b'.$alias.'\b/i', $with($query, $others)) === 0) {
                    $joins = $others;
                    $dropped = true;
                }
            }
        } while ($dropped); // a join only another dropped join read can go too
        $lean = clone $query;
        $lean->joins = $joins === [] ? null : array_values($joins);
        $lean->bindings['join'] = array_merge(...array_values(array_intersect_key($values, $joins)));

        return $lean;
    }

    /** How many rows the query holds, counted without the joins that cannot change it. */
    public function countRows(QueryBuilder $query): int
    {
        if ($query->groups !== null || $query->distinct || $query->unions !== null || $query->limit !== null || $query->offset !== null) {
            return (int) $query->count();
        }

        return (int) $this->lean((clone $query)->reorder()->select(DB::raw('COUNT(*) as n')))->value('n');
    }

    /** From how many rows on page() chooses the rows of the page before it reads their columns. */
    protected const PAGE_BY_ID_FROM = 500;

    /**
     * One page of an ordered query with its columns. A long list first picks the ids of the page without the joins only the columns read,
     * then reads the columns of those rows alone. When a row has not exactly one id (a project with two current states), the page is read
     * the plain way, so the rows are always those of paginate().
     *
     * @param  int  $total  the count of the query
     */
    public function page(Builder $query, int $perPage, int $total): LengthAwarePaginator
    {
        $page = $this->readPage($query, $perPage, $total);
        $this->prime($page->getCollection());

        return $page;
    }

    private function readPage(Builder $query, int $perPage, int $total): LengthAwarePaginator
    {
        $base = $query->toBase();
        if ($total < static::PAGE_BY_ID_FROM || $base->groups !== null || $base->distinct || $base->unions !== null) {
            return $base->paginate($perPage, total: $total);
        }
        $key = $query->getModel()->getQualifiedKeyName();
        $page = $this->lean((clone $base)->select($key.' as page_key'))->paginate($perPage, total: $total);
        $ids = $page->getCollection()->pluck('page_key')->all();
        $rows = (clone $base)->whereIn($key, $ids)->get();
        if (count(array_unique($ids)) !== count($ids) || $rows->count() !== count($ids)) {
            return $base->paginate($perPage, total: $total);
        }

        return $page->setCollection($rows);
    }

    /** Free-text search on the base query (see SearchTerms for the OR / AND rules). */
    abstract public function search(Builder $query, string $text): Builder;

    /** @return array<string, Field> */
    public function fields(): array
    {
        if ($this->fields === null) {
            $this->fields = [];
            foreach ($this->define() as $field) {
                if ($field->money) {
                    // Paid, left and overdue read as empty outside the cities where the account manages finance; with no such city the
                    // field is not there at all: no column, filter, sort, measure or question can name it.
                    if ($this->keepsHidden || ($money ??= MoneyAccess::any())) {
                        $this->fields[$field->key] = $field->guarded(fn (string $sql) => MoneyAccess::sql($sql, $this->cityColumn()));
                    }

                    continue;
                }
                // National and mobile numbers read as empty outside the cities where the account manages people.
                $this->fields[$field->key] = $field->contact ? $field->guarded(fn (string $sql) => $this->contact($sql)) : $field;
            }
        }

        return $this->fields;
    }

    /**
     * The same source with the money fields the account may not see kept as fields that read empty, so a report saved with one can still
     * be opened and saved by that account (ReportDefinition). Never used to show a column, a filter or a figure.
     */
    public function keepingHidden(): static
    {
        $copy = clone $this;
        $copy->fields = null;
        $copy->keepsHidden = true;

        return $copy;
    }

    /** @return list<string> the money fields left out for the signed-in account */
    public function hiddenKeys(): array
    {
        return array_values(array_diff(array_keys($this->keepingHidden()->fields()), array_keys($this->fields())));
    }

    public function field(string $key): ?Field
    {
        return $key === self::ROW ? $this->rowField() : ($this->fields()[$key] ?? null);
    }

    /**
     * X17.2: the row itself, by the id selected on every row (rowSelect()). It is not one of fields(), so no list of columns, filters,
     * measures, groupings, conditions or questions offers it; it only narrows a query that already has its city scope and permission.
     * Sensitive on purpose: a sensitive filter never goes into an address or a saved view.
     */
    private function rowField(): Field
    {
        if ($this->rowField === null) {
            $id = $this->rowSelect()[0];
            $sql = (string) preg_replace('/ as id\z/i', '', $id instanceof Expression ? (string) $id->getValue(DB::connection()->getQueryGrammar()) : $id);
            $plain = preg_match('/\A[a-z0-9_]+\.[a-z0-9_]+\z/i', $sql) === 1; // some search types join several ids into one text
            $this->rowField = new Field(self::ROW, 'lists.rows_picked', $plain ? 'number' : 'text', $sql, sortable: false, exportable: false, sensitive: true);
        }

        return $this->rowField;
    }

    /** A national or mobile number column as the signed-in account may read it (see ContactAccess); for the free-text search too. */
    protected function contact(string $column): string
    {
        return ContactAccess::sql($column, $this->cityColumn());
    }

    /** @return array<string, Field> */
    public function filterable(): array
    {
        return array_filter($this->fields(), fn (Field $f) => $f->filterable);
    }

    // ---------------------------------------------------------------- columns, order and export (smart-search plan, phase 2)
    //
    // Shared API for lists that show a dataset as a table (projects now; people and payments next):
    //   - every `exportable` Field is a column; defaultColumns() is the list shown when the user chose nothing.
    //   - columnErrors()/validColumns() refuse unknown keys; cleanColumns() silently drops them (URL, stored views).
    //   - selectColumns() selects rowSelect() plus each chosen field as Field::alias() (and its `with` values);
    //     Field::cell($row) renders it (screen and file), so a table and its export can never disagree.
    //   - order() applies a validated QuerySpec sort, or defaultOrder() when there is none, plus a unique tie-breaker.
    //   - exportCapability() is held per city; the export covers only the cities where it is held (cityColumn()).
    // Livewire side: App\Livewire\Concerns\HasDatasetColumns; markup: <x-hc.column-picker>, <x-hc.data-table>.

    /** @return array<string, Field> */
    public function columns(): array
    {
        return array_filter($this->fields(), fn (Field $f) => $f->exportable);
    }

    /** @return list<string> the columns shown when the user chose none, in order */
    public function defaultColumns(): array
    {
        return array_slice(array_keys($this->columns()), 0, 8);
    }

    /** @return list<string> every problem with a requested column list; empty when it is valid */
    public function columnErrors(mixed $keys): array
    {
        if (! is_array($keys) || ! array_is_list($keys) || $keys === []) {
            return ['columns: a non-empty list of column keys is needed'];
        }
        $errors = [];
        $columns = $this->columns();
        foreach ($keys as $i => $key) {
            if (! is_string($key) || ! isset($columns[$key])) {
                $errors[] = "columns.{$i}: unknown column [".(is_scalar($key) ? $key : '?').']';
            }
        }
        if (count(array_unique(array_filter($keys, 'is_string'))) !== count($keys)) {
            $errors[] = 'columns: a column is listed twice';
        }

        return $errors;
    }

    /**
     * @return list<string>
     *
     * @throws InvalidQuerySpec
     */
    public function validColumns(mixed $keys): array
    {
        $errors = $this->columnErrors($keys);
        if ($errors !== []) {
            throw new InvalidQuerySpec($errors);
        }

        return $keys;
    }

    /** @return list<string> known columns of $keys in their order (unknown and repeated keys dropped); the defaults when none is left */
    public function cleanColumns(mixed $keys): array
    {
        $columns = $this->columns();
        $clean = [];
        foreach (is_array($keys) ? $keys : [] as $key) {
            if (is_string($key) && isset($columns[$key]) && ! in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }

        return $clean !== [] ? $clean : $this->defaultColumns();
    }

    /** Selected on every row whatever the columns (at least the row id as `id`). */
    protected function rowSelect(): array
    {
        $model = $this->query()->getModel();

        return [$model->getQualifiedKeyName().' as id'];
    }

    /** Replaces the query's select with rowSelect() and the given (already checked) columns. */
    public function selectColumns(Builder $query, array $keys): Builder
    {
        $select = $this->rowSelect();
        $with = [];
        foreach ($keys as $key) {
            $field = $this->field($key);
            if ($field === null || ! $field->exportable) {
                continue;
            }
            $select[] = DB::raw("{$field->sql} as {$field->alias()}");
            foreach ($field->with as $alias => $sql) {
                $with[$alias] = DB::raw("{$sql} as {$alias}");
            }
        }

        return $query->select([...$select, ...array_values($with)]);
    }

    /** Every row of an ordered query for a file, 500 at a time, each chunk primed before its cells are drawn. @return \Generator<int, object> */
    public function exportRows(QueryBuilder $query): \Generator
    {
        foreach ($query->lazy(500)->chunk(500) as $chunk) {
            $rows = $chunk->collect()->values();
            $this->prime($rows);
            foreach ($rows as $row) {
                yield $row;
            }
        }
    }

    /** A source whose cells read other tables in PHP reads them here for all the rows at once. */
    public function prime(Collection $rows): void {}

    /** The order when the user sorted nothing. */
    protected function defaultOrder(Builder $query): void {}

    /** Applies the spec's sort (validated) or the default order, then the row id so pages and chunks are stable. */
    public function order(Builder $query, QuerySpec $spec): Builder
    {
        $spec->validate($this);
        if ($spec->sort === []) {
            $this->defaultOrder($query);
        }
        foreach ($spec->sort as $item) {
            $query->orderBy($this->field($item['field'])->expression(), $item['dir']);
        }

        return $query->orderBy($query->getModel()->getQualifiedKeyName());
    }

    /** The per-city capability an export of this dataset needs (on top of reading it). */
    public function exportCapability(): string
    {
        return 'reports.export';
    }

    /** @return list<string> every per-city capability an export of this dataset needs (on top of reading it) */
    public function exportCapabilities(): array
    {
        return [$this->exportCapability()];
    }

    /** The city column of the base query's model, to narrow an export to the cities where it is allowed. */
    public function cityColumn(): string
    {
        return $this->query()->getModel()->qualifyColumn('city_id');
    }

    // ---------------------------------------------------------------- the shared filters of "All data" (X5.6)

    /** The column of the base query that holds the row's project id; null when the row is not tied to one project column. */
    public function projectColumn(): ?string
    {
        return null;
    }

    /** How the rows belong to projects: 'project' (a project column), 'person' (through its beneficiaries) or 'none'. */
    public function projectLink(): string
    {
        return $this->projectColumn() === null ? 'none' : 'project';
    }

    /**
     * Keeps only the rows that belong to the given projects (a query selecting project ids). A source that is not tied to any
     * project leaves the query as it is.
     */
    public function narrowToProjects(Builder $query, QueryBuilder $projectIds): void
    {
        $column = $this->projectColumn();
        if ($column !== null) {
            $query->whereIn($column, $projectIds);
        }
    }

    // ---------------------------------------------------------------- reports (smart-search plan, phase 3)
    //
    // Pivot reports (App\Services\Reports\ReportQuery) read the same registry:
    //   - a Field is a dimension when groupable (lookup, enum, bool or date; never sensitive); a date is grouped by year or month.
    //   - a Field is a measure when aggregatable (number or money). Money is never added across currencies: a dataset
    //     that has a currency field (currencyField()) forces it as a grouping; one without it offers no money measure.
    //   - viewCapabilities() are held per city: a report only ever covers the cities where the account holds all of them.
    //   - listRoute() / listParams() let a cell open the dataset's own list with the equivalent filters (drill-down).

    public const GRAINS = ['year', 'month'];

    public const GROUP_TYPES = ['lookup', 'enum', 'bool', 'date'];

    /** @return list<string> the per-city capabilities needed to read this dataset (reports cover the cities where all are held) */
    public function viewCapabilities(): array
    {
        return ['projects.view'];
    }

    /** @return list<string>|null the money fields the workspace totals in its tiles (null: every money measure) */
    public function kpiMoney(): ?array
    {
        return null;
    }

    /** Key of the field holding the row's currency, or null when the dataset has no money measure. */
    public function currencyField(): ?string
    {
        return null;
    }

    /** Route name of the dataset's list page (the drill-down target), or null when there is none. */
    public function listRoute(): ?string
    {
        return null;
    }

    /**
     * Fields the list page takes as their own URL parameter instead of `f[...]`: field key => [parameter, takes a list].
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public function listParams(): array
    {
        return [];
    }

    /**
     * A filter the list needs when a drill-down brings none of its own, so that it lists every row (the payment schedule shows
     * only what is due this month until a filter narrows it).
     *
     * @return array{field: string, op: string, values: list<string>}|null
     */
    public function listNeutralFilter(): ?array
    {
        return null;
    }

    /** @return array<string, Field> fields a report may group by */
    public function groupable(): array
    {
        return array_filter($this->fields(), fn (Field $f) => $f->groupable && ! $f->sensitive && in_array($f->type, self::GROUP_TYPES, true));
    }

    /** @return array<string, Field> fields a report may sum, average or compare (money only when the dataset has a currency field) */
    public function measurable(): array
    {
        $currency = $this->currencyField() !== null;

        return array_filter($this->fields(), fn (Field $f) => $f->aggregatable && ! $f->sensitive
            && ($f->type === 'number' || ($f->type === 'money' && $currency)));
    }

    /** The column counted by "distinct count": the base model's key. */
    public function measureKey(): string
    {
        return $this->query()->getModel()->getQualifiedKeyName();
    }

    // ---------------------------------------------------------------- statistical reports (X6.3 R1)
    //
    //   - bandable() number fields may be grouped only through user bands (ReportSpec "bands"); a raw number never becomes a group.
    //   - personKey() / familyKey() are the SQL the measures "persons" and "families" count DISTINCT, so a beneficiary (or a household)
    //     repeated by the source's joins (several applications, family rows or detail rows) counts once. null: the source offers neither.
    //     A family is the desktop's household (see App\Services\People\Households): "<family id>-<head person id>"; a person without a
    //     family row is a household of their own ("p<person id>").

    /** @return array<string, Field> number fields a report may group by user-defined bands (ages, counts) */
    public function bandable(): array
    {
        return array_filter($this->fields(), fn (Field $f) => $f->type === 'number' && $f->filterable && ! $f->sensitive);
    }

    /**
     * X6.3: SQL of a number field (an age) counted at the report date (today) instead of its own date, for bands with the basis "report";
     * null when the field has no such reading.
     */
    public function reportDateSql(string $key): ?string
    {
        return null;
    }

    /** The field of a dimension as its options read it: an age at the report date when the basis is "report". */
    public function dimensionField(string $key, array $options = []): ?Field
    {
        $field = $this->field($key);
        $sql = ($options['basis'] ?? null) === 'report' ? $this->reportDateSql($key) : null;

        return $field !== null && $sql !== null ? $field->withSql($sql) : $field;
    }

    /** SQL of the beneficiary (person id) a row stands for, or null when the source has no person. */
    public function personKey(): ?string
    {
        return null;
    }

    /** SQL of the household a row stands for (text key), or null when the source has no person. */
    public function familyKey(): ?string
    {
        return null;
    }

    // ---------------------------------------------------------------- "has / has not" (X5.7)
    //
    // relations() are the related records a report may test for existence ("a project that has no loan", "a beneficiary with family
    // members"): each is SQL of our own (no user input) correlated to the row's project (projectColumn()) or person (relationPerson()),
    // with the per-city capabilities that reading those records needs; a report using one covers only the cities where they are held.

    /** Related records of a project: key => [table, the capabilities that read them]. Every one has project_id and deleted_at. */
    public const PROJECT_RELATIONS = [
        'loan' => ['loans', ['finance.view']],
        'visit' => ['visits', ['visits.view']],
        'me_visit' => ['me_visits', ['visits.view', 'me_visits.view']],
        'special_case' => ['special_cases', ['special_cases.view']],
        'attachment' => ['attachments', ['attachments.download']],
        'checklist' => ['checklists', ['assessments.view']],
    ];

    /** Related records of a person: key => [table, its group in the menu, the column a condition may ask about, its lookup, work status]. */
    public const PERSON_RELATIONS = [
        'illness' => ['person_illnesses', 'person', 'illness_id', Models\Illness::class],
        'current_work' => ['person_work_experiences', 'work', 'occupation_id', Models\Occupation::class, 'yes'],
        'previous_work' => ['person_work_experiences', 'work', 'occupation_id', Models\Occupation::class, 'no'],
        'course' => ['person_courses', 'work', 'project_subcategory_id', Models\ProjectSubcategory::class],
        'goal' => ['person_goals', 'work', 'goal_id', Models\Goal::class],
        'asset' => ['person_assets', 'living', 'asset_type_id', Models\AssetType::class],
        'loss' => ['person_losses', 'living', 'loss_type_id', Models\LossType::class],
        'aid_received' => ['person_aid_received', 'aid', 'aid_type_id', Models\AidType::class],
        'aid_source' => ['person_aid_sources', 'aid', 'aid_source_id', Models\AidSource::class],
    ];

    /** The order of the groups in the "+ condition" menu. */
    public const CONDITION_GROUPS = ['project', 'person', 'work', 'living', 'aid', 'fields'];

    /** Fields that sit in another group of the menu than their source's own (conditionGroup()). */
    private const FIELD_GROUPS = [
        'project' => ['has_projects', 'projects_count', 'household_projects'],
        'person' => ['sex', 'owner_sex', 'owner_marital', 'owner_parish', 'owner_age', 'owner_years'],
        'work' => ['education', 'education_type', 'owner_education', 'owner_education_type', 'owner_works', 'works', 'work_type'],
        'living' => ['home_ownership', 'home_street', 'residence', 'owner_home'],
    ];

    /** Owner-only fields left out of the menu where the relation asks the same of the applicant, a partner or their family (coveredByRelation()). */
    private const OWNER_COVERED = ['owner_sex' => 'person_sex', 'owner_marital' => 'person_marital', 'owner_parish' => 'person_parish',
        'owner_education' => 'education', 'owner_home' => 'person_home'];

    /** @var array<string, array>|null */
    private ?array $relations = null;

    /** SQL of the person a row stands for, for the person relations; null when the source offers none. */
    public function relationPerson(): ?string
    {
        return null;
    }

    /** The menu group a field's condition is offered under (CONDITION_GROUPS). */
    public function conditionGroup(string $field): string
    {
        foreach (self::FIELD_GROUPS as $group => $keys) {
            if (in_array($field, $keys, true)) {
                return $group;
            }
        }

        return $this->relationPerson() !== null ? 'person' : ($this->key() === 'projects' ? 'project' : 'fields');
    }

    /** @return array<string, string> field => the relation that asks the same or more, so the menu offers one of the two (when the account may use the relation) */
    public function coveredByRelation(): array
    {
        // A person's level is looked for in both places it is stored; on the projects the beneficiary's sex is the owner's.
        return $this->relationPerson() !== null ? ['has_projects' => 'project', 'education' => 'education']
            : self::OWNER_COVERED + ($this->key() === 'projects' ? ['sex' => 'person_sex'] : []);
    }

    /**
     * The relations "has / has not" may test. `sql` writes the sub-select of an EXISTS: its first argument is a further " AND ..." on the
     * related record (made by Conditions from `value` and bound values), its second is whose records: 'applicant' (the project's applicant or
     * a partner, the default) or 'family' (a member of their household), where `who` is true. Every one stays inside an EXISTS, so a
     * condition never repeats a row or an amount.
     *
     * @return array<string, array{label: string, capabilities: list<string>, group: string, sql: \Closure(string, string): string, value: ?Field, required: bool, who: bool}>
     */
    public function relations(): array
    {
        if ($this->relations !== null) {
            return $this->relations;
        }
        $out = [];
        $project = $this->projectColumn();
        if ($project !== null) {
            foreach (self::PROJECT_RELATIONS as $key => [$table, $capabilities]) {
                $out[$key] = ['label' => 'report_builder.relation_'.$key, 'capabilities' => $capabilities, 'group' => 'project', 'value' => null, 'required' => false, 'who' => false,
                    'sql' => fn (string $and, string $who) => "SELECT 1 FROM {$table} rel_{$key} WHERE rel_{$key}.project_id = {$project} AND rel_{$key}.deleted_at IS NULL"];
            }
        }
        $person = $this->relationPerson();
        if ($person !== null) {
            $out['project'] = ['label' => 'report_builder.relation_project', 'capabilities' => ['applications.view'], 'group' => 'project', 'value' => null, 'required' => false, 'who' => false,
                'sql' => fn (string $and, string $who) => 'SELECT 1 FROM project_applicants rel_pa JOIN projects rel_pp ON rel_pp.id = rel_pa.project_id AND rel_pp.deleted_at IS NULL'
                    ." WHERE rel_pa.person_id = {$person} AND rel_pa.deleted_at IS NULL"];
            foreach ($this->personRelations() as $key => $relation) {
                $sql = $relation['sql'];
                $out[$key] = [...$relation, 'who' => false, 'sql' => fn (string $and, string $who) => $sql($person, $and)];
            }
        } elseif ($project !== null) {
            foreach ([...$this->personAttributes(), ...$this->personRelations()] as $key => $relation) {
                $sql = $relation['sql'];
                $out[$key] = [...$relation, 'sql' => fn (string $and, string $who) => self::projectPersonSql($project, $who, $sql('rcp.id', $and))];
            }
        }

        return $this->relations = $out;
    }

    /** The project's applicants and partners ('applicant') or the other members of the households they head ('family') for whom $inner holds. */
    private static function projectPersonSql(string $project, string $who, string $inner): string
    {
        // provider_person_id is Households::keySql() for every member but the head, and is indexed. Only people of the project's own city,
        // where the account's capability was checked.
        [$member, $person] = $who === 'family'
            ? [' JOIN family_members rcf ON rcf.provider_person_id = rca.person_id AND rcf.person_id <> rca.person_id AND rcf.deleted_at IS NULL', 'rcf.person_id']
            : ['', 'rca.person_id'];

        return "SELECT 1 FROM project_applicants rca{$member} JOIN people rcp ON rcp.id = {$person} AND rcp.deleted_at IS NULL AND rcp.city_id = rca.city_id"
            ." WHERE rca.project_id = {$project} AND rca.deleted_at IS NULL AND EXISTS ({$inner})";
    }

    /** @return array<string, array> the related records of a person; `sql` takes the person's SQL and the further " AND ..." */
    private function personRelations(): array
    {
        $entry = fn (string $key, string $group, ?Field $value, \Closure $sql, bool $who = true) => ['label' => 'report_builder.relation_'.$key,
            'capabilities' => ['people.view'], 'group' => $group, 'value' => $value, 'required' => false, 'who' => $who, 'sql' => $sql];
        $out = [
            // A household the person heads with at least one other live member (Households: the provider of the rows).
            'family_members' => $entry('family_members', 'person', null, fn (string $person, string $and) => 'SELECT 1 FROM family_members rel_fm'
                .' JOIN people rel_fp ON rel_fp.id = rel_fm.person_id AND rel_fp.deleted_at IS NULL'
                ." WHERE rel_fm.deleted_at IS NULL AND rel_fm.person_id <> {$person} AND rel_fm.provider_person_id = {$person}", false),
            // An education level is stored in two places nothing keeps in step: the person's education records and their family rows.
            'education' => $entry('education', 'work', $this->lookupValue('education', 'rel_ed.id', Models\EducationLevel::class),
                fn (string $person, string $and) => 'SELECT 1 FROM education_levels rel_ed WHERE ('
                    ."EXISTS (SELECT 1 FROM person_educations rel_e1 WHERE rel_e1.person_id = {$person} AND rel_e1.education_level_id = rel_ed.id AND rel_e1.deleted_at IS NULL)"
                    ." OR EXISTS (SELECT 1 FROM family_members rel_e2 WHERE rel_e2.person_id = {$person} AND rel_e2.education_level_id = rel_ed.id AND rel_e2.deleted_at IS NULL)){$and}"),
        ];
        foreach (self::PERSON_RELATIONS as $key => $definition) {
            [$table, $group, $column, $model] = $definition;
            // X6.3: a work record is current or previous by its status, whatever its type.
            $status = isset($definition[4]) ? " AND LOWER(rel_{$key}.status) = '{$definition[4]}'" : '';
            $out[$key] = $entry($key, $group, $this->lookupValue($key, "rel_{$key}.{$column}", $model),
                fn (string $person, string $and) => "SELECT 1 FROM {$table} rel_{$key} WHERE rel_{$key}.person_id = {$person} AND rel_{$key}.deleted_at IS NULL{$status}{$and}");
        }

        return $out;
    }

    /** @return array<string, array> what a project's people are (sex, age, ...): relations that need a value, on the person's own row */
    private function personAttributes(): array
    {
        $age = self::wholeYearsSql('rel_pf.birth_date', 'CURRENT_DATE');
        $values = [
            'person_sex' => ['person', new Field('person_sex', 'hc.person_sex', 'enum', 'rel_pf.sex', options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')])],
            'person_age' => ['person', new Field('person_age', 'report_builder.relation_person_age', 'number', $age)],
            'person_marital' => ['person', $this->lookupValue('person_marital', 'rel_pf.marital_status_id', Models\MaritalStatus::class)],
            'person_parish' => ['person', $this->lookupValue('person_parish', 'rel_pf.parish_id', Models\Parish::class)],
            'person_home' => ['living', $this->lookupValue('person_home', 'rel_pf.home_ownership_id', Models\AssetType::class)],
        ];

        return array_map(fn (array $v) => ['label' => 'report_builder.relation_'.$v[1]->key, 'capabilities' => ['people.view'], 'group' => $v[0], 'value' => $v[1],
            'required' => true, 'who' => true, 'sql' => fn (string $person, string $and) => "SELECT 1 FROM people rel_pf WHERE rel_pf.id = {$person}{$and}"], $values);
    }

    private function lookupValue(string $key, string $sql, string $model): Field
    {
        return new Field($key, 'report_builder.relation_'.$key, 'lookup', $sql, options: fn () => $model::query()->ordered()->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($row) => [$row->id => $row->label()])->all());
    }

    /** SQL joining the parts as text ('a-b'), on SQLite and MySQL. */
    protected static function concatSql(string ...$parts): string
    {
        return DB::getDriverName() === 'sqlite' ? '('.implode(" || '-' || ", $parts).')' : 'CONCAT('.implode(", '-', ", $parts).')';
    }

    /** The household key of a family row alias: "<family id>-<head id>" (head 0: the book's rows without a recorded provider). */
    protected static function householdOfRowSql(string $alias): string
    {
        return self::concatSql("{$alias}.family_id", Households::keySql($alias));
    }

    /**
     * The household key of a person given by SQL: the household they head, else their first family row's household, else their own
     * ("p<id>"). NULL when the person is NULL.
     */
    protected static function householdOfPersonSql(string $person): string
    {
        $key = Households::keySql('hk');
        $own = DB::getDriverName() === 'sqlite' ? "('p' || {$person})" : "CONCAT('p', {$person})";

        return '(COALESCE((SELECT '.self::householdOfRowSql('hk').' FROM family_members hk JOIN families hkf ON hkf.id = hk.family_id AND hkf.deleted_at IS NULL'
            ." WHERE hk.person_id = {$person} AND hk.deleted_at IS NULL ORDER BY CASE WHEN {$key} = hk.person_id THEN 0 ELSE 1 END, hk.id LIMIT 1), {$own}))";
    }

    /** SQL that groups a field: the expression itself, or a date's year ("2026") / month ("2026-03"). */
    public function groupSql(Field $field, ?string $grain = null): string
    {
        if ($field->type !== 'date') {
            return $field->sql;
        }
        $format = ($grain ?? 'year') === 'month' ? '%Y-%m' : '%Y';

        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('{$format}', {$field->sql})"
            : "DATE_FORMAT({$field->sql}, '{$format}')";
    }
}
