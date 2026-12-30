<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\FollowUp\FollowPath;
use App\Services\Lifecycle\LifecycleService;
use App\Services\ProjectNumberAllocator;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Support\AccountLabel;
use App\Support\TableTools\PickedRows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The team agenda (X13.2, plan docs/planning/x13-follow-up-and-agenda/plan.md): what each volunteer does on which day, with or without
 * a project. Read with `tasks.view` in the city, written with `tasks.manage`; an activity is changed by whoever created it, one of its
 * volunteers, or the city manager (`lifecycle.manage`).
 *
 * The agenda and the follow-up path are one: an activity linked to a project and to a step (its kind's step) ticks that step when it
 * is marked done, and an activity still scheduled whose step got done in any other way (a record, a tick) shows as done.
 */
final class Agenda
{
    public const STATUSES = ['scheduled', 'in_progress', 'done', 'delayed', 'canceled'];

    /** Statuses still waiting for work (reminders, "my activities"). */
    public const OPEN = ['scheduled', 'in_progress', 'delayed'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private FollowPath $path) {}

    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'tasks.view');
    }

    public function canAdd(WebAccount $account): bool
    {
        return $this->access->cities($account, 'tasks.manage')->isNotEmpty();
    }

    /** @return Collection<int, object> active kinds in order (id, name, place, needs_project, follow_step_id) */
    public function kinds(): Collection
    {
        $en = app()->getLocale() === 'en';

        return DB::table('activity_kinds')->where('is_active', true)->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name_ar', 'name_en', 'place', 'needs_project', 'follow_step_id'])
            ->each(function ($k) use ($en) {
                $k->name = $en && $k->name_en ? $k->name_en : $k->name_ar;
            });
    }

    /**
     * Activities between two dates in the account's cities, with their kind, project, volunteers and the status shown.
     *
     * @param  array{cities?: list<int>, kind?: list<string>, status?: list<string>, place?: list<string>, assignee?: list<string>, mine?: bool, q?: string, ids?: list<int>}  $filters
     * @return list<array<string, mixed>>
     */
    public function between(WebAccount $account, string $from, string $to, array $filters = []): array
    {
        $permitted = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $permitted));
        $cities = $chosen === [] ? $permitted : $chosen;
        if ($cities === []) {
            return [];
        }
        $kinds = array_map('intval', $filters['kind'] ?? []);
        $places = array_values(array_intersect($filters['place'] ?? [], ['internal', 'external']));
        $assignees = array_map('intval', $filters['assignee'] ?? []);
        if (! empty($filters['mine'])) {
            $assignees = [(int) $account->id];
        }
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));

        $rows = DB::table('activities as a')->join('activity_kinds as k', 'k.id', '=', 'a.activity_kind_id')
            ->leftJoin('projects as p', 'p.id', '=', 'a.project_id')->leftJoin('cities as c', 'c.id', '=', 'p.city_id')
            ->whereNull('a.deleted_at')->whereIn('a.city_id', $cities)->whereBetween('a.on_date', [$from, $to])
            ->when(isset($filters['ids']), fn ($w) => $w->whereIn('a.id', array_map('intval', $filters['ids'])))
            ->tap(fn ($w) => PickedRows::narrow($w, 'a.id', $filters))
            ->when(isset($filters['project']), fn ($w) => $w->where('a.project_id', (int) $filters['project']))
            ->when($kinds !== [], fn ($w) => $w->whereIn('a.activity_kind_id', $kinds))
            ->when($places !== [], fn ($w) => $w->whereIn('k.place', $places))
            ->when($assignees !== [], fn ($w) => $w->whereExists(fn ($s) => $s->from('activity_assignees as aa')->whereColumn('aa.activity_id', 'a.id')->whereIn('aa.account_id', $assignees)))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $number = ProjectNumberAllocator::parse($q);
                $w->where('a.place', 'like', $like)->orWhere('a.note', 'like', $like)->orWhere('a.result', 'like', $like)->orWhere('k.name_ar', 'like', $like)->orWhere('k.name_en', 'like', $like);
                $number !== null && $w->orWhere('p.project_number', $number[1]);
            }))
            ->orderBy('a.on_date')->orderByRaw('COALESCE(a.starts_at, ?)', ['99:99'])->orderBy('a.id')->limit(3000)
            ->get(['a.*', 'k.name_ar as kind_ar', 'k.name_en as kind_en', 'k.place as kind_place', 'k.follow_step_id', 'p.project_number', 'p.city_id as project_city', 'p.responsible_account_id', 'p.project_subtype_id', 'c.code']);

        return $this->dress($account, $rows, $filters['status'] ?? []);
    }

    /**
     * The days a list of activities covers: its month, or every day when it is the list of one project (`project`, `look` = list).
     *
     * @return array{0: string, 1: string}
     */
    public static function days(string $month, array $filters): array
    {
        return isset($filters['project']) && ($filters['look'] ?? '') === 'list' ? ['2000-01-01', '2100-12-31'] : [$month.'-01', Carbon::createFromFormat('Y-m-d', $month.'-01')->endOfMonth()->toDateString()];
    }

    /**
     * A project's activities for its page (owner, 16 Dec 2026): the open ones, then the last done ones.
     *
     * @return array{open: list<array<string, mixed>>, done: list<array<string, mixed>>}
     */
    public function forProject(WebAccount $account, int $projectId, int $done = 5): array
    {
        $rows = collect($this->between($account, '2000-01-01', '2100-12-31', ['project' => $projectId]));

        return ['open' => $rows->whereIn('stored_status', self::OPEN)->values()->all(),
            'done' => $rows->where('stored_status', 'done')->sortByDesc('on_date')->take($done)->values()->all()];
    }

    /** @param  list<int>  $ids  @return list<array<string, mixed>> those of the activities that the account may see, whatever their day */
    public function many(WebAccount $account, array $ids): array
    {
        return $this->between($account, '2000-01-01', '2100-12-31', ['ids' => $ids]);
    }

    /** One activity (for the form), or null when the account may not see it. */
    public function find(WebAccount $account, int $id): ?array
    {
        $row = DB::table('activities')->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null || ! $this->access->check($account, (int) $row->city_id, 'tasks.view')) {
            return null;
        }

        return collect($this->between($account, (string) $row->on_date, (string) $row->on_date, ['cities' => [(int) $row->city_id]]))->firstWhere('id', $id);
    }

    /** The account's open activities from `$days` ago (late) to `$ahead` days on: "my activities" on the desk. */
    public function mine(WebAccount $account, int $ahead = 7, int $late = 30): array
    {
        $today = now()->toDateString();
        $rows = $this->between($account, now()->subDays($late)->toDateString(), now()->addDays($ahead)->toDateString(), ['mine' => true]);

        return array_values(array_filter($rows, fn ($r) => in_array($r['status'], self::OPEN, true) && ($r['on_date'] >= $today || $r['status'] !== 'delayed')));
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  list<string>  $statuses  filter on the status shown
     * @return list<array<string, mixed>>
     */
    private function dress(WebAccount $account, Collection $rows, array $statuses): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $en = app()->getLocale() === 'en';
        $people = DB::table('activity_assignees as aa')->join('web_accounts as w', 'w.id', '=', 'aa.account_id')->whereIn('aa.activity_id', $rows->pluck('id')->all())
            ->orderBy('w.username')->get(['aa.activity_id', 'w.id', 'w.username', 'w.display_name_ar'])->groupBy('activity_id');
        $projects = $rows->whereNotNull('project_id')->unique('project_id')
            ->map(fn ($r) => (object) ['id' => $r->project_id, 'city_id' => $r->project_city, 'project_subtype_id' => $r->project_subtype_id, 'responsible_account_id' => $r->responsible_account_id])->values();
        $paths = $projects->isEmpty() ? [] : $this->path->paths($projects);
        $beneficiaries = $projects->isEmpty() ? collect() : DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')
            ->whereIn('a.project_id', $projects->pluck('id')->all())->whereNull('a.deleted_at')->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')
            ->get(['a.project_id', 'pe.first_name', 'pe.last_name'])->groupBy('project_id')->map(fn ($r) => trim($r->first()->first_name.' '.$r->first()->last_name));
        $manages = [];

        $out = [];
        foreach ($rows as $r) {
            $step = null;
            if ($r->project_id !== null && $r->follow_step_id !== null) {
                $step = collect($paths[(int) $r->project_id]['steps'] ?? [])->firstWhere('id', (int) $r->follow_step_id);
            }
            // An activity still waiting whose step got done another way (a record, a tick) shows as done.
            $byStep = in_array($r->status, self::OPEN, true) && $step !== null && $step['applies'] === 'yes' && $step['status'] === 'done';
            $status = $byStep ? 'done' : $r->status;
            if ($statuses !== [] && ! in_array($status, $statuses, true)) {
                continue;
            }
            $team = ($people[$r->id] ?? collect())->map(fn ($p) => ['id' => (int) $p->id, 'name' => AccountLabel::of($p->username, $p->display_name_ar)])->values()->all();
            $city = (int) $r->city_id;
            $manages[$city] ??= $this->access->check($account, $city, 'lifecycle.manage');
            $canEdit = $this->access->check($account, $city, 'tasks.manage')
                && ($manages[$city] || (int) $r->created_by_account_id === (int) $account->id || in_array((int) $account->id, array_column($team, 'id'), true));
            $out[] = [
                'id' => (int) $r->id, 'city_id' => $city, 'on_date' => substr((string) $r->on_date, 0, 10), 'starts_at' => $r->starts_at, 'ends_at' => $r->ends_at,
                'kind_id' => (int) $r->activity_kind_id, 'kind' => $en && $r->kind_en ? $r->kind_en : $r->kind_ar, 'kind_place' => $r->kind_place,
                'place' => $r->place, 'status' => $status, 'stored_status' => $r->status, 'by_step' => $byStep, 'result' => $r->result, 'note' => $r->note,
                'project_id' => $r->project_id === null ? null : (int) $r->project_id,
                'project' => $r->project_id === null ? null : ProjectNumberAllocator::display((string) $r->code, (int) $r->project_number),
                'beneficiary' => $r->project_id === null ? null : ($beneficiaries[$r->project_id] ?? null),
                'step' => $step['name'] ?? null, 'team' => $team, 'can_edit' => $canEdit, 'auto' => $r->created_by_account_id === null,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- the smart form

    /**
     * Projects the account may put on an activity (cities with `tasks.manage`) matching what was typed: a number alone (1184, in any of
     * its cities), a full number (ALP-1184) or words of the beneficiary's name. Exact numbers first, then the account's own files.
     *
     * @return list<array<string, mixed>>
     */
    public function searchProjects(WebAccount $account, string $q, int $limit = 8, ?array $cities = null): array
    {
        $q = trim(mb_substr($q, 0, 60));
        $cities ??= $this->access->cities($account, 'tasks.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($q === '' || $cities === []) {
            return [];
        }
        $parsed = ProjectNumberAllocator::parse($q);
        $digits = preg_match('/\A\d{1,7}\z/', $q) === 1;
        $words = $parsed === null && ! $digits ? array_slice(array_filter(preg_split('/\s+/u', $q)), 0, 4) : [];
        if ($parsed === null && ! $digits && ($words === [] || mb_strlen($q) < 2)) {
            return [];
        }
        $like = fn (string $w) => '%'.str_replace(['%', '_'], ['\%', '\_'], $w).'%';
        $rows = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)
            ->when($parsed !== null && $parsed[0] !== null, fn ($w) => $w->where('c.code', $parsed[0])->where('p.project_number', $parsed[1]))
            ->when($digits, fn ($w) => $w->where(fn ($w) => $w->where('p.project_number', (int) $q)->orWhereRaw('CAST(p.project_number AS CHAR) LIKE ?', [$q.'%'])))
            ->when($words !== [], fn ($w) => $w->whereExists(function ($s) use ($words, $like) {
                $s->from('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereColumn('a.project_id', 'p.id')->whereNull('a.deleted_at');
                foreach ($words as $word) {
                    $s->where(fn ($s) => $s->where('pe.first_name', 'like', $like($word))->orWhere('pe.last_name', 'like', $like($word))->orWhere('pe.father_name', 'like', $like($word)));
                }
            }))
            ->orderByRaw('CASE WHEN p.project_number = ? THEN 0 ELSE 1 END', [$digits ? (int) $q : ($parsed[1] ?? -1)])
            ->orderByRaw('CASE WHEN p.responsible_account_id = ? THEN 0 ELSE 1 END', [$account->id])->orderByDesc('p.id')
            ->limit($limit)->get(['p.id', 'p.city_id', 'p.project_number', 'p.project_subtype_id', 'p.responsible_account_id', 'c.code']);
        $out = $this->dressProjects($account, $rows);
        // Open files before closed ones, keeping the order above (the sort is stable).
        usort($out, fn ($a, $b) => ($a['next'] === null) <=> ($b['next'] === null));

        return $out;
    }

    /**
     * Files the account would likely put on an activity of this kind: those whose next step is the kind's step (the account's own files
     * first). Without a kind (or a kind with no step): the account's own files with their next step.
     *
     * @return list<array<string, mixed>>
     */
    public function suggestions(WebAccount $account, ?int $kindId, int $limit = 6): array
    {
        $step = $kindId === null ? null : DB::table('activity_kinds')->where('id', $kindId)->value('follow_step_id');
        $manage = $this->access->cities($account, 'tasks.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($manage === []) {
            return [];
        }
        $files = $this->path->files($account, $step !== null, 500)['rows'];
        $files = array_values(array_filter($files, fn ($f) => $step === null || ((int) $f['next_id'] === (int) $step && ! $f['ask'])));
        usort($files, fn ($a, $b) => [! $a['mine'], (string) $a['since']] <=> [! $b['mine'], (string) $b['since']]);
        $ids = array_column(array_slice($files, 0, $limit * 2), 'id');
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereIn('p.id', $ids)->whereIn('p.city_id', $manage)
            ->get(['p.id', 'p.city_id', 'p.project_number', 'p.project_subtype_id', 'p.responsible_account_id', 'c.code'])
            ->sortBy(fn ($r) => array_search((int) $r->id, $ids, true))->values()->take($limit);

        return $this->dressProjects($account, $rows);
    }

    /** @return list<array<string, mixed>> id, city_id, label, name, state, next, next_id, responsible_id, responsible, mine */
    private function dressProjects(WebAccount $account, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $paths = $this->path->paths($rows);
        $ids = $rows->pluck('id')->all();
        $names = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $ids)->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name'])
            ->groupBy('project_id')->map(fn ($r) => trim($r->first()->first_name.' '.$r->first()->last_name));
        $people = AccountLabel::map($rows->pluck('responsible_account_id'));
        $en = app()->getLocale() === 'en';
        $closed = fn ($id) => in_array($paths[$id]['state'] ?? null, FollowPath::FINAL_STATES, true);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'city_id' => (int) $r->city_id, 'label' => ProjectNumberAllocator::display((string) $r->code, (int) $r->project_number),
            'name' => $names[$r->id] ?? null, 'state' => $en ? ($paths[$r->id]['state'] ?? null) : ($paths[$r->id]['state_ar'] ?? null),
            // A closed file has no next step to plan.
            'next' => $closed($r->id) ? null : ($paths[$r->id]['next']['name'] ?? null), 'next_id' => $closed($r->id) ? null : ($paths[$r->id]['next']['id'] ?? null),
            'responsible_id' => $r->responsible_account_id === null ? null : (int) $r->responsible_account_id,
            'responsible' => $people[$r->responsible_account_id] ?? null, 'mine' => (int) $r->responsible_account_id === (int) $account->id,
        ])->values()->all();
    }

    /**
     * What the form fills in once a project is chosen: its city, its responsible volunteer, its next step and the kind that does it,
     * the steps already done, and where the visit happens (the shop for a shop visit, the home for a home visit).
     *
     * @return ?array<string, mixed>
     */
    public function projectFacts(WebAccount $account, int $projectId): ?array
    {
        $row = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $projectId)->whereNull('p.deleted_at')
            ->first(['p.id', 'p.city_id', 'p.project_number', 'p.project_subtype_id', 'p.responsible_account_id', 'p.place_address', 'c.code']);
        if ($row === null || ! $this->access->check($account, (int) $row->city_id, 'tasks.manage')) {
            return null;
        }
        $dressed = $this->dressProjects($account, collect([$row]))[0];
        $path = $this->path->paths(collect([$row]))[(int) $row->id];
        $home = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $row->id)->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->value('pe.home_address');
        // The activity to guess: that of the first open step that has one (the responsible volunteer or the decision has none) and is not
        // recorded already, waiting only for the answer.
        $withKind = DB::table('activity_kinds')->where('is_active', true)->whereNotNull('follow_step_id')->orderBy('sort_order')->pluck('id', 'follow_step_id');
        $open = collect($path['steps'])->where('applies', 'yes')->where('status', 'open')->where('ask', false)->pluck('id')->map(fn ($i) => (int) $i);
        $first = $open->first(fn ($id) => isset($withKind[$id]));
        $nextKind = $first === null ? null : $withKind[$first];

        return $dressed + [
            'next_kind_id' => $nextKind === null ? null : (int) $nextKind,
            'done_steps' => collect($path['steps'])->where('applies', 'yes')->where('status', '!=', 'open')->pluck('id')->map(fn ($i) => (int) $i)->all(),
            'shop' => $this->text($row->place_address, 255), 'home' => $this->text($home, 255),
        ];
    }

    /** Where an activity of this kind on this project likely happens: the home for a home visit, the shop for other outside work. */
    public function suggestPlace(object $kind, array $facts): ?string
    {
        $proof = $kind->follow_step_id === null ? null : DB::table('follow_steps')->where('id', $kind->follow_step_id)->value('proof');

        return match (true) {
            $proof === 'checklist_home_visit' => $facts['home'] ?? null,
            $kind->place === 'external' => $facts['shop'] ?? $facts['home'] ?? null,
            default => null,
        };
    }

    // ---------------------------------------------------------------- the committee

    /** The committee steps, by their name in the path list (first, second). */
    public const COMMITTEE_STEPS = ['اللجنة الأولى' => 'first', 'اللجنة الثانية' => 'second'];

    /** "first" or "second" when the kind holds a committee, else null. */
    public function committee(int $kindId): ?string
    {
        $name = DB::table('activity_kinds as k')->join('follow_steps as s', 's.id', '=', 'k.follow_step_id')->where('k.id', $kindId)->value('s.name_ar');

        return self::COMMITTEE_STEPS[$name] ?? null;
    }

    /** The decisions offered once a committee is held. */
    private const DECISIONS = ['accepted' => LifecycleService::ACCEPTED, 'delayed' => LifecycleService::DELAYED, 'rejected' => LifecycleService::REJECTED];

    /**
     * What the committee window offers for a done committee: its stage, the results the account may record (the state changes come from
     * the project's state rules: a first committee may also just lead on to the second), the reasons and donors, and the project's state.
     *
     * @return ?array<string, mixed> null when the activity is no committee on a project the account may change
     */
    public function committeeWindow(WebAccount $account, int $activityId): ?array
    {
        $row = $this->find($account, $activityId);
        if ($row === null || ! $row['can_edit'] || $row['project_id'] === null || ($stage = $this->committee($row['kind_id'])) === null) {
            return null;
        }
        $lifecycle = app(LifecycleService::class);
        $panel = $lifecycle->panel($account, $row['project_id']);
        $targets = $panel['targets']->pluck('name_en')->all();
        $results = $stage === 'first' ? ['next'] : [];
        foreach (self::DECISIONS as $key => $state) {
            // Acceptance comes after the second committee; the first leads on to it (the path of 12 Dec 2026).
            in_array($state, $targets, true) && ! ($stage === 'first' && $key === 'accepted') && $results[] = $key;
        }
        $results[] = 'none';
        $en = app()->getLocale() === 'en';
        // The committee's date in the checklist is written on saving when it is missing; the window says so beforehand.
        $proofs = app(ActivityProof::class);
        $proof = $proofs->proofOf(DB::table('activity_kinds')->where('id', $row['kind_id'])->first());
        $records = $proof !== null && ! $proofs->has($row['project_id'], $proof) ? __('agenda.proof.labels.'.$proof).' '.self::heldOn($row['on_date']) : null;

        return ['activity' => $row, 'stage' => $stage, 'results' => $results, 'can_decide' => $panel['canManage'], 'records' => $records,
            'state' => $panel['current'] === null ? null : ($en ? $panel['current']->state_en : $panel['current']->state_ar),
            'reasons' => $panel['reasons']->map(fn ($r) => ['id' => (int) $r->id, 'name' => $en && $r->name_en ? $r->name_en : $r->name_ar])->all(),
            'donors' => $panel['donors']->map(fn ($d) => ['id' => (int) $d->id, 'name' => $en && $d->name_en ? $d->name_en : $d->name_ar])->all(),
            'donor_id' => $panel['project']->donor_id === null ? null : (int) $panel['project']->donor_id];
    }

    /**
     * Records the committee's result: the project's state changes through LifecycleService (its rules and rights hold: Accepted needs
     * `lifecycle.accept` and a donor), and the activity is marked done with the result written on it, which ticks its committee step.
     * `$result`: next (first committee: on to the second), accepted, delayed, rejected, or none (held, no decision yet).
     *
     * @return array{step: ?string, state: ?string}
     */
    public function decide(WebAccount $account, int $activityId, string $result, ?int $reasonId, ?string $note, ?int $donorId, ?string $recheck): array
    {
        $window = $this->committeeWindow($account, $activityId);
        if ($window === null || ! in_array($result, $window['results'], true)) {
            abort(403);
        }
        $row = $window['activity'];
        $note = $this->text($note, 900);
        if ($result === 'delayed' && ($recheck ?? '') !== '') {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $recheck) !== 1 || ! strtotime($recheck)) {
                throw ValidationException::withMessages(['decision.recheck' => __('agenda.errors.date')]);
            }
            $note = trim(($note ?? '').' — '.__('agenda.committee.recheck_on', ['date' => $recheck], 'ar'), ' —');
        }
        $lifecycle = app(LifecycleService::class);
        $state = null;

        return DB::transaction(function () use ($account, $row, $result, $reasonId, $note, $donorId, $lifecycle, &$state) {
            if (isset(self::DECISIONS[$result])) {
                $project = $lifecycle->project($account, $row['project_id']);
                $target = DB::table('project_states')->where('name_en', self::DECISIONS[$result])->first(['id', 'name_ar']);
                $lifecycle->transition($account, $row['project_id'], (int) $target->id, $reasonId ?: null, $note, $donorId ?: null,
                    $lifecycle->version($project, $lifecycle->history($row['project_id'])));
                $state = $target->name_ar;
            }
            // The committee's record is its date in the checklist: written now when missing, and said in the notice.
            $proofs = app(ActivityProof::class);
            $proof = $proofs->proofOf(DB::table('activity_kinds')->where('id', $row['kind_id'])->first());
            $filled = null;
            if ($proof !== null && ! $proofs->has($row['project_id'], $proof)) {
                $filled = $proofs->fill($account, $row, $proof, ['date' => self::heldOn($row['on_date'])]);
            }
            $written = __('agenda.committee.results.'.$result, [], 'ar').($note === null ? '' : ' — '.$note);
            $saved = $this->save($account, ['kind_id' => $row['kind_id'], 'on_date' => $row['on_date'], 'starts_at' => $row['starts_at'], 'ends_at' => $row['ends_at'],
                'project_id' => $row['project_id'], 'city_id' => $row['city_id'], 'place' => $row['place'], 'status' => 'done', 'note' => $row['note'],
                'result' => trim(($row['result'] ? $row['result']."\n" : '').$written), 'team' => array_column($row['team'], 'id')], $row['id']);

            return ['step' => $saved['step'], 'state' => $state, 'filled' => $filled];
        });
    }

    // ---------------------------------------------------------------- writing

    /** Accounts that may be put on an activity in a city (the same as the responsible volunteer), with their role there. */
    public function candidates(int $city): Collection
    {
        $roles = DB::table('account_city_roles')->where('city_id', $city)->whereNull('revoked_at')->where('role', '<>', 'guest')
            ->get(['account_id', 'role'])->groupBy('account_id');

        return $this->path->candidates($city)->each(function ($c) use ($roles) {
            $c->roles = ($roles[$c->id] ?? collect())->pluck('role')->unique()->values()->all();
        });
    }

    /**
     * Adds or changes an activity. `$data`: kind_id, on_date, starts_at, ends_at, place, status, result, note, project_id (the project
     * chosen in the form) or project (a number such as ALP-1184), city_id (used when there is no project), team (account ids).
     *
     * @return array{id: int, step: ?string} the activity and the step it ticked, if any
     */
    public function save(WebAccount $account, array $data, ?int $id = null): array
    {
        $kind = DB::table('activity_kinds')->where('id', (int) ($data['kind_id'] ?? 0))->where('is_active', true)->first();
        $errors = [];
        $kind === null && $errors['form.kind_id'] = __('agenda.errors.kind');
        $date = (string) ($data['on_date'] ?? '');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1 || ! strtotime($date)) {
            $errors['form.on_date'] = __('agenda.errors.date');
        }
        $time = fn ($v) => $v === null || $v === '' ? null : (preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', (string) $v) === 1 ? (string) $v : false);
        [$starts, $ends] = [$time($data['starts_at'] ?? null), $time($data['ends_at'] ?? null)];
        ($starts === false || $ends === false || ($starts !== null && $ends !== null && $ends < $starts)) && $errors['form.ends_at'] = __('agenda.errors.time');
        $status = in_array($data['status'] ?? '', self::STATUSES, true) ? $data['status'] : 'scheduled';

        $projectId = null;
        $city = (int) ($data['city_id'] ?? 0);
        $number = trim((string) ($data['project'] ?? ''));
        $chosen = (int) ($data['project_id'] ?? 0);
        if ($chosen > 0 || $number !== '') {
            $parsed = $chosen > 0 ? null : ProjectNumberAllocator::parse($number);
            $project = match (true) {
                $chosen > 0 => DB::table('projects as p')->where('p.id', $chosen)->whereNull('p.deleted_at')->first(['p.id', 'p.city_id']),
                $parsed === null || $parsed[0] === null => null,
                default => DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')
                    ->where('c.code', $parsed[0])->where('p.project_number', $parsed[1])->whereNull('p.deleted_at')->first(['p.id', 'p.city_id']),
            };
            if ($project === null || ! $this->access->check($account, (int) $project->city_id, 'tasks.view')) {
                $errors['form.project'] = __('agenda.errors.project');
            } else {
                $projectId = (int) $project->id;
                $city = (int) $project->city_id;
            }
        } elseif ($kind !== null && $kind->needs_project) {
            $errors['form.project'] = __('agenda.errors.project_needed');
        }
        if ($city === 0 || ! $this->access->check($account, $city, 'tasks.manage')) {
            $errors['form.city_id'] ??= __('agenda.errors.city');
        }
        $team = array_values(array_unique(array_map('intval', $data['team'] ?? [])));
        if ($city !== 0 && $team !== [] && array_diff($team, $this->candidates($city)->pluck('id')->map(fn ($i) => (int) $i)->all()) !== []) {
            $errors['form.team'] = __('agenda.errors.team');
        }
        $team === [] && $errors['form.team'] ??= __('agenda.errors.team_needed');

        $before = null;
        if ($id !== null) {
            $before = $this->find($account, $id);
            if ($before === null || ! $before['can_edit']) {
                $this->audit->record($account->id, 'access.denied', 'denied', $before['city_id'] ?? null);
                abort(403);
            }
        }
        // Done only with its record (owner, 15 Dec 2026): a visit needs its visit in the checklist, a price quote its quote, and so on.
        if ($status === 'done' && $projectId !== null && $kind !== null && ($before === null || $before['stored_status'] !== 'done')) {
            $proofs = app(ActivityProof::class);
            $proof = $proofs->proofOf($kind);
            if ($proof !== null && ! $proofs->has($projectId, $proof)) {
                $missing = $proofs->missing($projectId, $proof) ?? [];
                $errors['form.status'] = __($missing === [] ? 'agenda.proof.required' : 'agenda.proof.partial', ['record' => __('agenda.proof.labels.'.$proof), 'missing' => FollowPath::sentence($missing)]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $now = now();
        $values = ['city_id' => $city, 'activity_kind_id' => (int) $kind->id, 'project_id' => $projectId, 'on_date' => $date, 'starts_at' => $starts, 'ends_at' => $ends,
            'place' => $this->text($data['place'] ?? null, 255), 'status' => $status, 'result' => $this->text($data['result'] ?? null, 5000), 'note' => $this->text($data['note'] ?? null, 5000),
            'updated_by_account_id' => $account->id, 'updated_at' => $now];
        DB::transaction(function () use (&$id, $values, $account, $now, $team) {
            if ($id === null) {
                $id = (int) DB::table('activities')->insertGetId($values + ['created_by_account_id' => $account->id, 'created_at' => $now]);
            } else {
                DB::table('activities')->where('id', $id)->update($values);
                DB::table('activity_assignees')->where('activity_id', $id)->delete();
            }
            foreach ($team as $member) {
                DB::table('activity_assignees')->insert(['activity_id' => $id, 'account_id' => $member, 'created_at' => $now]);
            }
        });

        $kindName = (string) $kind->name_ar;
        // A person takes "done" back although the record is complete: noted with the activity's id, so ActivityProof::sync() leaves it open.
        $proof = $before !== null && $before['stored_status'] === 'done' && in_array($status, self::OPEN, true) && $projectId !== null ? app(ActivityProof::class)->proofOf($kind) : null;
        $kept = $proof !== null && app(ActivityProof::class)->has($projectId, $proof) ? [['field' => ActivityProof::KEPT_OPEN, 'before' => null, 'after' => $id]] : [];
        $this->audit->record($account->id, 'agenda.saved', 'succeeded', $city, subjectType: $projectId === null ? null : 'application_entity', subjectId: $projectId,
            details: [...$kept, ['field' => 'activity', 'before' => $before === null ? null : $before['kind'].' — '.$before['on_date'].' — '.__('agenda.status.'.$before['stored_status'], [], 'ar'),
                'after' => $kindName.' — '.$date.' — '.__('agenda.status.'.$status, [], 'ar')]]);

        // Taken back from done: the tick or the "yes, it is done" this activity gave its step is taken back too.
        if ($before !== null && $before['stored_status'] === 'done' && $status !== 'done' && $before['project_id'] !== null && $kind->follow_step_id !== null) {
            $own = DB::table('project_follow_steps')->where('project_id', $before['project_id'])->where('follow_step_id', $kind->follow_step_id)->whereNull('deleted_at')
                ->where('status', 'done')->whereIn('source', ['manual', 'auto'])->where('note', __('agenda.step_note', ['date' => $before['on_date']], 'ar'))->exists();
            $project = DB::table('projects')->where('id', $before['project_id'])->first(['id', 'city_id', 'responsible_account_id', 'project_subtype_id']);
            $step = $this->path->steps()->firstWhere('id', (int) $kind->follow_step_id);
            if ($own && $step !== null && $this->path->canTick($account, $project, $step)) {
                // Removed, not turned to "not done": a step whose record is complete waits for the answer again.
                DB::table('project_follow_steps')->where('project_id', $before['project_id'])->where('follow_step_id', $kind->follow_step_id)
                    ->update(['deleted_at' => now(), 'updated_at' => now(), 'done_by_account_id' => $account->id]);
                $this->audit->record($account->id, 'follow.step_set', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: (int) $project->id,
                    details: [['field' => 'follow_step', 'before' => $step->name_ar.' — '.__('follow.status.done', [], 'ar'), 'after' => __('agenda.step_undone', ['date' => $date], 'ar')]]);
            }
        }

        // Done with a project: the step the activity carries out is ticked, when the account may tick it and it is still open. For a step with
        // a record this is the answer "yes, it is done", so only marking the activity done gives it, not a later change of a done activity.
        $marked = $before === null || $before['stored_status'] !== 'done';
        $ticked = null;
        if ($status === 'done' && $projectId !== null && $kind->follow_step_id !== null) {
            $project = DB::table('projects')->where('id', $projectId)->first(['id', 'city_id', 'responsible_account_id', 'project_subtype_id']);
            $step = collect($this->path->paths(collect([$project]))[$projectId]['steps'])->firstWhere('id', (int) $kind->follow_step_id);
            // Never without its record (FollowPath::set refuses it): the activity is saved, the step waits for the record.
            $provable = $step !== null && ($step['proof'] === 'manual' || ($step['proved'] && $marked));
            if ($provable && $step['applies'] === 'yes' && $step['status'] === 'open' && $this->path->canTick($account, $project, (object) $step)) {
                $this->path->set($account, $projectId, (int) $kind->follow_step_id, 'done', __('agenda.step_note', ['date' => $date], 'ar'));
                $ticked = $step['name'];
            }
        }

        // X13.4: a contract signing, a lawyer's check or a hold puts a row in the lawyer's queue; a disbursement order or a handover one in the logistics queue.
        $queue = app(LegalQueue::class)->fromActivity($id) ? 'legal' : (app(LogisticsQueue::class)->fromActivity($id) ? 'logistics' : null);

        return ['id' => $id, 'step' => $ticked, 'queue' => $queue];
    }

    public function delete(WebAccount $account, int $id): void
    {
        $row = $this->find($account, $id);
        if ($row === null || ! $row['can_edit']) {
            $this->audit->record($account->id, 'access.denied', 'denied', $row['city_id'] ?? null);
            abort(403);
        }
        DB::table('activities')->where('id', $id)->update(['deleted_at' => now(), 'updated_by_account_id' => $account->id, 'updated_at' => now()]);
        $this->audit->record($account->id, 'agenda.deleted', 'succeeded', $row['city_id'], subjectType: $row['project_id'] === null ? null : 'application_entity', subjectId: $row['project_id'],
            details: [['field' => 'activity', 'before' => $row['kind'].' — '.$row['on_date'], 'after' => null]]);
    }

    /** The day a committee held before its planned day met: a record is never dated in the future. */
    private static function heldOn(string $planned): string
    {
        return min($planned, now()->toDateString());
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** The weeks of a month for the calendar: lists of 7 dates (Saturday first) or null outside the month. */
    public static function weeks(string $month): array
    {
        $first = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $start = $first->copy();
        while ($start->dayOfWeek !== Carbon::SATURDAY) {
            $start->subDay();
        }
        $weeks = [];
        for ($day = $start->copy(); $day->lte($first->copy()->endOfMonth());) {
            $week = [];
            for ($i = 0; $i < 7; $i++, $day->addDay()) {
                $week[] = $day->month === $first->month ? $day->toDateString() : null;
            }
            $weeks[] = $week;
        }

        return $weeks;
    }
}
