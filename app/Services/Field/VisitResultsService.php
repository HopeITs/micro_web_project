<?php

declare(strict_types=1);

namespace App\Services\Field;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Finance\Fields;
use App\Services\Finance\Money;
use App\Services\ProjectNumberAllocator;
use App\Support\TableTools\PickedRows;
use App\Support\TableTools\TableSearch;
use App\Support\TableTools\TableSort;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The visit results report (M4.12, owner decision 8; desktop `Visit_Results_Form`, procedures `count_mevisit_results` and
 * `beneficiaries_me_answers`) over every visit, the ones written by Kobo included: the count of each answer per question, and the
 * beneficiaries' answers (one row per visit). Filters: dates, visit (M&E number or all M&E, openings, closings), kind (vehicles / other),
 * project type, category, sub-category, career, only the last M&E visit of each person, cities, and a search by project number, project
 * name or beneficiary; the answers table also sorts by its fixed columns. Reading needs `applications.view`,
 * `visits.view` and `me_visits.view` in a city; the export also `reports.export`. The Kobo-only columns come with M4.14.
 */
final class VisitResultsService
{
    public const PER_PAGE = 50;

    /** The visit families (the tabs): all M&E visits, openings, closings. The old addresses' M1-M5 mean M with that number. */
    public const VISITS = ['M', 'M1', 'M2', 'M3', 'M4', 'M5', 'opening', 'closing'];

    public const FAMILIES = ['M', 'opening', 'closing'];

    public const VIEWS = ['counts', 'answers'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private MonitoringVisitService $me) {}

    public function cities(WebAccount $account): Collection
    {
        return $this->access->citiesWithAll($account, ['applications.view', 'visits.view', 'me_visits.view']);
    }

    private function permitted(WebAccount $account, bool $export): Collection
    {
        $permitted = $this->cities($account);
        if ($export) {
            $permitted = $permitted->filter(fn ($city) => $this->access->check($account, (int) $city->id, 'reports.export'))->values();
        }
        if ($permitted->isEmpty()) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return $permitted;
    }

    public function opened(WebAccount $account): void
    {
        $this->permitted($account, false);
        $this->audit->record($account->id, 'visits.results', 'succeeded');
    }

    /** @return list<string> the sortable columns of the answers table, in the order they are shown */
    public static function sortKeys(string $visit): array
    {
        return ['city', 'number', 'beneficiary', 'date', ...(str_starts_with($visit, 'M') ? ['visit_number', 'profit', 'result'] : [])];
    }

    /**
     * @return array<string, mixed> the filters, cleaned (view, visit = the family M / opening / closing, numbers = the M&E visit numbers, kind, from, to,
     *                              types, categories, subcategories, careers, last, cities, q, sort, dir); the old single type / category / subcategory / career and M1-M5 still work
     */
    public static function clean(array $input): array
    {
        $date = fn ($v) => is_string($v) && Fields::isDate($v) ? $v : null;
        $ints = fn (array $v, int $min = 1, int $max = PHP_INT_MAX) => array_values(array_unique(array_filter(array_map('intval', array_filter($v, 'is_scalar')), fn ($i) => $i >= $min && $i <= $max)));
        $many = function (string $plural, string $single) use ($input): array {
            $values = (array) ($input[$plural] ?? []);
            isset($input[$single]) && $input[$single] !== '' && $input[$single] !== null && $values[] = $input[$single];

            return $values;
        };

        $visit = in_array($input['visit'] ?? '', self::VISITS, true) ? $input['visit'] : 'M';
        $numbers = $ints((array) ($input['numbers'] ?? []), 1, 5);
        if (preg_match('/\AM([1-5])\z/', $visit, $m) === 1) {
            $visit = 'M';
            $numbers = $ints([...$numbers, (int) $m[1]], 1, 5);
        }
        [$sort, $dir] = TableSort::clean($input['sort'] ?? null, $input['dir'] ?? null, self::sortKeys($visit));

        return [
            'q' => mb_substr(trim(is_string($input['q'] ?? null) ? $input['q'] : ''), 0, 100), 'sort' => $sort, 'dir' => $sort === null ? null : $dir,
            'view' => in_array($input['view'] ?? '', self::VIEWS, true) ? $input['view'] : 'counts',
            'visit' => $visit, 'numbers' => $numbers,
            'kind' => in_array($input['kind'] ?? '', ['o', 'v'], true) ? $input['kind'] : 'o',
            'from' => $date($input['from'] ?? null), 'to' => $date($input['to'] ?? null),
            'types' => $ints($many('types', 'type')), 'categories' => $ints($many('categories', 'category')), 'subcategories' => $ints($many('subcategories', 'subcategory')), 'careers' => $ints($many('careers', 'career')),
            'last' => in_array($input['last'] ?? false, [true, 1, '1', 'on', 'true'], true),
            'cities' => array_values(array_filter(array_map('intval', (array) ($input['cities'] ?? [])))),
        ];
    }

