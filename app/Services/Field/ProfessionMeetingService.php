<?php

declare(strict_types=1);

namespace App\Services\Field;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Finance\Fields;
use App\Services\ProjectNumberAllocator;
use App\Support\ContactAccess;
use App\Support\TableTools\TableSearch;
use App\Support\TableTools\TableSort;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Profession meetings (M4.15; desktop `ProfessionMeetings_Form`) on the unified schema: a survey of the practitioners of one or more
 * professions in a city, followed by the minutes.
 *  - incomplete drafts can be saved; final edits keep the meeting final unless an administrator explicitly reopens it;
 *  - new participant and attendee links require a funded or finished project in a selected profession and the same city;
 *  - the participant questions (19-22) are the participants' interests, reported by `report()`;
 *  - readers hold `profession_meetings.view`, writers `.manage`, deleters `.delete` (administrator and data entry), per city.
 * The survey (sections, questions, options) is shared by every city. Detail rows are replaced as a whole on every save, as on the desktop.
 */
final class ProfessionMeetingService
{
    public const PER_PAGE = 30;

    /** The sortable columns of the meetings list. */
    public const SORT_KEYS = ['date', 'career', 'city', 'place', 'invited', 'attendance', 'absent', 'state'];

    /** Competition levels of question 6, by sort order (`SaveCompetitionRows`). */
    public const LEVELS = [1 => 'منافسة شديدة', 2 => 'منافسة متوسطة', 3 => 'منافسة ضعيفة'];

    public const DEFAULT_CHALLENGES = ['الوضع الاقتصادي', 'اليد العاملة', 'التسويق', 'مكان المشروع', 'نقص المعدات', 'تنفيذ مرحلة من مراحل عملك خارج مكان المشروع'];

    /** The most beneficiaries the eligibility list shows at once (highest project numbers first). */
    public const BENEFICIARY_LIMIT = 300;

    /** Participant questions: who can provide content, trainers, trainees, bazaar (the participants' interests). */
    public const INTEREST_QUESTIONS = [19, 20, 21, 22];

    /** Q9 (as on the desktop): its plain "no guild and no clear reference" option cannot be ticked with the other two. */
    public const GUILD_QUESTION = 9;

    private const MAX_ROWS = 200;

    private const CHILDREN = ['profession_meeting_careers', 'profession_meeting_answers', 'profession_meeting_option_answers', 'profession_meeting_participants', 'profession_meeting_attendees',
        'profession_meeting_brands', 'profession_meeting_challenges', 'profession_meeting_competitions', 'profession_meeting_equipment', 'profession_meeting_seasons', 'profession_meeting_minutes'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit) {}

    private function authorize(WebAccount $account, int $city, string ...$capabilities): void
    {
        foreach (['profession_meetings.view', ...$capabilities] as $capability) {
            if (! $this->access->check($account, $city, $capability)) {
                $this->audit->record($account->id, 'access.denied', 'denied', $city);
                abort(403);
            }
        }
    }

