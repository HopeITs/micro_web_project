<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\FollowUp\FollowPath;
use App\Services\ProjectNumberAllocator;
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
     * @param  array{cities?: list<int>, kind?: list<string>, status?: list<string>, place?: list<string>, assignee?: list<string>, mine?: bool, q?: string}  $filters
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
            ->orderBy('w.username')->get(['aa.activity_id', 'w.id', 'w.username'])->groupBy('activity_id');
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
            $team = ($people[$r->id] ?? collect())->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->username])->values()->all();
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
                'step' => $step['name'] ?? null, 'team' => $team, 'can_edit' => $canEdit,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- writing

    /** Accounts that may be put on an activity in a city (the same as the responsible volunteer). */
    public function candidates(int $city): Collection
    {
        return $this->path->candidates($city);
    }

    /**
     * Adds or changes an activity. `$data`: kind_id, on_date, starts_at, ends_at, place, status, result, note, project (a number such as
     * ALP-1184, or empty), city_id (used when there is no project), team (account ids).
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
        if ($number !== '') {
            $parsed = ProjectNumberAllocator::parse($number);
            $project = $parsed === null || $parsed[0] === null ? null : DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')
                ->where('c.code', $parsed[0])->where('p.project_number', $parsed[1])->whereNull('p.deleted_at')->first(['p.id', 'p.city_id']);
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
        $this->audit->record($account->id, 'agenda.saved', 'succeeded', $city, subjectType: $projectId === null ? null : 'application_entity', subjectId: $projectId,
            details: [['field' => 'activity', 'before' => $before === null ? null : $before['kind'].' — '.$before['on_date'].' — '.__('agenda.status.'.$before['stored_status'], [], 'ar'),
                'after' => $kindName.' — '.$date.' — '.__('agenda.status.'.$status, [], 'ar')]]);

        // Done with a project: the step the activity carries out is ticked, when the account may tick it and it is still open.
        $ticked = null;
        if ($status === 'done' && $projectId !== null && $kind->follow_step_id !== null) {
            $project = DB::table('projects')->where('id', $projectId)->first(['id', 'city_id', 'responsible_account_id', 'project_subtype_id']);
            $step = collect($this->path->paths(collect([$project]))[$projectId]['steps'])->firstWhere('id', (int) $kind->follow_step_id);
            if ($step !== null && $step['applies'] === 'yes' && $step['status'] === 'open' && $this->path->canTick($account, $project, (object) $step)) {
                $this->path->set($account, $projectId, (int) $kind->follow_step_id, 'done', __('agenda.step_note', ['date' => $date], 'ar'));
                $ticked = $step['name'];
            }
        }

        return ['id' => $id, 'step' => $ticked];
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
        for ($day = $start->copy(); $day->lte($first->copy()->endOfMonth()); ) {
            $week = [];
            for ($i = 0; $i < 7; $i++, $day->addDay()) {
                $week[] = $day->month === $first->month ? $day->toDateString() : null;
            }
            $weeks[] = $week;
        }

        return $weeks;
    }
}