    private function ids(Collection $permitted, array $filters): array
    {
        $all = $permitted->pluck('id')->map(fn ($id) => (int) $id)->all();
        $selected = array_values(array_intersect($filters['cities'], $all));

        return $selected !== [] ? $selected : $all;
    }

    private function me(array $filters): bool
    {
        return str_starts_with($filters['visit'], 'M');
    }

    /** The filtered visits (me_visits m, or visits v) joined to their project p. */
    private function base(array $cities, array $filters): Builder
    {
        $me = $this->me($filters);
        $query = $me
            ? DB::table('me_visits as m')->join('projects as p', 'p.id', '=', 'm.project_id')->whereNull('m.deleted_at')->where('m.kind', $filters['kind'])
            : DB::table('visits as m')->join('projects as p', 'p.id', '=', 'm.project_id')->whereNull('m.deleted_at')
                ->whereIn('m.kind', $filters['visit'] === 'opening' ? [strtoupper($filters['kind']).'-op'] : [strtoupper($filters['kind']).'-cl', ...($filters['kind'] === 'o' ? [VisitKinds::REHAB] : [])]);
        $query->whereIn('m.city_id', $cities)->whereNull('p.deleted_at');
        if ($me && $filters['numbers'] !== []) {
            $query->whereIn('m.visit_number', $filters['numbers']);
        }
        $filters['from'] && $query->where('m.visit_date', '>=', $filters['from']);
        $filters['to'] && $query->where('m.visit_date', '<=', $filters['to']);
        foreach (['types' => 'project_type_id', 'categories' => 'project_category_id', 'subcategories' => 'project_subcategory_id', 'careers' => 'career_id'] as $key => $column) {
            $filters[$key] !== [] && $query->whereIn('p.'.$column, $filters[$key]);
        }
        $this->search($query, (string) ($filters['q'] ?? ''), $me);

        return $query;
    }

    /** A project number ("DAM-12"), or every word in the project's name or the visited person's (M&E) / an applicant's names. */
    private function search(Builder $query, string $term, bool $me): void
    {
        if ($term === '') {
            return;
        }
        $number = ProjectNumberAllocator::parse($term);
        if ($number !== null) {
            $query->where('p.project_number', $number[1]);
            $number[0] !== null && $query->whereIn('p.city_id', DB::table('cities')->where('code', $number[0])->select('id'));

            return;
        }
        TableSearch::apply($query, ['p.name'], $term, function (Builder $any, string $word) use ($me) {
            $any->orWhereExists(function (Builder $e) use ($word, $me) {
                $e->selectRaw('1')->from('people as qp');
                $me ? $e->whereColumn('qp.id', 'm.person_id')
                    : $e->join('project_applicants as qa', 'qa.person_id', '=', 'qp.id')->whereColumn('qa.project_id', 'p.id')->whereNull('qa.deleted_at');
                $e->where(function (Builder $names) use ($word) {
                    foreach (['qp.first_name', 'qp.father_name', 'qp.last_name'] as $column) {
                        TableSearch::orLike($names, $column, $word);
                    }
                });
            });
        });
    }