    private function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => __('field.meeting.errors.'.$key, $replace)]);
    }

    public function cities(WebAccount $account, string $capability = 'profession_meetings.view'): Collection
    {
        return $this->access->cities($account, $capability);
    }

    /** Local name of a lookup row. */
    private function name(object $row): string
    {
        return app()->isLocale('en') && ($row->name_en ?? '') !== '' ? (string) $row->name_en : (string) $row->name_ar;
    }

    // ---------------------------------------------------------------- list

    /**
     * Who may open the list: refused (and audited) without `profession_meetings.view` in any city. `$record` writes the visit once, when
     * the page opens (the Livewire list rechecks on every round trip without recording again).
     *
     * @return array{cities: Collection, creatable: Collection}
     */
    public function listAccess(WebAccount $account, bool $record = true): array
    {
        $permitted = $this->cities($account);
        if ($permitted->isEmpty()) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $record && $this->audit->record($account->id, 'profession_meetings.list', 'succeeded');

        return ['cities' => $permitted, 'creatable' => $this->cities($account, 'profession_meetings.manage')];
    }

    /** The search box: every word in the place or in the name of any profession of the meeting (its list, or the single one of an older record). */
    public static function applySearch(Builder $query, string $term): void
    {
        TableSearch::apply($query, ['profession_meetings.place'], $term, function (Builder $any, string $word) {
            $any->orWhereExists(fn (Builder $e) => $e->selectRaw('1')->from('careers as qc')
                ->where(fn (Builder $mine) => $mine->whereColumn('qc.id', 'profession_meetings.career_id')->orWhereIn('qc.id', fn (Builder $list) => $list->select('qmc.career_id')->from('profession_meeting_careers as qmc')
                    ->whereColumn('qmc.profession_meeting_id', 'profession_meetings.id')->whereNull('qmc.deleted_at')))
                ->where(function (Builder $names) use ($word) {
                    TableSearch::orLike($names, 'qc.name_ar', $word);
                    TableSearch::orLike($names, 'qc.name_en', $word);
                }));
        });
    }

    /**
     * One page of the list from the filtered dataset query (MeetingsSearchDataset: `profession_meetings` and `ci` aliases): sorted, with the
     * professions of each meeting and its city name in the current language.
     */
    public function list(EloquentBuilder $filtered, mixed $sort, mixed $dir, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $query = $filtered->toBase();
        // The career as the list shows it first: the meeting's first listed profession, else the single one of an older record.
        $career = app()->isLocale('en') ? "COALESCE(NULLIF(sc.name_en, ''), sc.name_ar)" : 'sc.name_ar';
        $listed = DB::table('profession_meeting_careers as smc')->join('careers as sc', 'sc.id', '=', 'smc.career_id')->whereColumn('smc.profession_meeting_id', 'profession_meetings.id')
            ->whereNull('smc.deleted_at')->orderBy('smc.id')->selectRaw($career)->limit(1);
        $single = DB::table('careers as sc')->whereColumn('sc.id', 'profession_meetings.career_id')->selectRaw($career);
        TableSort::apply($query, [
            'date' => 'profession_meetings.meeting_date',
            'career' => 'COALESCE(('.$listed->toSql().'), ('.$single->toSql().'))',
            'city' => app()->isLocale('en') ? 'ci.name_en' : 'ci.name_ar', 'place' => "NULLIF(profession_meetings.place, '')", 'invited' => 'profession_meetings.invited_count',
            'attendance' => 'profession_meetings.attendance_count', 'absent' => 'profession_meetings.absence_count', 'state' => 'profession_meetings.record_state',
        ], $sort, $dir);
        $rows = $query->orderByDesc('profession_meetings.meeting_date')->orderByDesc('profession_meetings.id')
            ->select(['profession_meetings.id', 'profession_meetings.city_id', 'profession_meetings.career_id', 'profession_meetings.meeting_date', 'profession_meetings.place',
                'profession_meetings.invited_count', 'profession_meetings.attendance_count', 'profession_meetings.absence_count', 'profession_meetings.record_state',
                'ci.name_ar as city_ar', 'ci.name_en as city_en'])
            ->paginate($perPage);
        $careers = DB::table('profession_meeting_careers as mc')->join('careers as c', 'c.id', '=', 'mc.career_id')->whereIn('mc.profession_meeting_id', $rows->getCollection()->pluck('id')->all() ?: [0])
            ->whereNull('mc.deleted_at')->orderBy('mc.id')->get(['mc.profession_meeting_id', 'c.name_ar', 'c.name_en'])->groupBy('profession_meeting_id');
        $fallback = DB::table('careers')->whereIn('id', $rows->getCollection()->pluck('career_id')->filter()->all() ?: [0])->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $rows->setCollection($rows->getCollection()->map(function ($row) use ($careers, $fallback) {
            $names = ($careers[$row->id] ?? collect())->map(fn ($c) => $this->name($c))->all();
            $row->careers = $names !== [] ? $names : ($row->career_id && isset($fallback[$row->career_id]) ? [$this->name($fallback[$row->career_id])] : []);
            $row->city = app()->isLocale('en') ? $row->city_en : $row->city_ar;

            return $row;
        }));

        return $rows;
    }

    /** Years that have meetings in the cities, newest first (portable: no SQL date function). */
    private function years(array $cities): Collection
    {
        return DB::table('profession_meetings')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNotNull('meeting_date')->pluck('meeting_date')
            ->map(fn ($d) => (int) substr((string) $d, 0, 4))->unique()->sortDesc()->values();
    }

    /** The year and profession choices of the statistics filters. @return array{years: Collection, careers: Collection} */
    public function reportOptions(WebAccount $account): array
    {
        return ['years' => $this->years($this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'careers' => DB::table('careers')->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en'])];
    }

    // ------------------------------------------------------------- catalog

    /** The survey: sections with their questions and options (shared by every city). */
    public function catalog(): array
    {
        $options = DB::table('profession_options')->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get()->groupBy('profession_question_id');
        $questions = DB::table('profession_questions')->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get()->map(function ($q) use ($options) {
            $q->options = ($options[$q->id] ?? collect())->values();
            $q->label = $this->name($q);

            return $q;
        });
        $sections = DB::table('profession_sections')->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get()->map(function ($s) use ($questions) {
            $s->label = $this->name($s);
            $s->questions = $questions->where('profession_section_id', $s->id)->values();

            return $s;
        });

        return ['sections' => $sections, 'questions' => $questions];
    }

    /** The option of a question that excludes the others (Q9's "none"), or null when the question has none. */
    public static function exclusiveOption(object $question): ?int
    {
        if ((int) $question->number !== self::GUILD_QUESTION || $question->answer_type !== 'multi_option') {
            return null;
        }
        $plain = $question->options->filter(fn ($option) => ! $option->has_details && ! $option->is_other);

        return $plain->count() === 1 ? (int) $plain->first()->id : null;
    }

    /** Professions for the selector, with the sub-category name. */
    /**
     * The specializations already stored, for the form's autocomplete: from the projects and from earlier meetings
     * (attendees, survey participants and equipment rows), most used first. Blank, dash-only and deleted values are left out.
     *
     * @return list<string>
     */
    public function specialities(int $limit = 500): array
    {
        $sources = [['projects', 'speciality'], ['profession_meeting_attendees', 'speciality'], ['profession_meeting_participants', 'speciality'], ['profession_meeting_equipment', 'specialization']];
        $union = null;
        foreach ($sources as [$table, $column]) {
            $part = DB::table($table)->selectRaw("TRIM({$column}) as value")->whereNull('deleted_at')->whereNotNull($column)->whereRaw("TRIM({$column}) <> ''");
            $union = $union === null ? $part : $union->unionAll($part);
        }

        return DB::query()->fromSub($union, 'u')->selectRaw('value, COUNT(*) as uses')->groupBy('value')
            ->orderByDesc('uses')->orderBy('value')->limit($limit)->pluck('value')
            ->map(fn ($value) => (string) $value)
            ->reject(fn (string $value) => preg_match('/^[\p{Pd}\s.]+$/u', $value) === 1)
            ->values()->all();
    }

    /**
     * The "other" and details texts already written for each option, most used first (owner, 21 Dec 2026): one grouped query on the
     * indexed option column, at most $perOption values each, so the form can suggest them while typing.
     *
     * @return array<int, list<string>>
     */
    public function optionTexts(int $perOption = 30): array
    {
        $texts = [];
        DB::table('profession_meeting_option_answers as oa')
            ->join('profession_meetings as m', 'm.id', '=', 'oa.profession_meeting_id')
            ->whereNull('oa.deleted_at')->whereNull('m.deleted_at')->whereNotNull('oa.other_text')->whereRaw("TRIM(oa.other_text) <> ''")
            ->selectRaw('oa.profession_option_id as option_id, TRIM(oa.other_text) as value, COUNT(*) as uses')
            ->groupBy('oa.profession_option_id', DB::raw('TRIM(oa.other_text)'))
            ->orderByDesc('uses')->orderBy('value')->limit(5000)->get()
            ->each(function ($row) use (&$texts, $perOption) {
                $list = &$texts[(int) $row->option_id];
                $list ??= [];
                count($list) < $perOption && $list[] = (string) $row->value;
            });

        return $texts;
    }

    public function careers(): Collection
    {
        return DB::table('careers as c')->leftJoin('project_subcategories as s', 's.id', '=', 'c.project_subcategory_id')->where('c.is_active', 1)->orderBy('c.sort_order')->orderBy('c.id')
            ->get(['c.id', 'c.name_ar', 'c.name_en', 's.id as category_id', 's.name_ar as sub_ar', 's.name_en as sub_en'])->map(function ($c) {
                $c->label = $this->name($c);
                $c->sub = app()->isLocale('en') && $c->sub_en ? $c->sub_en : $c->sub_ar;

                return $c;
            });
    }

    // ---------------------------------------------------------------- form

    public function paperRegistrars(int $city): Builder
    {
        return DB::table('web_accounts as a')->whereNull('a.disabled_at')
            ->whereExists(fn (Builder $roles) => $roles->selectRaw('1')->from('account_city_roles as r')
                ->whereColumn('r.account_id', 'a.id')->where('r.city_id', $city)->whereNull('r.revoked_at'));
    }

    public function blank(): array
    {
        return [
            'paperRegistrar' => '',
            'careerIds' => [], 'date' => '', 'place' => '', 'invited' => '', 'attendance' => '', 'opt' => [], 'tx' => [],
            'comp' => [1 => ['n' => '', 'reason' => ''], 2 => ['n' => '', 'reason' => ''], 3 => ['n' => '', 'reason' => '']], 'seasons' => [['n' => '', 'from' => '', 'to' => '', 'reason' => '']],
            'equipment' => [['spec' => '', 'items' => '']], 'challenges' => array_map(fn ($c) => ['name' => $this->challengeLabel($c), 'n' => '', 'solution' => ''], self::DEFAULT_CHALLENGES),
            'brands' => '', 'part' => [], 'attendees' => [], 'minutes' => [], 'notes' => '',
        ];
    }

    private function challengeLabel(string $name): string
    {
        $index = array_search($name, self::DEFAULT_CHALLENGES, true);

        return app()->isLocale('en') && $index !== false ? __('field.meeting.default_challenges.'.$index) : $name;
    }

    private function load(int $id): object
    {
        $meeting = DB::table('profession_meetings')->where('id', $id)->whereNull('deleted_at')->first();
        abort_if($meeting === null, 404);

        return $meeting;
    }

    /**
     * Read model of a meeting for the form page: the meeting row, its state array and what the account may do with it.
     *
     * @return array{meeting: object, city: object, state: array, canManage: bool, canDelete: bool, canReopen: bool, locked: bool, version: string}
     */
    public function form(WebAccount $account, int $id): array
    {
        $meeting = $this->load($id);
        $city = (int) $meeting->city_id;
        $this->authorize($account, $city);
        $this->audit->record($account->id, 'profession_meetings.view', 'succeeded', $city, subjectType: 'meeting_entity', subjectId: $id);
        $final = $meeting->record_state === 'final';

        return [
            'meeting' => $meeting, 'city' => DB::table('cities')->where('id', $city)->first(), 'state' => $this->state($meeting),
            'canManage' => $this->access->check($account, $city, 'profession_meetings.manage'), 'canDelete' => $this->access->check($account, $city, 'profession_meetings.delete'),
            'canReopen' => $final && $this->access->check($account, $city, 'accounts.manage'), 'locked' => $final, 'version' => (string) $meeting->updated_at,
        ];
    }

    /** A new meeting's access check: the writer of the city. */
    public function create(WebAccount $account, int $city): object
    {
        $this->authorize($account, $city, 'profession_meetings.manage');

        return DB::table('cities')->where('id', $city)->firstOrFail();
    }

    /** The stored meeting in the shape the form edits it. */
    public function state(object $meeting): array
    {
        $id = (int) $meeting->id;
        $rows = fn (string $table) => DB::table($table)->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('id')->get();
        $state = $this->blank();
        $state['paperRegistrar'] = (string) $meeting->paper_registrar_account_id;
        $careerIds = DB::table('profession_meeting_careers')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('id')->pluck('career_id')->map(fn ($c) => (int) $c)->all();
        $state['careerIds'] = $careerIds !== [] ? $careerIds : ($meeting->career_id ? [(int) $meeting->career_id] : []);
        $state['date'] = Fields::day($meeting->meeting_date);
        $state['place'] = (string) $meeting->place;
        $state['invited'] = $meeting->invited_count === null ? '' : (string) $meeting->invited_count;
        $state['attendance'] = $meeting->attendance_count === null ? '' : (string) $meeting->attendance_count;
        $state['notes'] = (string) $meeting->minutes_notes;
        foreach ($rows('profession_meeting_option_answers') as $r) {
            $state['opt'][(int) $r->profession_option_id] = ['on' => (bool) $r->is_selected, 'n' => $r->rank_value === null ? '' : (string) $r->rank_value, 'text' => (string) $r->other_text];
        }
        foreach ($rows('profession_meeting_answers') as $r) {
            $state['tx'][(int) $r->profession_question_id] = (string) $r->value_text;
        }
        foreach (DB::table('profession_meeting_competitions')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('id')->get() as $i => $r) {
            $level = array_search($r->competition_level, self::LEVELS, true) ?: $i + 1;
            $state['comp'][$level] = ['n' => $r->count_value === null ? '' : (string) $r->count_value, 'reason' => (string) $r->reason];
        }
        $seasons = DB::table('profession_meeting_seasons')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
        $seasons->isNotEmpty() && $state['seasons'] = $seasons->map(fn ($r) => ['n' => $r->season_count === null ? '' : (string) $r->season_count, 'from' => (string) $r->from_period, 'to' => (string) $r->to_period, 'reason' => (string) $r->reason])->all();
        $equipment = DB::table('profession_meeting_equipment')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
        $equipment->isNotEmpty() && $state['equipment'] = $equipment->map(fn ($r) => ['spec' => (string) $r->specialization, 'items' => (string) $r->equipment])->all();
        $challenges = DB::table('profession_meeting_challenges')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
        $challenges->isNotEmpty() && $state['challenges'] = $challenges->map(fn ($r) => ['name' => $this->challengeLabel((string) $r->challenge), 'n' => $r->challenge_count === null ? '' : (string) $r->challenge_count, 'solution' => (string) $r->suggested_solution])->all();
        $state['brands'] = DB::table('profession_meeting_brands')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->pluck('brand_name')->implode("\n");
        $numbers = $this->numbers(DB::table('profession_meeting_participants')->where('profession_meeting_id', $id)->whereNull('deleted_at')->pluck('project_id')
            ->merge(DB::table('profession_meeting_attendees')->where('profession_meeting_id', $id)->whereNull('deleted_at')->pluck('project_id')));
        foreach (DB::table('profession_meeting_participants')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get() as $r) {
            $state['part'][(int) $r->profession_question_id][] = ['project' => $numbers[$r->project_id] ?? '', 'name' => (string) $r->person_name, 'speciality' => (string) $r->speciality];
        }
        foreach (DB::table('profession_meeting_attendees')->where('profession_meeting_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get() as $r) {
            $state['attendees'][] = ['project' => $numbers[$r->project_id] ?? '', 'name' => (string) $r->attendee_name, 'speciality' => (string) $r->speciality];
        }
        foreach (DB::table('profession_meeting_minutes')->where('profession_meeting_id', $id)->whereNull('deleted_at')->get() as $r) {
            $state['minutes'][(int) $r->profession_section_id] = (string) $r->notes;
        }

        return $state;
    }

    /** Display numbers (CITY-####) of the given project ids. */
    private function numbers(Collection $projectIds): array
    {
        $ids = $projectIds->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereIn('p.id', $ids)->get(['p.id', 'c.code', 'p.project_number'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => ProjectNumberAllocator::display((string) $p->code, (int) $p->project_number)])->all();
    }

    /**
     * Eligibility check: the beneficiaries of the meeting's professions in the city (project, state, funded or not), to pick participants
     * and attendees from. Needs only the meeting's view permission.
     *
     * @param  list<int>  $careerIds
     */
    public function beneficiaries(WebAccount $account, int $city, array $careerIds, string $search = ''): Collection
    {
        $this->authorize($account, $city);
        if ($careerIds === []) {
            return collect();
        }
        $query = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.city_id', $city)->whereIn('p.career_id', array_map('intval', $careerIds))->whereNull('p.deleted_at');
        $query->whereExists($this->eligibleProjectState(...));
        $exact = $this->searchBeneficiaries($query, trim($search));
        $exact !== null && $query->orderByRaw('CASE WHEN p.project_number = ? THEN 0 ELSE 1 END', [$exact]);
        $projects = $query->orderByDesc('p.project_number')->limit(self::BENEFICIARY_LIMIT)->get(['p.id', 'p.project_number', 'p.speciality', 'c.code']);
        $ids = $projects->pluck('id')->all() ?: [0];
        $states = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->whereIn('h.project_id', $ids)->where('h.is_current', true)->whereNull('h.deleted_at')
            ->get(['h.project_id', 's.name_ar', 's.name_en'])->keyBy('project_id');
        $funded = DB::table('loans')->whereIn('project_id', $ids)->whereNull('deleted_at')->distinct()->pluck('project_id')->flip();
        $people = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $ids)->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name', 'pe.father_name'])->groupBy('project_id');

        return $projects->map(function ($p) use ($states, $funded, $people) {
            $who = ($people[$p->id] ?? collect())->first();

            return (object) [
                'project' => ProjectNumberAllocator::display((string) $p->code, (int) $p->project_number),
                'speciality' => (string) $p->speciality,
                // The name is copied into the attendee row and saved, so it always uses the Arabic joiner, whatever the screen language.
                'name' => $who === null ? '' : self::personName($who->first_name, $who->last_name, $who->father_name),
                'state' => isset($states[$p->id]) ? $this->name($states[$p->id]) : '—', 'funded' => isset($funded[$p->id]),
            ];
        });
    }

    private function eligibleProjectState(Builder $query): void
    {
        $query->selectRaw('1')->from('project_state_history as h')
            ->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')
            ->where(function (Builder $states) {
                $states->whereIn('s.name_en', ['Funded', 'Finished'])->orWhereIn('s.name_ar', ['ممول', 'منتهي']);
            });
    }

    /**
     * Narrows the eligibility list before it is cut: a project number, or every word in a name of one of the project's people.
     * A bare number matches as a prefix while it is typed; with the city code (DAM-5) only that exact project is listed.
     * Returns the typed number, so the exact match is listed first.
     */
    private function searchBeneficiaries(Builder $query, string $term): ?int
    {
        if ($term === '') {
            return null;
        }
        $number = ProjectNumberAllocator::parse($term);
        if ($number !== null) {
            if ($number[0] !== null) {
                $query->where('c.code', $number[0])->where('p.project_number', $number[1]);
            } else {
                $query->whereRaw('CAST(p.project_number AS CHAR) LIKE ?', [$number[1].'%']);
            }

            return (int) $number[1];
        }
        $query->whereExists(function (Builder $e) use ($term) {
            $e->selectRaw('1')->from('project_applicants as qa')->join('people as qp', 'qp.id', '=', 'qa.person_id')->whereColumn('qa.project_id', 'p.id')->whereNull('qa.deleted_at');
            TableSearch::apply($e, ['qp.first_name', 'qp.father_name', 'qp.last_name'], $term);
        });

        return null;
    }

    /** A beneficiary's name as saved on an attendee row: always with the Arabic joiner, so saved names do not depend on the screen language. */
    public static function personName(?string $first, ?string $last, ?string $father): string
    {
        return trim(trim(($first ?? '').' '.($last ?? '')).' '.__('staff.tasks.son_of', [], 'ar').' '.($father ?? ''));
    }

    // ---------------------------------------------------------------- save

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : (is_numeric($value) ? (string) $value : '');
    }

    private function nullable(mixed $value): ?string
    {
        $text = $this->text($value);

        return $text === '' ? null : $text;
    }

    /** A whole-number field: blank is null, anything but digits is refused. */
    private function whole(mixed $value, string $field, callable $reject): ?int
    {
        $text = $this->text($value);
        if ($text === '') {
            return null;
        }
        if (preg_match('/\A\d{1,6}\z/', $text) !== 1) {
            $reject($field, 'number');

            return null;
        }

        return (int) $text;
    }

    /** Rows of a submitted table without the completely blank ones. */
    private function rows(mixed $raw, array $keys): array
    {
        $rows = [];
        foreach (array_slice(array_values(is_array($raw) ? $raw : []), 0, self::MAX_ROWS) as $row) {
            $row = is_array($row) ? $row : [];
            $clean = [];
            foreach ($keys as $key) {
                $clean[$key] = $this->text($row[$key] ?? '');
            }
            implode('', $clean) !== '' && $rows[] = $clean;
        }

        return $rows;
    }

    /**
     * Saves a meeting as a draft, or as final when `$final` (every answer then required; the meeting locks). A new meeting needs
     * `$city`. Returns the meeting id. A stale `$version` (the meeting's updated_at as the page loaded it) is refused.
     */
    public function save(WebAccount $account, ?int $id, ?int $city, array $state, bool $final, string $version): int
    {
        return DB::transaction(function () use ($account, $id, $city, $state, $final, $version) {
            $meeting = null;
            if ($id !== null) {
                $meeting = DB::table('profession_meetings')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
                abort_if($meeting === null, 404);
                $city = (int) $meeting->city_id;
            }
            abort_if($city === null, 404);
            $this->authorize($account, $city, 'profession_meetings.manage');
            if ($meeting !== null) {
                abort_unless(hash_equals((string) $meeting->updated_at, $version), 409, 'The meeting changed. Reload before saving.');
                $meeting->record_state === 'final' && ! $final && $this->fail('state', 'locked');
            }
            $plan = $this->plan($city, $id, $state, $final, $meeting?->paper_registrar_account_id);
            $now = now()->format('Y-m-d H:i:s');
            $header = $plan['header'] + ['record_state' => $final ? 'final' : 'draft', 'edited_by_account_id' => $account->id, 'updated_at' => $now];
            if ($meeting === null) {
                $id = (int) DB::table('profession_meetings')->insertGetId($header + ['city_id' => $city, 'program_registrar_account_id' => $account->id, 'created_at' => $now]);
            } else {
                DB::table('profession_meetings')->where('id', $id)->update($header);
            }
            foreach (self::CHILDREN as $table) {
                DB::table($table)->where('profession_meeting_id', $id)->delete();
            }
            foreach ($plan['children'] as $table => $rows) {
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table($table)->insert(array_map(fn ($row) => $row + ['city_id' => $city, 'profession_meeting_id' => $id, 'created_at' => $now, 'updated_at' => $now], $chunk));
                }
            }
            $this->audit->record($account->id, 'profession_meetings.saved', 'succeeded', $city, subjectType: 'meeting_entity', subjectId: $id,
                details: [['field' => 'state', 'before' => $meeting?->record_state, 'after' => $final ? 'final' : 'draft']]);

            return $id;
        });
    }

    /** Recheck a form without saving or changing its status. */
    public function validateForm(WebAccount $account, int $city, ?int $meetingId, array $state, bool $final): void
    {
        $this->authorize($account, $city, 'profession_meetings.manage');
        $existingRegistrar = $meetingId === null ? null : DB::table('profession_meetings')
            ->where('id', $meetingId)->where('city_id', $city)->whereNull('deleted_at')->value('paper_registrar_account_id');

        $this->plan($city, $meetingId, $state, $final, $existingRegistrar === null ? null : (int) $existingRegistrar);
    }

    /** Validates the submission and builds the header and the child rows. Drafts require a profession, date and place. */
    private function plan(int $city, ?int $meetingId, array $s, bool $final, ?int $existingPaperRegistrar): array
    {
        $errors = [];
        $reject = function (string $field, string $key, array $replace = []) use (&$errors): void {
            $errors[$field][] = __('field.meeting.errors.'.$key, $replace);
        };

        $paperRegistrarValue = $this->nullable($s['paperRegistrar'] ?? null);
        $paperRegistrar = $paperRegistrarValue === null ? null : filter_var($paperRegistrarValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($paperRegistrar === false || ($paperRegistrar !== null && $paperRegistrar !== $existingPaperRegistrar
            && ! $this->paperRegistrars($city)->where('a.id', $paperRegistrar)->exists())) {
            $reject('paperRegistrar', 'paper_registrar');
        }

        $careerIds = array_values(array_unique(array_map('intval', is_array($s['careerIds'] ?? null) ? $s['careerIds'] : [])));
        $careerIds !== [] || $reject('careerIds', 'career');
        $careers = DB::table('careers')->whereIn('id', $careerIds)->get()->keyBy('id');
        count($careers) === count($careerIds) || $reject('careerIds', 'career');
        $date = $this->nullable($s['date'] ?? '');
        ($date !== null && Fields::isDate($date)) || $reject('date', 'date');
        $place = $this->text($s['place'] ?? '');
        ($place !== '' && mb_strlen($place) <= 200) || $reject('place', 'place');
        $invited = $this->whole($s['invited'] ?? null, 'invited', $reject);
        $attendance = $this->whole($s['attendance'] ?? null, 'attendance', $reject);
        ($invited === null || $attendance === null || $attendance <= $invited) || $reject('attendance', 'attendance_over');
        if ($final) {
            ($invited ?? 0) > 0 || $reject('invited', 'invited');
            ($attendance ?? 0) > 0 || $reject('attendance', 'attendance');
        }
        $catalog = $this->catalog();
        $c = array_fill_keys(['profession_meeting_careers', 'profession_meeting_answers', 'profession_meeting_option_answers', 'profession_meeting_participants', 'profession_meeting_attendees',
            'profession_meeting_brands', 'profession_meeting_challenges', 'profession_meeting_competitions', 'profession_meeting_equipment', 'profession_meeting_seasons', 'profession_meeting_minutes'], []);
        foreach ($careerIds as $careerId) {
            $c['profession_meeting_careers'][] = ['career_id' => $careerId];
        }
        $opt = is_array($s['opt'] ?? null) ? $s['opt'] : [];
        $tx = is_array($s['tx'] ?? null) ? $s['tx'] : [];
        foreach ($catalog['questions'] as $q) {
            $field = 'question'.$q->id;
            $n = (string) $q->number;
            if (in_array($q->answer_type, ['option_number', 'multi_option'], true)) {
                $chosen = 0;
                $exclusive = self::exclusiveOption($q);
                $noneTicked = $exclusive !== null && ! empty($opt[$exclusive]['on'] ?? null);
                foreach ($q->options as $o) {
                    $row = is_array($opt[$o->id] ?? null) ? $opt[$o->id] : [];
                    if ($noneTicked && (int) $o->id !== $exclusive && empty($row['on'])) {
                        continue; // Q9 "none": the unticked options keep no guild or reference name.
                    }
                    $count = $q->answer_type === 'option_number' ? $this->whole($row['n'] ?? null, $field, $reject) : null;
                    $on = $q->answer_type === 'option_number' ? ($count ?? 0) > 0 : ! empty($row['on']);
                    $other = ($o->has_details || $o->is_other) ? $this->nullable($row['text'] ?? null) : null;
                    if (! $on && $count === null && ($final || $other === null)) {
                        continue;
                    }
                    $chosen += (int) ($on || $count !== null);
                    mb_strlen((string) $other) <= 255 || $reject($field, 'long');
                    (! $on || $other !== null || (! $o->has_details && ! $o->is_other) || ! $final) || $reject($field, 'other_text', ['n' => $n]);
                    $c['profession_meeting_option_answers'][] = ['profession_option_id' => (int) $o->id, 'is_selected' => (int) $on, 'rank_value' => $count, 'other_text' => $other];
                }
                if ($final && $chosen === 0) {
                    $reject($field, 'answer', ['n' => $n]);
                }
                $exclusive = self::exclusiveOption($q);
                $ticked = $exclusive === null ? [] : array_keys(array_filter($opt, fn ($row, $id) => is_array($row) && ! empty($row['on'])
                    && $q->options->contains('id', (int) $id), ARRAY_FILTER_USE_BOTH));
                ($exclusive === null || ! in_array($exclusive, array_map('intval', $ticked), true) || count($ticked) === 1) || $reject($field, 'guild_none', ['n' => $n]);
            } elseif ($q->answer_type === 'text') {
                $value = $this->text($tx[$q->id] ?? '');
                ($value !== '' || ! $final) || $reject($field, 'answer', ['n' => $n]);
                $value !== '' && $c['profession_meeting_answers'][] = ['profession_question_id' => (int) $q->id, 'value_text' => $value, 'value_number' => null];
            }
        }

        $this->tables($city, $meetingId, $careerIds, $s, $final, $catalog, $c, $reject);
        $minutes = is_array($s['minutes'] ?? null) ? $s['minutes'] : [];
        foreach ($catalog['sections'] as $section) {
            $text = $this->text($minutes[$section->id] ?? '');
            $text !== '' && $c['profession_meeting_minutes'][] = ['profession_section_id' => (int) $section->id, 'notes' => $text];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(array_unique(...), $errors));
        }

        $primaryCareer = $careers->get($careerIds[0] ?? null);

        return ['header' => [
            'career_id' => $primaryCareer?->id, 'project_subcategory_id' => $primaryCareer?->project_subcategory_id, 'meeting_date' => $date, 'place' => $place === '' ? null : $place,
            'invited_count' => $invited, 'attendance_count' => $attendance, 'absence_count' => $invited !== null && $attendance !== null ? $invited - $attendance : null,
            'minutes_notes' => $this->nullable($s['notes'] ?? null), 'paper_registrar_account_id' => $paperRegistrar,
        ], 'children' => $c];
    }

    /** The table questions (6, 8, 10, 12, 16, 19-22) and the attendees. */
    private function tables(int $city, ?int $meetingId, array $careerIds, array $s, bool $final, array $catalog, array &$c, callable $reject): void
    {
        $comp = is_array($s['comp'] ?? null) ? $s['comp'] : [];
        $hasCompetitionCount = false;
        foreach (self::LEVELS as $order => $level) {
            $count = $this->whole($comp[$order]['n'] ?? null, 'competition', $reject);
            $hasCompetitionCount = $hasCompetitionCount || $count !== null;
            $reason = $this->nullable($comp[$order]['reason'] ?? null);
            ($count <= 0 || $reason !== null || ! $final) || $reject('competition', 'competition_reason');
            ($count !== null || $reason !== null) && $c['profession_meeting_competitions'][] = ['competition_level' => $level, 'count_value' => $count, 'reason' => $reason, 'sort_order' => $order];
        }
        ! $final || $hasCompetitionCount || $reject('competition', 'answer', ['n' => '6']);

        $hasSeasonCount = false;
        foreach ($this->rows($s['seasons'] ?? null, ['n', 'from', 'to', 'reason']) as $i => $row) {
            $count = $this->whole($row['n'], 'season', $reject);
            if ($count !== null) {
                $hasSeasonCount = true;
                ($row['from'] !== '' && $row['to'] !== '' && $row['reason'] !== '' || ! $final) || $reject('season', 'season_row');
            }
            $c['profession_meeting_seasons'][] = ['season_count' => $count, 'from_period' => $this->nullable($row['from']), 'to_period' => $this->nullable($row['to']), 'reason' => $this->nullable($row['reason']), 'sort_order' => $i + 1];
        }
        ! $final || $hasSeasonCount || $reject('season', 'answer', ['n' => '8']);

        $lines = preg_split('/\R/u', (string) ($s['brands'] ?? '')) ?: [];
        $lines = array_values(array_filter(array_map(
            fn ($line) => trim(preg_replace('/^\s*(?:\d+\.|[-*])\s+/u', '', $line) ?? $line),
            $lines,
        ), fn ($line) => $line !== ''));
        (! $final || $lines !== []) || $reject('brands', 'answer', ['n' => '10']);
        foreach (array_slice($lines, 0, self::MAX_ROWS) as $i => $line) {
            mb_strlen($line) <= 200 || $reject('brands', 'long');
            $c['profession_meeting_brands'][] = ['brand_name' => $line, 'sort_order' => $i + 1];
        }

        foreach ($this->rows($s['equipment'] ?? null, ['spec', 'items']) as $i => $row) {
            ($row['spec'] !== '' && $row['items'] !== '' || ! $final) || $reject('equipment', 'equipment_row');
            $c['profession_meeting_equipment'][] = ['specialization' => $row['spec'], 'equipment' => $row['items'], 'sort_order' => $i + 1];
        }
        (! $final || $c['profession_meeting_equipment'] !== []) || $reject('equipment', 'answer', ['n' => '12']);

        $hasChallengeCount = false;
        foreach ($this->rows($s['challenges'] ?? null, ['name', 'n', 'solution']) as $i => $row) {
            $count = $this->whole($row['n'], 'challenge', $reject);
            $hasChallengeCount = $hasChallengeCount || $count !== null;
            ($count === null || $count <= 0 || $row['solution'] !== '' || ! $final) || $reject('challenge', 'challenge_solution');
            $default = array_search($row['name'], __('field.meeting.default_challenges', [], 'en'), true);
            $name = $default === false ? $this->nullable($row['name']) : self::DEFAULT_CHALLENGES[$default];
            $c['profession_meeting_challenges'][] = ['challenge' => $name, 'challenge_count' => $count, 'suggested_solution' => $this->nullable($row['solution']), 'sort_order' => $i + 1];
        }
        ! $final || $hasChallengeCount || $reject('challenge', 'answer', ['n' => '16']);

        $byNumber = $catalog['questions']->keyBy(fn ($q) => (int) $q->number);
        foreach (self::INTEREST_QUESTIONS as $number) {
            $question = $byNumber->get($number);
            if ($question === null) {
                continue;
            }
            $seen = [];
            foreach ($this->rows($s['part'][$question->id] ?? null, ['project', 'name', 'speciality']) as $i => $row) {
                $links = $this->links($city, $careerIds, $row, $reject, $meetingId, (int) $question->id);
                $this->checkDuplicateParticipant($links, $seen, 'question'.$question->id, $reject);
                $c['profession_meeting_participants'][] = ['profession_question_id' => (int) $question->id, 'person_name' => $this->nullable($row['name']), 'speciality' => $this->nullable($row['speciality']), 'notes' => null, 'sort_order' => $i + 1]
                    + $links;
            }
        }
        $rows = $this->rows($s['attendees'] ?? null, ['project', 'name', 'speciality']);
        $seen = [];
        foreach ($rows as $i => $row) {
            $links = $this->links($city, $careerIds, $row, $reject, $meetingId);
            $this->checkDuplicateParticipant($links, $seen, 'attendees', $reject);
            $c['profession_meeting_attendees'][] = ['attendee_name' => $this->nullable($row['name']), 'speciality' => $this->nullable($row['speciality']), 'sort_order' => $i + 1] + $links;
        }
    }

    private function checkDuplicateParticipant(array $links, array &$seen, string $field, callable $reject): void
    {
        foreach ($links as $kind => $id) {
            if ($id === null) {
                continue;
            }

            if (isset($seen[$kind][$id])) {
                $reject($field, 'duplicate_participant');
            }
            $seen[$kind][$id] = true;
        }
    }

    /**
     * The project (by number, of this city and one of the meeting's professions) and, when exactly one person of it has the typed name, the
     * person. An unknown project number is refused.
     *
     * @return array{project_id: ?int, person_id: ?int}
     */
    private function links(int $city, array $careerIds, array $row, callable $reject, ?int $meetingId, ?int $questionId = null): array
    {
        $links = ['project_id' => null, 'person_id' => null];
        if ($row['project'] === '') {
            return $links;
        }
        $parsed = ProjectNumberAllocator::parse($row['project']);
        if ($parsed === null) {
            $reject($questionId === null ? 'attendees' : 'question'.$questionId, 'project_unknown', ['n' => $row['project']]);

            return $links;
        }
        $query = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.city_id', $city)->where('p.project_number', $parsed[1])->whereNull('p.deleted_at');
        $parsed[0] !== null && $query->where('c.code', $parsed[0]);
        $project = $query->first(['p.id', 'p.career_id']);
        if ($project === null) {
            $reject($questionId === null ? 'attendees' : 'question'.$questionId, 'project_unknown', ['n' => $row['project']]);

            return $links;
        }
        $eligible = in_array((int) $project->career_id, $careerIds, true)
            && (clone $query)->where('p.id', $project->id)->whereExists($this->eligibleProjectState(...))->exists();
        if (! $eligible) {
            $saved = $meetingId === null ? null : DB::table($questionId === null ? 'profession_meeting_attendees' : 'profession_meeting_participants')
                ->where('profession_meeting_id', $meetingId)->where('project_id', $project->id)->whereNull('deleted_at')
                ->when($questionId !== null, fn (Builder $q) => $q->where('profession_question_id', $questionId))
                ->get()->first(fn ($link) => (string) ($questionId === null ? $link->attendee_name : $link->person_name) === $row['name']);
            if ($saved === null) {
                $reject($questionId === null ? 'attendees' : 'question'.$questionId, 'project_ineligible', ['n' => $row['project']]);

                return $links;
            }

            return ['project_id' => (int) $project->id, 'person_id' => $saved->person_id === null ? null : (int) $saved->person_id];
        }
        $links['project_id'] = (int) $project->id;
        $name = $row['name'];
        $matches = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $project->id)->whereNull('a.deleted_at')->get(['pe.id', 'pe.first_name', 'pe.last_name', 'pe.father_name'])
            ->filter(function ($p) use ($name) {
                $first = trim(($p->first_name ?? '').' '.($p->last_name ?? ''));

                // Rows saved before the joiner was fixed may carry the English one, so both are accepted.
                $joined = fn (string $locale) => trim($first.' '.__('staff.tasks.son_of', [], $locale).' '.($p->father_name ?? ''));

                return $name !== '' && ($name === $first || $name === $joined('ar') || $name === $joined('en'));
            })->unique('id');
        $matches->count() === 1 && $links['person_id'] = (int) $matches->first()->id;

        return $links;
    }

    // ------------------------------------------------- delete and reopening

    /** Deletes a meeting (soft: the row keeps `deleted_at`, the audit keeps what was removed). A final meeting is reopened first by an administrator. */
    public function delete(WebAccount $account, int $id, string $version): void
    {
        DB::transaction(function () use ($account, $id, $version) {
            $meeting = DB::table('profession_meetings')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($meeting === null, 404);
            $city = (int) $meeting->city_id;
            $this->authorize($account, $city, 'profession_meetings.delete');
            abort_unless(hash_equals((string) $meeting->updated_at, $version), 409, 'The meeting changed. Reload before deleting.');
            $meeting->record_state === 'final' && ! $this->access->check($account, $city, 'accounts.manage') && $this->fail('state', 'locked');
            // Audited while the meeting still exists: the audit trail checks that its subject is a real meeting of the city.
            $this->audit->record($account->id, 'profession_meetings.deleted', 'succeeded', $city, subjectType: 'meeting_entity', subjectId: $id);
            DB::table('profession_meetings')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now(), 'edited_by_account_id' => $account->id]);
        });
    }

    /** The administrator reopens a final meeting as a draft. */
    public function reopen(WebAccount $account, int $id): void
    {
        DB::transaction(function () use ($account, $id) {
            $meeting = DB::table('profession_meetings')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($meeting === null, 404);
            $city = (int) $meeting->city_id;
            $this->authorize($account, $city, 'accounts.manage');
            $meeting->record_state === 'final' || $this->fail('state', 'not_final');
            DB::table('profession_meetings')->where('id', $id)->update(['record_state' => 'draft', 'updated_at' => now(), 'edited_by_account_id' => $account->id]);
            $this->audit->record($account->id, 'profession_meetings.saved', 'succeeded', $city, subjectType: 'meeting_entity', subjectId: $id, details: [['field' => 'state', 'before' => 'final', 'after' => 'draft']]);
        });
    }

    // -------------------------------------------------------------- report

    /**
     * Statistics and interests of the final meetings (drafts are listed but not counted) in the permitted cities: meetings, invited, attending
     * and absent totals; per profession the totals of every counted/chosen option; and the participants' interests (questions 19-22) with
     * their people. Filters: cities, years, careers (several each), and an inclusive date range.
     */
    public function report(WebAccount $account, array $filters): array
    {
        $permitted = $this->cities($account);
        if ($permitted->isEmpty()) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $all = $permitted->pluck('id')->map(fn ($id) => (int) $id)->all();
        $selected = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $all));
        $ids = $selected !== [] ? $selected : $all;
        $this->audit->record($account->id, 'profession_meetings.list', 'succeeded');
        $meetings = DB::table('profession_meetings as m')->whereIn('m.city_id', $ids)->whereNull('m.deleted_at');
        foreach (['from' => '>=', 'to' => '<='] as $boundary => $operator) {
            if (! empty($filters[$boundary])) {
                $meetings->where('m.meeting_date', $operator, $filters[$boundary]);
            }
        }
        // Years and careers may be several (X7 T9b); the single `year` / `career` of old links count as one choice each.
        $years = array_values(array_unique(array_filter(array_map('intval', [...(array) ($filters['years'] ?? []), ...(empty($filters['year']) ? [] : [$filters['year']])]))));
        $careers = array_values(array_unique(array_filter(array_map('intval', [...(array) ($filters['careers'] ?? []), ...(empty($filters['career']) ? [] : [$filters['career']])]))));
        $years !== [] && $meetings->where(function ($q) use ($years) {
            foreach ($years as $y) {
                $q->orWhereBetween('m.meeting_date', [sprintf('%04d-01-01', $y), sprintf('%04d-12-31', $y)]);
            }
        });
        $careers !== [] && $meetings->whereExists(fn ($q) => $q->selectRaw('1')->from('profession_meeting_careers as mc')->whereColumn('mc.profession_meeting_id', 'm.id')
            ->whereNull('mc.deleted_at')->whereIn('mc.career_id', $careers));
        $drafts = (clone $meetings)->where('m.record_state', 'draft')->count();
        $meetings->where('m.record_state', 'final');
        $in = (clone $meetings)->pluck('m.id')->map(fn ($id) => (int) $id)->all() ?: [0];
        $totals = (clone $meetings)->selectRaw('COUNT(*) as meetings, COALESCE(SUM(m.invited_count),0) as invited, COALESCE(SUM(m.attendance_count),0) as attending, COALESCE(SUM(m.absence_count),0) as absent')->first();

        $catalog = $this->catalog();
        $answers = DB::table('profession_meeting_option_answers')->whereIntegerInRaw('profession_meeting_id', $in)->whereNull('deleted_at')->where('is_selected', 1)
            ->groupBy('profession_option_id')->selectRaw('profession_option_id, COUNT(DISTINCT profession_meeting_id) as meetings, SUM(CASE WHEN rank_value > 0 THEN rank_value ELSE 0 END) as persons')
            ->get()->keyBy('profession_option_id');
        $questions = $catalog['questions']->filter(fn ($q) => in_array($q->answer_type, ['option_number', 'multi_option'], true))->map(function ($q) use ($answers) {
            $counted = $q->answer_type === 'option_number';

            return (object) ['number' => $q->number, 'label' => $q->label, 'counted' => $counted, 'options' => $q->options->map(fn ($option) => (object) [
                'label' => $this->name($option),
                'written' => (bool) ($option->is_other || $option->has_details),
                'meetings' => (int) ($answers[$option->id]->meetings ?? 0),
                'persons' => (int) ($answers[$option->id]->persons ?? 0),
            ])];
        })->values();

        // The texts written beside "Other" (and Q9's guild and reference names), per question: on the desktop a press on the "Other" bar lists them.
        $optionQuestion = [];
        foreach ($catalog['questions'] as $q) {
            foreach ($q->options as $o) {
                $optionQuestion[(int) $o->id] = (int) $q->number;
            }
        }
        $writtenAnswers = DB::table('profession_meeting_option_answers as oa')->join('profession_meetings as m', 'm.id', '=', 'oa.profession_meeting_id')
            ->join('cities as ci', 'ci.id', '=', 'm.city_id')->whereIn('oa.profession_meeting_id', $in)->whereNull('oa.deleted_at')
            ->whereNotNull('oa.other_text')->where('oa.other_text', '<>', '')->orderBy('m.meeting_date')->orderBy('oa.id')
            ->get(['oa.profession_option_id', 'oa.other_text', 'm.id as meeting', 'm.meeting_date', 'ci.name_ar as city_ar', 'ci.name_en as city_en'])
            ->map(fn ($r) => (object) ['question' => $optionQuestion[(int) $r->profession_option_id] ?? 0, 'option' => (int) $r->profession_option_id, 'text' => $r->other_text,
                'meeting' => (int) $r->meeting, 'date' => Fields::day($r->meeting_date), 'city' => app()->isLocale('en') ? $r->city_en : $r->city_ar])
            ->groupBy('question');

        $interests = [];
        $byId = $catalog['questions']->keyBy('id');
        $people = DB::table('profession_meeting_participants as pp')->join('profession_meetings as m', 'm.id', '=', 'pp.profession_meeting_id')->join('cities as ci', 'ci.id', '=', 'm.city_id')
            ->leftJoin('projects as p', 'p.id', '=', 'pp.project_id')->leftJoin('people as pe', 'pe.id', '=', 'pp.person_id')
            ->whereIn('pp.profession_meeting_id', $in)->whereNull('pp.deleted_at')
            ->orderBy('pp.profession_question_id')->orderBy('m.meeting_date')->orderBy('pp.id')
            ->get(['pp.id as participant_id', 'pp.person_id', 'pp.profession_question_id', 'pp.person_name', 'pp.speciality', 'm.id as meeting', 'm.meeting_date', 'ci.code', 'ci.name_ar as city_ar', 'ci.name_en as city_en', 'p.project_number',
                // The mobile numbers only where the account manages people in the person's city (ContactAccess, rule of 30 Nov 2026).
                DB::raw(ContactAccess::sql('pe.mobile', 'pe.city_id', $account).' as mobile'), DB::raw(ContactAccess::sql('pe.mobile_2', 'pe.city_id', $account).' as mobile_2')])
            ->groupBy('profession_question_id');
        foreach ($people as $questionId => $group) {
            $q = $byId[$questionId] ?? null;
            $q !== null && $interests[] = (object) ['number' => $q->number, 'label' => $q->label, 'count' => $group->count(), 'people' => $group->map(fn ($r) => (object) [
                'name' => $r->person_name ?: '—', 'speciality' => $r->speciality, 'meeting' => (int) $r->meeting, 'date' => Fields::day($r->meeting_date), 'day' => (string) $r->meeting_date,
                'key' => $r->person_id > 0 ? 'p'.$r->person_id : 'r'.$r->participant_id, 'mobile' => $r->mobile, 'mobile_2' => $r->mobile_2,
                'city' => app()->isLocale('en') ? $r->city_en : $r->city_ar, 'project' => $r->project_number ? ProjectNumberAllocator::display((string) $r->code, (int) $r->project_number) : null])->all()];
        }
        usort($interests, fn ($a, $b) => $a->number <=> $b->number);

        $perCareer = DB::table('profession_meeting_careers as mc')->join('careers as c', 'c.id', '=', 'mc.career_id')->join('profession_meetings as m', 'm.id', '=', 'mc.profession_meeting_id')
            ->whereIn('m.id', $in)->whereNull('mc.deleted_at')->groupBy('c.id', 'c.name_ar', 'c.name_en')->selectRaw('c.name_ar, c.name_en, COUNT(*) as meetings, COALESCE(SUM(m.attendance_count),0) as attending')
            ->orderByDesc('meetings')->get()->map(fn ($r) => (object) ['label' => $this->name($r), 'meetings' => (int) $r->meetings, 'attending' => (int) $r->attending]);

        return ['permitted' => $permitted, 'totals' => $totals, 'drafts' => $drafts, 'questions' => $questions, 'interests' => $interests, 'perCareer' => $perCareer,
            'careers' => DB::table('careers')->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en']),
            'years' => $this->years($all),
            'scopeCities' => $permitted->whereIn('id', $ids),
            'meetingIds' => $in === [0] ? [] : $in,
            'writtenQuestions' => $catalog['questions']->filter(fn ($question) => in_array($question->answer_type, ['text', 'season_table', 'brand_table', 'equipment_table'], true))
                ->map(fn ($question) => (object) [
                    'id' => (int) $question->id, 'number' => (int) $question->number, 'label' => $question->label, 'type' => $question->answer_type,
                ])->values(),
            'surveySections' => $catalog['sections']->map(fn ($section) => [
                'label' => $section->label,
                'questions' => $section->questions->pluck('number')->map(fn ($number) => (int) $number)->all(),
            ]),
            'chartQuestions' => $this->reportCharts($catalog['questions'], $questions, $people, $in)->each(function ($chart) use ($catalog, $writtenAnswers) {
                $options = $catalog['questions']->firstWhere('number', $chart->number)?->options->keyBy('id');
                $chart->written = $writtenAnswers->get($chart->number, collect())->map(fn ($row) => (object) ((array) $row + [
                    'label' => $options?->get($row->option) ? $this->name($options->get($row->option)) : '—',
                ]))->values();
            })];
    }

    /**
     * Two permitted cities side by side under the same filters (owner request, 21 Dec 2026): the totals and every chart question with each city's
     * count and share. Null unless both cities are different and permitted.
     *
     * @param  list<int>  $pair
     * @return array{cities: list<object{id: int, name: string}>, totals: list<object>, charts: Collection}|null
     */
    public function compareCities(WebAccount $account, array $filters, array $pair): ?array
    {
        $permitted = $this->cities($account)->keyBy(fn ($city) => (int) $city->id);
        $pair = array_values(array_unique(array_map('intval', $pair)));
        if (count($pair) !== 2 || ! $permitted->has($pair[0]) || ! $permitted->has($pair[1])) {
            return null;
        }
        $reports = array_map(fn (int $city) => $this->report($account, ['cities' => [$city]] + $filters), $pair);
        // Matched by the option's label: the competition levels and challenges are grouped from what each city wrote, so the two lists can differ.
        $charts = $reports[0]['chartQuestions']->map(function ($chart) use ($reports) {
            $sides = [$chart->options->keyBy('label'), ($reports[1]['chartQuestions']->firstWhere('number', $chart->number)?->options ?? collect())->keyBy('label')];
            $labels = $sides[0]->keys()->merge($sides[1]->keys())->unique()->values();

            return (object) ['number' => $chart->number, 'label' => $chart->label, 'metric' => $chart->metric,
                'options' => $labels->map(fn ($label) => [
                    'label' => (string) $label,
                    'counts' => [(int) ($sides[0][$label]['count'] ?? 0), (int) ($sides[1][$label]['count'] ?? 0)],
                    'shares' => [$sides[0][$label]['share'] ?? null, $sides[1][$label]['share'] ?? null],
                ])];
        });

        return [
            'cities' => array_map(fn (int $id) => (object) ['id' => $id, 'name' => $this->name($permitted[$id])], $pair),
            'totals' => array_map(fn (array $report) => $report['totals'], $reports),
            'charts' => $charts,
        ];
    }

    private function reportCharts(Collection $catalog, Collection $questions, Collection $people, array $meetingIds): Collection
    {
        $charts = $questions->filter(fn ($question) => $question->options->isNotEmpty())->map(fn ($question) => (object) [
            'number' => (int) $question->number,
            'label' => $question->label,
            'metric' => $question->counted ? 'persons' : 'selections',
            'options' => $question->options->map(fn ($option) => [
                'label' => $option->label, 'count' => $question->counted ? $option->persons : $option->meetings, 'written' => $option->written,
            ])->values(),
            'details' => collect(),
            'written' => collect(),
        ]);

        foreach ($catalog as $question) {
            $type = $question->answer_type;
            if (! in_array($type, ['competition', 'challenge_table'], true)) {
                continue;
            }
            $competition = $type === 'competition';
            $table = $competition ? 'profession_meeting_competitions' : 'profession_meeting_challenges';
            $label = $competition ? 'competition_level' : 'challenge';
            $count = $competition ? 'count_value' : 'challenge_count';
            $detail = $competition ? 'reason' : 'suggested_solution';
            $englishChallenges = array_map(fn ($index) => __('field.meeting.default_challenges.'.$index, [], 'en'), array_keys(self::DEFAULT_CHALLENGES));
            $rows = DB::table($table)->whereIntegerInRaw('profession_meeting_id', $meetingIds)->whereNull('deleted_at')
                ->orderBy('sort_order')->orderBy('id')->get([$label.' as label', $count.' as count', $detail.' as detail'])
                ->map(function ($row) use ($competition, $englishChallenges) {
                    $row->count = max(0, (int) $row->count);
                    if ($competition) {
                        $level = array_search($row->label, self::LEVELS, true);
                        $row->label = $level === false ? $row->label : __('field.meeting.level.'.$level);
                    } else {
                        $index = array_search($row->label, $englishChallenges, true);
                        $row->label = $this->challengeLabel($index === false ? (string) $row->label : self::DEFAULT_CHALLENGES[$index]);
                    }

                    return $row;
                });
            $charts->push((object) [
                'number' => (int) $question->number, 'label' => $question->label, 'metric' => 'persons',
                'options' => $rows->groupBy('label')->map(fn ($group, $label) => [
                    'label' => $label, 'count' => $group->sum('count'),
                ])->values(),
                'details' => $rows->filter(fn ($row) => trim((string) $row->detail) !== '')->values(),
            ]);
        }

        $countPeople = fn (Collection $rows) => $rows->unique(fn ($row) => $row->person_id > 0
            ? 'person:'.$row->person_id : 'record:'.$row->participant_id)->count();
        $interestOptions = $catalog->filter(fn ($question) => in_array((int) $question->number, self::INTEREST_QUESTIONS, true))
            ->sortBy('number')->map(fn ($question) => [
                'label' => $question->number.'. '.$question->label,
                'count' => $countPeople($people->get($question->id, collect())),
            ])->values();
        if ($interestOptions->isNotEmpty()) {
            $charts->push((object) [
                'number' => 19, 'label' => __('field.meeting.chart_participation'), 'metric' => 'participants',
                'options' => $interestOptions, 'details' => collect(),
            ]);
        }

        return $charts->sortBy('number')->values()->each(function ($chart) {
            $counts = $chart->options->pluck('count')->all();
            $total = array_sum($counts);
            $shares = $total > 0 && $chart->metric !== 'participants' ? $this->allocateShares($counts, $total) : [];
            $chart->options = $chart->options->map(fn ($row, $index) => $row + ['share' => $shares[$index] ?? null]);
        });
    }

    /** Allocate hundredths of a percentage point, breaking ties in the original option order. */
    private function allocateShares(array $counts, int $total): array
    {
        $scaled = array_map(fn (int $count) => $count * 10000, $counts);
        $units = array_map(fn (int $count) => intdiv($count, $total), $scaled);
        $remainders = array_map(fn (int $count) => $count % $total, $scaled);
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, 10000 - array_sum($units)) as $index) {
            $units[$index]++;
        }

        return array_map(fn (int $unit) => $unit / 100, $units);
    }
}
