<?php

namespace App\Support\Datasets;

use App\Services\People\Households;
use App\Support\ContactAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
    /** @var array<string, Field>|null */
    private ?array $fields = null;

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

    /** Free-text search on the base query (see SearchTerms for the OR / AND rules). */
    abstract public function search(Builder $query, string $text): Builder;

    /** @return array<string, Field> */
    public function fields(): array
    {
        if ($this->fields === null) {
            $this->fields = [];
            foreach ($this->define() as $field) {
                // National and mobile numbers read as empty outside the cities where the account manages people.
                $this->fields[$field->key] = $field->contact ? $field->guarded(fn (string $sql) => $this->contact($sql)) : $field;
            }
        }

        return $this->fields;
    }

    public function field(string $key): ?Field
    {
        return $this->fields()[$key] ?? null;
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

    /** Related records of a person: key => [table, the capabilities that read them]. Every one has person_id and deleted_at. */
    public const PERSON_RELATIONS = [
        'illness' => ['person_illnesses', ['people.view']],
        'loss' => ['person_losses', ['people.view']],
    ];

    /** SQL of the person a row stands for, for the person relations; null when the source offers none. */
    public function relationPerson(): ?string
    {
        return null;
    }

    /** @return array<string, array{label: string, sql: string, capabilities: list<string>}> the relations "has / has not" may test */
    public function relations(): array
    {
        $out = [];
        $project = $this->projectColumn();
        if ($project !== null) {
            foreach (self::PROJECT_RELATIONS as $key => [$table, $capabilities]) {
                $out[$key] = ['label' => 'report_builder.relation_'.$key, 'capabilities' => $capabilities,
                    'sql' => "SELECT 1 FROM {$table} rel_{$key} WHERE rel_{$key}.project_id = {$project} AND rel_{$key}.deleted_at IS NULL"];
            }
        }
        $person = $this->relationPerson();
        if ($person !== null) {
            $out['project'] = ['label' => 'report_builder.relation_project', 'capabilities' => ['applications.view'],
                'sql' => 'SELECT 1 FROM project_applicants rel_pa JOIN projects rel_pp ON rel_pp.id = rel_pa.project_id AND rel_pp.deleted_at IS NULL'
                    ." WHERE rel_pa.person_id = {$person} AND rel_pa.deleted_at IS NULL"];
            // A household the person heads with at least one other live member (Households: the provider of the rows).
            // X6.3: a current work record (work information), whatever its type.
            $out['current_work'] = ['label' => 'report_builder.relation_current_work', 'capabilities' => ['people.view'],
                'sql' => "SELECT 1 FROM person_work_experiences rel_cw WHERE rel_cw.person_id = {$person} AND rel_cw.deleted_at IS NULL AND LOWER(rel_cw.status) = 'yes'"];
            $out['family_members'] = ['label' => 'report_builder.relation_family_members', 'capabilities' => ['people.view'],
                'sql' => 'SELECT 1 FROM family_members rel_fm JOIN people rel_fp ON rel_fp.id = rel_fm.person_id AND rel_fp.deleted_at IS NULL'
                    ." WHERE rel_fm.deleted_at IS NULL AND rel_fm.person_id <> {$person} AND ".Households::keySql('rel_fm')." = {$person}"];
            foreach (self::PERSON_RELATIONS as $key => [$table, $capabilities]) {
                $out[$key] = ['label' => 'report_builder.relation_'.$key, 'capabilities' => $capabilities,
                    'sql' => "SELECT 1 FROM {$table} rel_{$key} WHERE rel_{$key}.person_id = {$person} AND rel_{$key}.deleted_at IS NULL"];
            }
        }

        return $out;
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