    /** The order of the answers table and its file: the asked header column, then the visit date. */
    private function ordered(Builder $query, array $filters): Builder
    {
        $me = $this->me($filters);
        $person = function (string $column) use ($me) {
            $query = DB::table('people as sp');
            $me ? $query->whereColumn('sp.id', 'm.person_id')
                : $query->join('project_applicants as sa', 'sa.person_id', '=', 'sp.id')->whereColumn('sa.project_id', 'p.id')->whereNull('sa.deleted_at')
                    ->orderByRaw("CASE WHEN sa.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('sa.id');

            return $query->select('sp.'.$column)->limit(1);
        };
        $code = DB::table('cities as sc')->whereColumn('sc.id', 'm.city_id')->select('sc.code');
        $columns = [
            'city' => $code, 'number' => [$code, 'p.project_number'], 'beneficiary' => [$person('first_name'), $person('last_name')], 'date' => 'm.visit_date',
            'visit_number' => 'm.visit_number', 'profit' => 'm.profit', 'result' => 'm.result',
        ];
        TableSort::apply($query, array_intersect_key($columns, array_flip(self::sortKeys($filters['visit']))), $filters['sort'] ?? null, $filters['dir'] ?? null);

        return $query->orderBy('m.visit_date')->orderBy('m.id');
    }

    /** M&E "last visit per beneficiary": the highest number of each person among the filtered visits (desktop `onlyLastVisit`). */
    private function visitIds(array $cities, array $filters): ?array
    {
        if (! $this->me($filters) || ! $filters['last']) {
            return null;
        }
        $rows = $this->base($cities, $filters)->get(['m.id', 'm.person_id', 'm.visit_number', 'm.visit_date']);

        return $rows->groupBy('person_id')->map(fn ($g) => $g->sortByDesc(fn ($r) => sprintf('%05d|%s|%010d', (int) $r->visit_number, (string) $r->visit_date, (int) $r->id))->first()->id)
            ->map(fn ($id) => (int) $id)->values()->all();
    }

    private function filtered(array $cities, array $filters): Builder
    {
        $query = $this->base($cities, $filters);
        $ids = $this->visitIds($cities, $filters);
        if ($ids !== null) {
            $query->whereIn('m.id', $ids ?: [0]);
        }

        return $query;
    }

    /** @return array{types: Collection, categories: Collection, subcategories: Collection, careers: Collection} the choices of the catalogue filters (sub-categories of the chosen categories, careers of the chosen sub-categories) */
    public function options(array $filters): array
    {
        $rows = fn (string $table) => DB::table($table)->orderBy('sort_order')->orderBy('id');

        return [
            'types' => $rows('project_types')->get(['id', 'name_ar', 'name_en']),
            'categories' => $rows('project_categories')->get(['id', 'name_ar', 'name_en']),
            'subcategories' => $rows('project_subcategories')->when($filters['categories'] !== [], fn ($q) => $q->whereIn('project_category_id', $filters['categories']))->get(['id', 'name_ar', 'name_en']),
            'careers' => $filters['subcategories'] !== [] ? $rows('careers')->whereIn('project_subcategory_id', $filters['subcategories'])->get(['id', 'name_ar', 'name_en']) : collect(),
        ];
    }

    public function report(WebAccount $account, array $filters): array
    {
        $permitted = $this->permitted($account, false);
        $cities = $this->ids($permitted, $filters);
        $out = ['cityOptions' => $permitted, 'canExport' => $permitted->contains(fn ($c) => $this->access->check($account, (int) $c->id, 'reports.export')),
            ...$this->options($filters),
            'total' => (clone $this->filtered($cities, $filters))->count('m.id'),
            // The tabs: visits per family under every other filter (the visit numbers and "last only" belong to the M&E family).
            'families' => collect(self::FAMILIES)->mapWithKeys(fn ($family) => [$family => (clone $this->filtered($cities, ['visit' => $family] + $filters))->count('m.id')])->all()];
        if ($filters['view'] === 'counts') {
            return $out + ['counts' => $this->counts($cities, $filters)];
        }
        $rows = $this->ordered($this->filtered($cities, $filters), $filters)->select(['m.*', 'p.project_number', 'p.name as project_name'])->paginate(self::PER_PAGE);
        $ids = $rows->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        [$columns, $mapped] = $this->answers($rows->getCollection(), $filters);
        $rows->setCollection($mapped);

        return $out + ['columns' => $columns, 'rows' => $rows, 'rowIds' => $ids];
    }

    /**
     * Count of each answer per question: M&E by catalogue answer, opening/closing by stored choice of each slot.
     *
     * @return Collection<int, object{question: string, answers: list<object{name: string, count: int}>}>
     */
    private function counts(array $cities, array $filters): Collection
    {
        $visits = $this->filtered($cities, $filters)->select('m.id');
        if ($this->me($filters)) {
            $counts = DB::table('me_visit_answers as a')->whereIn('a.me_visit_id', $visits)->whereNull('a.deleted_at')->whereNotNull('a.me_answer_id')
                ->groupBy('a.me_question_id', 'a.me_answer_id')->select(['a.me_question_id', 'a.me_answer_id', DB::raw('COUNT(*) as total')])->get()
                ->groupBy('me_question_id');

            return $this->me->questionnaire($filters['kind'])->flatMap(fn ($s) => $s->questions)->map(fn ($q) => (object) [
                'question' => $q->name, 'answers' => $q->answers->map(fn ($a) => (object) ['name' => $a->name, 'count' => (int) (($counts[$q->id] ?? collect())->firstWhere('me_answer_id', $a->id)->total ?? 0)])->all(),
            ])->values();
        }
        $kind = $filters['visit'] === 'opening' ? strtoupper($filters['kind']).'-op' : strtoupper($filters['kind']).'-cl';
        $definition = VisitKinds::definition($kind);
        $counts = DB::table('visit_answers as a')->whereIn('a.visit_id', $visits)->whereNull('a.deleted_at')->whereIn('a.form', ['visit', 'office_monitoring'])
            ->groupBy('a.form', 'a.question_number', 'a.answer_value')->select(['a.form', 'a.question_number', 'a.answer_value', DB::raw('COUNT(*) as total')])->get();
        $out = collect();
        foreach ($definition['questions'] as $slot => $domain) {
            if ($domain === null) {
                continue;
            }
            $out->push((object) ['question' => __('visits.question', ['n' => VisitKinds::questionNumber($kind, $slot)]), 'answers' => collect($domain)->map(fn ($key, $value) => (object) [
                'name' => __('visits.choice.'.$key), 'count' => (int) ($counts->first(fn ($c) => $c->form === 'visit' && (int) $c->question_number === $slot && (int) $c->answer_value === $value)->total ?? 0)])->values()->all()]);
        }
        for ($slot = 1; $slot <= $definition['office']; $slot++) {
            $out->push((object) ['question' => __('visits.office.'.$definition['office_labels'].'.'.$slot), 'answers' => collect(VisitKinds::RATING)->map(fn ($key, $value) => (object) [
                'name' => __('visits.choice.'.$key), 'count' => (int) ($counts->first(fn ($c) => $c->form === 'office_monitoring' && (int) $c->question_number === $slot && (int) $c->answer_value === $value)->total ?? 0)])->values()->all()]);
        }

        return $out;
    }

    /** Columns and rows of the beneficiaries' answers for a page (or chunk) of visits. */
    private function answers(Collection $visits, array $filters): array
    {
        $ids = $visits->pluck('id')->map(fn ($id) => (int) $id)->all();
        $codes = DB::table('cities')->pluck('code', 'id');
        $base = ['city', 'number', 'beneficiary', 'date'];
        if ($this->me($filters)) {
            $questions = $this->me->questionnaire($filters['kind'])->flatMap(fn ($s) => $s->questions)->values();
            $people = DB::table('people')->whereIn('id', $visits->pluck('person_id')->unique()->all() ?: [0])->get(['id', 'first_name', 'last_name', 'father_name'])->keyBy('id');
            $given = DB::table('me_visit_answers as a')->leftJoin('me_answers as o', 'o.id', '=', 'a.me_answer_id')->whereIn('a.me_visit_id', $ids ?: [0])->whereNull('a.deleted_at')
                ->get(['a.me_visit_id', 'a.me_question_id', 'o.name_ar', 'o.name_en', 'a.notes'])->groupBy('me_visit_id');
            $en = app()->getLocale() === 'en';
            $columns = [...array_map(fn ($k) => __('visits.results.columns.'.$k), [...$base, 'visit_number', 'profit', 'result', 'evaluation']), ...$questions->pluck('name')->all(), __('visits.me.answer_1')];
            $rows = $visits->map(function ($v) use ($codes, $people, $given, $questions, $en) {
                $p = $people[$v->person_id] ?? null;
                $evaluation = $this->me->evaluation($v->result === null ? null : (int) $v->result);
                $answers = ($given[$v->id] ?? collect())->keyBy('me_question_id');

                return [(string) ($codes[$v->city_id] ?? ''), ProjectNumberAllocator::display((string) ($codes[$v->city_id] ?? ''), (int) $v->project_number),
                    $p === null ? '' : trim(trim(($p->first_name ?? '').' '.($p->last_name ?? '')).' ابن/ة '.($p->father_name ?? '')), Fields::day($v->visit_date),
                    (string) $v->visit_number, Money::canonical($v->profit) ?? '', $v->result === null ? '' : (int) $v->result, $evaluation ? ($en && $evaluation->name_en ? $evaluation->name_en : $evaluation->name_ar) : '',
                    ...$questions->map(fn ($q) => ($a = $answers->get($q->id)) === null ? '' : trim(($en && $a->name_en ? $a->name_en : (string) $a->name_ar).($a->notes ? ' · '.$a->notes : '')))->all(),
                    (string) ($v->answer_1 ?? '')];
            });

            return [$columns, $rows];
        }
        $kind = $filters['visit'] === 'opening' ? strtoupper($filters['kind']).'-op' : strtoupper($filters['kind']).'-cl';
        $definition = VisitKinds::definition($kind);
        $names = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $visits->pluck('project_id')->unique()->all() ?: [0])
            ->whereNull('a.deleted_at')->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name', 'pe.father_name'])
            ->groupBy('project_id')->map(fn ($g) => trim(trim(($g->first()->first_name ?? '').' '.($g->first()->last_name ?? '')).' ابن/ة '.($g->first()->father_name ?? '')));
        $given = DB::table('visit_answers')->whereIn('visit_id', $ids ?: [0])->whereNull('deleted_at')->get()->groupBy('visit_id');
        $columns = array_map(fn ($k) => __('visits.results.columns.'.$k), $base);
        foreach (array_keys($definition['questions']) as $slot) {
            $columns[] = __('visits.question', ['n' => VisitKinds::questionNumber($kind, $slot)]);
        }
        for ($slot = 1; $slot <= $definition['office']; $slot++) {
            $columns[] = __('visits.office.'.$definition['office_labels'].'.'.$slot);
        }
        $columns[] = $definition['phase'] === 'closing' ? __('visits.question', ['n' => 8]) : __('visits.fields.indicators');
        if ($definition['comments']) {
            $columns[] = __('visits.fields.office_comments');
        }
        $label = function (?object $a, array $domain): string {
            if ($a === null) {
                return '';
            }
            $value = $a->answer_value === null ? VisitKinds::UNSET : (int) $a->answer_value;

            return trim((isset($domain[$value]) ? __('visits.choice.'.$domain[$value]) : '').($a->answer_text ? ' · '.$a->answer_text : ''), ' ·');
        };
        $rows = $visits->map(function ($v) use ($codes, $names, $given, $definition, $label) {
            $answers = $given[$v->id] ?? collect();
            $row = [(string) ($codes[$v->city_id] ?? ''), ProjectNumberAllocator::display((string) ($codes[$v->city_id] ?? ''), (int) $v->project_number), $names[$v->project_id] ?? '', Fields::day($v->visit_date)];
            foreach ($definition['questions'] as $slot => $domain) {
                $row[] = $label($answers->first(fn ($a) => $a->form === 'visit' && (int) $a->question_number === $slot), $domain ?? []);
            }
            for ($slot = 1; $slot <= $definition['office']; $slot++) {
                $row[] = $label($answers->first(fn ($a) => $a->form === 'office_monitoring' && (int) $a->question_number === $slot), VisitKinds::RATING);
            }
            $row[] = (string) ($v->indicators ?? '');
            if ($definition['comments']) {
                $row[] = (string) ($v->office_comments ?? '');
            }

            return $row;
        });

        return [$columns, $rows];
    }

    /** @return array{0: list<string>, 1: iterable<list<mixed>>} headings and rows of the export, audited before the first byte */
    public function export(WebAccount $account, array $filters): array
    {
        $permitted = $this->permitted($account, true);
        $cities = $this->ids($permitted, $filters);
        $this->audit->record($account->id, 'reports.exported', 'succeeded');
        if ($filters['view'] === 'counts') {
            $rows = [];
            foreach ($this->counts($cities, $filters) as $q) {
                foreach ($q->answers as $a) {
                    $rows[] = [$q->question, $a->name, $a->count];
                }
            }

            return [[__('visits.results.columns.question'), __('visits.results.columns.answer'), __('visits.results.columns.count')], $rows];
        }
        $query = PickedRows::narrow($this->ordered($this->filtered($cities, $filters), $filters), 'm.id', $filters)->select(['m.*', 'p.project_number', 'p.name as project_name']);
        [$columns] = $this->answers(collect(), $filters);

        return [$columns, (function () use ($query, $filters) {
            foreach ($query->lazy(500)->chunk(500) as $chunk) {
                foreach ($this->answers(collect($chunk->all()), $filters)[1] as $row) {
                    yield $row;
                }
            }
        })()];
    }
}
