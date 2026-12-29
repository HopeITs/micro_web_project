<?php

namespace App\Support\Datasets;

use App\Models;
use App\Services\Reports\Search\DetailSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * X4 W2b part 2: the twelve "detail table" search types (DetailSearch::DEFINITIONS: assets, losses, illnesses, courses, materials, ...)
 * as workspace sources, with the same rows:
 *   - a "person" type lists a person's detail rows with the person, their relation and the project of the family's provider (the family
 *     row's provider, or the person themself), as the desktop joins them: a person with several family rows appears once for each;
 *   - a "project" type lists a project's detail rows with the project's beneficiary.
 * Aliases: the detail model's table, pe (the person), fm (their family row), rl (relation), a (the provider's application), plus the
 * shared project aliases of SearchTypeDataset.
 */
final class DetailRowsDataset extends SearchTypeDataset
{
    /** search type => the detail model (CityScope applies on its city). */
    public const MODELS = [
        'aid-sources' => Models\PersonAidSource::class, 'assets' => Models\PersonAsset::class, 'courses' => Models\PersonCourse::class,
        'goals' => Models\PersonGoal::class, 'relief-aids' => Models\PersonAidReceived::class, 'illness' => Models\PersonIllness::class,
        'losses' => Models\PersonLoss::class, 'home-power' => Models\PersonPowerSource::class, 'current-works' => Models\PersonWorkExperience::class,
        'work-experiences' => Models\PersonWorkExperience::class, 'materials' => Models\ProjectMaterial::class, 'project-power' => Models\ProjectPowerSource::class,
    ];

    public function __construct(private string $type)
    {
        if (! isset(self::MODELS[$type], DetailSearch::DEFINITIONS[$type])) {
            throw new InvalidArgumentException("Unknown detail search type [{$type}].");
        }
    }

    public function mode(): string
    {
        return $this->type;
    }

    private function person(): bool
    {
        return DetailSearch::DEFINITIONS[$this->type][0] === 'person';
    }

    private function table(): string
    {
        return DetailSearch::DEFINITIONS[$this->type][1];
    }

    /** rl on its id; not fm (a person may sit in several families). */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'rl'];
    }

    public function query(): Builder
    {
        $t = $this->table();
        $query = (self::MODELS[$this->type])::query();
        if ($this->person()) {
            $query->join('people as pe', fn ($j) => $j->on('pe.id', '=', "{$t}.person_id")->whereNull('pe.deleted_at'))
                ->leftJoin('family_members as fm', fn ($j) => $j->on('fm.person_id', '=', 'pe.id')->whereNull('fm.deleted_at'))
                ->leftJoin('relations as rl', 'rl.id', '=', 'fm.relation_id')
                ->join('project_applicants as a', fn ($j) => $j->on('a.person_id', '=', DB::raw('COALESCE(fm.provider_person_id, pe.id)'))->whereNull('a.deleted_at'));
            $this->withProject($query, self::applicationProject());
        } else {
            $this->withProject($query, "{$t}.project_id");
        }
        if (isset(DetailSearch::DEFINITIONS[$this->type][3])) {
            [$column, $wanted] = DetailSearch::DEFINITIONS[$this->type][3];
            $query->whereRaw("LOWER({$t}.{$column}) = ?", [$wanted]);
        }

        return $query;
    }

    protected function define(): array
    {
        $t = $this->table();
        $lead = $this->person()
            ? [
                ...$this->projectFields('project', ['number']),
                new Field('person', 'search.columns.person', 'text', 'pe.first_name', sortable: false, sensitive: true,
                    searchColumns: ['pe.first_name', 'pe.father_name', 'pe.last_name'], with: ['row_pe_last' => 'pe.last_name', 'row_pe_id' => 'pe.id'],
                    cell: fn (object $row) => ['text' => trim($row->col_person.' '.$row->row_pe_last), 'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->row_pe_id])]),
                $this->lookupField('relation', 'fm.relation_id', 'relations'),
                new Field('sex', 'hc.person_sex', 'enum', 'pe.sex', groupable: true, options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            ]
            : $this->projectFields('project', ['number', 'beneficiary', 'father']);
        $own = [];
        foreach (DetailSearch::DEFINITIONS[$this->type][2] as $c) {
            [$key, $kind, $a] = $c;
            $own[] = match ($kind) {
                'lookup' => $this->lookupField($key, "{$t}.{$c[3]}", $a),
                'num' => new Field($key, 'search.columns.'.$key, 'number', "{$t}.{$a}", aggregatable: true),
                'bool' => new Field($key, 'search.columns.'.$key, 'bool', "{$t}.{$a}", groupable: true),
                'date' => new Field($key, 'search.columns.'.$key, 'date', "{$t}.{$a}", groupable: true),
                default => new Field($key, 'search.columns.'.$key, 'text', "{$t}.{$a}"),
            };
        }

        return [...$lead, ...$own, ...$this->projectFields('project', ['city', 'state', 'career', 'category', 'subcategory', 'donor'])];
    }

    /**
     * A person type: the person of the detail row (who repeats once per family row and per application of the provider); their household
     * is the family row of that line, else their own. A project type: the project's beneficiary (SearchTypeDataset).
     */
    public function personKey(): ?string
    {
        return $this->person() ? 'pe.id' : parent::personKey();
    }

    public function familyKey(): ?string
    {
        if (! $this->person()) {
            return parent::familyKey();
        }
        $own = DB::getDriverName() === 'sqlite' ? "('p' || pe.id)" : "CONCAT('p', pe.id)";

        return '(CASE WHEN fm.id IS NULL THEN '.$own.' ELSE '.self::householdOfRowSql('fm').' END)';
    }

    public function defaultColumns(): array
    {
        $own = array_map(fn ($c) => $c[0], DetailSearch::DEFINITIONS[$this->type][2]);

        return [...($this->person() ? ['number', 'person', 'relation'] : ['number', 'beneficiary', 'father']), ...array_slice($own, 0, 6), 'city'];
    }

    /** A person row appears once per family row and application: the row id names all three, so a list never repeats a key. */
    protected function rowSelect(): array
    {
        $t = $this->table();
        if (! $this->person()) {
            return ["{$t}.id as id"];
        }
        $id = DB::getDriverName() === 'sqlite'
            ? "{$t}.id || '-' || COALESCE(fm.id, 0) || '-' || a.id"
            : "CONCAT({$t}.id, '-', COALESCE(fm.id, 0), '-', a.id)";

        return [DB::raw("{$id} as id")];
    }

    protected function defaultOrder(Builder $query): void
    {
        parent::defaultOrder($query);
        $query->orderBy($this->table().'.id');
        $this->person() && $query->orderBy('fm.id')->orderBy('a.id');
    }

    public function order(Builder $query, QuerySpec $spec): Builder
    {
        $query = parent::order($query, $spec);

        return $this->person() ? $query->orderBy('fm.id')->orderBy('a.id') : $query;
    }

    protected function searchColumns(): array
    {
        return $this->person() ? ['pe.first_name', 'pe.father_name', 'pe.last_name'] : parent::searchColumns();
    }
}
