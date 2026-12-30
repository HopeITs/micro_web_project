<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Agenda\ActivityProof;
use App\Services\Agenda\Agenda;
use App\Services\Applications\ApplicationService;
use App\Services\FollowUp\FollowPath;
use App\Services\Papers\DeedPaper;
use App\Services\ProjectNumberAllocator;
use App\Support\AccountLabel;
use App\Support\TableTools\PickedRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X13.4 the lawyer's queue (plan approved 14 Dec 2026; papers decided 15 Dec 2026): a row per thing the lawyer must do for a project —
 * a contract to sign, a check (كشف), a hold (حجز), a clearance (براءة ذمة) or a booking. A row appears by itself when such an activity is
 * planned in the agenda, or is added by hand. The papers are printed from the row (the existing papers, which keep their own rights);
 * printing is recorded but is not doing: the row is done when the lawyer marks it, and then the activity and the step of the path follow.
 * A contract is done only once the signed contract is recorded, a hold once its attachment is there (the same rule as the agenda).
 */
final class LegalQueue
{
    /** X17.3.2: what each column of the list is ordered by (App\Support\RowOrder). */
    public const ORDERS = ['project' => ['project'], 'beneficiary' => ['beneficiary'], 'city' => ['city'], 'career' => ['career'], 'date' => ['scheduled_on', 'time', 'scheduled_on']];

    public const KINDS = ['contract', 'inspection', 'hold', 'clearance', 'booking'];

    /** Activity kinds that put a row in the queue. */
    public const FROM_ACTIVITY = ['توقيع العقد' => 'contract', 'كشف محامي' => 'inspection', 'حجز' => 'hold'];

    /** The papers of each row: route, its parameters, the label key; and where their data is written. */
    public const PAPERS = [
        'contract' => ['partnership-contract' => 'finance', 'promissory-note' => 'finance', 'deeds' => 'deeds'],
        'clearance' => ['clearance' => 'finance'],
    ];

    /** The record a kind needs before it is done (App\Services\Agenda\ActivityProof). */
    public const RECORDS = ['contract' => 'contract', 'hold' => 'attachment_hold'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private FollowPath $path, private ActivityProof $proofs) {}

    /** @return Collection<int, object> cities where the account works the queue */
    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'legal_queue.manage');
    }

    /**
     * @param  list<int>  $cities
     * @param  array{tab?: string, kind?: list<string>, q?: string, ids?: list<int>}  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(WebAccount $account, array $cities, array $filters = []): array
    {
        $allowed = $this->cities($account)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $cities = array_values(array_intersect($cities === [] ? $allowed : array_map('intval', $cities), $allowed));
        if ($cities === []) {
            return [];
        }
        $kinds = array_values(array_intersect($filters['kind'] ?? [], self::KINDS));
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        $rows = DB::table('legal_queue_items as i')->join('projects as p', 'p.id', '=', 'i.project_id')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->leftJoin('careers as cr', 'cr.id', '=', 'p.career_id')
            ->leftJoin('project_applicants as pa', fn ($j) => $j->on('pa.project_id', '=', 'p.id')->where('pa.role', ApplicationService::BENEFICIARY)->whereNull('pa.deleted_at'))
            ->leftJoin('people as pe', 'pe.id', '=', 'pa.person_id')
            ->leftJoin('web_accounts as pb', 'pb.id', '=', 'i.printed_by_account_id')->leftJoin('web_accounts as db', 'db.id', '=', 'i.done_by_account_id')
            ->whereNull('i.deleted_at')->whereIn('i.city_id', $cities)
            ->when(isset($filters['ids']), fn ($w) => $w->whereIn('i.id', array_map('intval', $filters['ids'])))
            ->tap(fn ($w) => PickedRows::narrow($w, 'i.id', $filters))
            ->when(isset($filters['project']), fn ($w) => $w->where('i.project_id', (int) $filters['project']))
            ->when($kinds !== [], fn ($w) => $w->whereIn('i.kind', $kinds))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $number = ProjectNumberAllocator::parse($q);
                $w->where('pe.first_name', 'like', $like)->orWhere('pe.last_name', 'like', $like)->orWhere('cr.name_ar', 'like', $like)->orWhere('i.details', 'like', $like);
                $number !== null && $w->orWhere('p.project_number', $number[1]);
                ctype_digit($q) && $w->orWhere('p.project_number', (int) $q);
            }))
            ->orderByRaw('CASE WHEN i.done_on IS NULL THEN 0 ELSE 1 END')->orderByRaw('COALESCE(i.scheduled_on, ?)', ['9999-12-31'])->orderBy('i.id')->limit(2000)
            ->get(['i.*', 'p.project_number', 'p.city_id as project_city', 'c.code', 'c.name_ar as city_ar', 'c.name_en as city_en', 'cr.name_ar as career_ar', 'cr.name_en as career_en',
                'pe.first_name', 'pe.last_name', 'pe.father_name', 'pb.username as printed_by', 'pb.display_name_ar as printed_by_ar', 'db.username as done_by', 'db.display_name_ar as done_by_ar']);
        $en = app()->isLocale('en');

        return $rows->map(function ($r) use ($en) {
            $details = json_decode((string) ($r->details ?? ''), true) ?: [];
            $status = $r->done_on !== null ? 'done' : ($r->printed_at !== null ? 'printed' : 'open');

            return [
                'id' => (int) $r->id, 'kind' => $r->kind, 'status' => $status, 'project_id' => (int) $r->project_id, 'city_id' => (int) $r->city_id,
                'project' => ProjectNumberAllocator::display((string) $r->code, (int) $r->project_number), 'city' => $en && $r->city_en ? $r->city_en : $r->city_ar,
                'beneficiary' => trim(implode(' ', array_filter([$r->first_name, $r->father_name, $r->last_name]))) ?: null,
                'career' => $en && $r->career_en ? $r->career_en : $r->career_ar,
                'scheduled_on' => $r->scheduled_on ? substr((string) $r->scheduled_on, 0, 10) : null, 'time' => $r->scheduled_time,
                'printed_at' => $r->printed_at ? substr((string) $r->printed_at, 0, 16) : null, 'printed_by' => $r->printed_by === null ? null : AccountLabel::of($r->printed_by, $r->printed_by_ar),
                'done_on' => $r->done_on ? substr((string) $r->done_on, 0, 10) : null, 'done_by' => $r->done_by === null ? null : AccountLabel::of($r->done_by, $r->done_by_ar),
                'note' => $details['note'] ?? null, 'activity_id' => $details['activity_id'] ?? null, 'auto' => isset($details['activity_id']),
                'papers' => array_keys(self::PAPERS[$r->kind] ?? []),
            ];
        })->filter(fn ($r) => match ($filters['tab'] ?? 'open') {
            'open' => $r['status'] !== 'done', 'done' => $r['status'] === 'done', default => true,
        })->values()->all();
    }

    /** A planned activity of a kind the lawyer does puts (or keeps) one open row for its project, on its date. Returns true when a row was added. */
    public function fromActivity(int $activityId): bool
    {
        $a = DB::table('activities as a')->join('activity_kinds as k', 'k.id', '=', 'a.activity_kind_id')->where('a.id', $activityId)->first(['a.*', 'k.name_ar as kind_ar']);
        $kind = $a === null || $a->project_id === null ? null : (self::FROM_ACTIVITY[$a->kind_ar] ?? null);
        if ($kind === null || $a->deleted_at !== null || in_array($a->status, ['canceled'], true)) {
            return false;
        }
        $open = DB::table('legal_queue_items')->where('project_id', $a->project_id)->where('kind', $kind)->whereNull('done_on')->whereNull('deleted_at')->first();
        $now = now();
        $linked = $open !== null && (int) ((json_decode((string) $open->details, true) ?: [])['activity_id'] ?? 0) === (int) $a->id;
        if ($linked && $a->status === 'done') {
            // The activity was marked done in the agenda: its row follows.
            DB::table('legal_queue_items')->where('id', $open->id)->update(['done_on' => $now->toDateString(), 'done_by_account_id' => $a->updated_by_account_id, 'updated_at' => $now]);
            $this->audit->record($a->updated_by_account_id, 'legal_queue.done', 'succeeded', (int) $a->city_id, subjectType: 'application_entity', subjectId: (int) $a->project_id,
                details: [['field' => 'kind', 'before' => null, 'after' => $kind]]);

            return false;
        }
        if ($open !== null) {
            DB::table('legal_queue_items')->where('id', $open->id)->update(['scheduled_on' => $a->on_date, 'scheduled_time' => $a->starts_at,
                'details' => json_encode(['activity_id' => (int) $a->id] + (json_decode((string) $open->details, true) ?: []), JSON_UNESCAPED_UNICODE), 'updated_at' => $now]);

            return false;
        }
        if ($a->status === 'done') {
            return false; // a done activity is not new work for the lawyer
        }
        $id = DB::table('legal_queue_items')->insertGetId(['city_id' => $a->city_id, 'project_id' => $a->project_id, 'kind' => $kind, 'scheduled_on' => $a->on_date,
            'scheduled_time' => $a->starts_at, 'details' => json_encode(['activity_id' => (int) $a->id], JSON_UNESCAPED_UNICODE), 'created_at' => $now, 'updated_at' => $now]);
        $this->audit->record($a->updated_by_account_id ?? $a->created_by_account_id, 'legal_queue.added', 'succeeded', (int) $a->city_id,
            subjectType: 'application_entity', subjectId: (int) $a->project_id, details: [['field' => 'kind', 'before' => null, 'after' => $kind.' #'.$id]]);

        return true;
    }

    /** Adds a row by hand (a clearance, a booking, or any kind). */
    public function add(WebAccount $account, int $projectId, string $kind, ?string $date, ?string $time, ?string $note): int
    {
        in_array($kind, self::KINDS, true) || throw ValidationException::withMessages(['add.kind' => __('queues.errors.kind')]);
        $project = DB::table('projects')->where('id', $projectId)->whereNull('deleted_at')->first(['id', 'city_id']);
        $project === null && throw ValidationException::withMessages(['add.project' => __('queues.errors.project')]);
        $this->allowed($account, (int) $project->city_id);
        if ($date !== null && $date !== '' && (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1 || ! strtotime($date))) {
            throw ValidationException::withMessages(['add.date' => __('queues.errors.date')]);
        }
        $time = $time !== null && preg_match('/\A\d{2}:\d{2}\z/', $time) === 1 ? $time : null;
        $note = trim(mb_substr((string) $note, 0, 500));
        $now = now();
        $id = (int) DB::table('legal_queue_items')->insertGetId(['city_id' => $project->city_id, 'project_id' => $project->id, 'kind' => $kind, 'scheduled_on' => $date ?: null,
            'scheduled_time' => $time, 'details' => $note === '' ? null : json_encode(['note' => $note], JSON_UNESCAPED_UNICODE), 'created_at' => $now, 'updated_at' => $now]);
        $this->audit->record($account->id, 'legal_queue.added', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: (int) $project->id,
            details: [['field' => 'kind', 'before' => null, 'after' => $kind]]);

        return $id;
    }

    /** Records a printing from the row and gives the paper's address. */
    public function print(WebAccount $account, int $id, string $paper): string
    {
        $row = $this->row($account, $id);
        $where = self::PAPERS[$row->kind][$paper] ?? abort(404);
        DB::table('legal_queue_items')->where('id', $id)->update(['printed_at' => now(), 'printed_by_account_id' => $account->id, 'updated_at' => now()]);
        $this->audit->record($account->id, 'legal_queue.printed', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id, decision: 'paper:'.$paper);
        $locale = app()->getLocale();

        return $where === 'deeds' ? route('applications.deeds.print', ['locale' => $locale, 'project' => $row->project_id,
            'kind' => DeedPaper::kindFor(DB::table('projects')->where('id', $row->project_id)->first())])
            : route('applications.finance-paper', ['locale' => $locale, 'project' => $row->project_id, 'paper' => $paper]);
    }

    /** Where the data of the row's papers is reviewed and corrected before printing (the same tables the papers read). */
    public function dataLink(array $row): ?string
    {
        $locale = app()->getLocale();

        return match ($row['kind']) {
            'contract' => route('applications.paper-data', ['locale' => $locale, 'project' => $row['project_id']]),
            'clearance' => route('finance.show', ['locale' => $locale, 'project' => $row['project_id']]),
            'hold' => route('projects.show', ['locale' => $locale, 'project' => $row['project_id']]).'#attachments',
            default => null,
        };
    }

    /**
     * The lawyer marks the row done. A contract needs its signed contract, a hold its attachment. Then the activity planned for it and
     * the step of the path are done too; what was changed is returned for the notice.
     *
     * @return list<string> what else was changed
     */
    public function done(WebAccount $account, int $id): array
    {
        $row = $this->row($account, $id);
        abort_if($row->done_on !== null, 422);
        $proof = self::RECORDS[$row->kind] ?? null;
        if ($proof !== null && ! $this->proofs->has((int) $row->project_id, $proof)) {
            throw ValidationException::withMessages(['done' => __('queues.legal.needs_record', ['record' => __('agenda.proof.labels.'.$proof)])]);
        }
        $changed = [];
        DB::transaction(function () use ($account, $row, $proof, &$changed) {
            DB::table('legal_queue_items')->where('id', $row->id)->update(['done_on' => now()->toDateString(), 'done_by_account_id' => $account->id, 'updated_at' => now()]);
            $this->audit->record($account->id, 'legal_queue.done', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
                details: [['field' => 'kind', 'before' => null, 'after' => $row->kind]]);
            // The activity of the row, if it is still open.
            $details = json_decode((string) ($row->details ?? ''), true) ?: [];
            $agenda = app(Agenda::class);
            $activity = isset($details['activity_id']) ? $agenda->find($account, (int) $details['activity_id']) : null;
            if ($activity !== null && in_array($activity['stored_status'], Agenda::OPEN, true)) {
                // The lawyer may not edit the team's activity: it is marked done for them, said on the page and in the audit (its
                // step is ticked below).
                DB::table('activities')->where('id', $activity['id'])->update(['status' => 'done', 'result' => trim(($activity['result'] ?? '').' '.__('queues.legal.result', [], 'ar')),
                    'updated_by_account_id' => $account->id, 'updated_at' => now()]);
                $this->audit->record($account->id, 'agenda.synced', 'succeeded', (int) $row->city_id, details: [['field' => 'activity',
                    'before' => __('agenda.status.'.$activity['stored_status'], [], 'ar'), 'after' => $activity['kind'].' — '.$activity['project'].' — '.$activity['on_date']]]);
                $changed[] = __('queues.legal.changed_activity', ['kind' => $activity['kind'], 'date' => $activity['on_date']]);
            }
            // The lawyer's check has no record of its own; for a contract and a hold, done here is the answer "yes, the step is done" over
            // the record checked above.
            $step = $this->stepOf($row->kind);
            $project = DB::table('projects')->where('id', $row->project_id)->first();
            if ($step !== null && $this->path->canTick($account, $project, $step)
                && ($proof === null || collect($this->path->paths(collect([$project]))[(int) $project->id]['steps'])->firstWhere('id', (int) $step->id)['ask'])) {
                $this->path->set($account, (int) $row->project_id, (int) $step->id, 'done');
                $changed[] = __('queues.legal.changed_step', ['step' => $step->name_ar]);
            }
        });

        return $changed;
    }

    /**
     * done(), and what it changed beside the row (its activity, its step), as reopen() needs it.
     *
     * @return array{activity: ?array{id: int, status: string, result: ?string, mark: string}, step: ?array{id: int, was: ?array<string, mixed>, mark: string}}
     */
    public function doneToUndo(WebAccount $account, int $id): array
    {
        $row = $this->row($account, $id);
        $activityId = (int) ((json_decode((string) ($row->details ?? ''), true) ?: [])['activity_id'] ?? 0);
        $stepId = (int) ($this->stepOf($row->kind)?->id ?? 0);
        $activity = fn () => DB::table('activities')->where('id', $activityId)->first();
        $step = fn () => DB::table('project_follow_steps')->where('project_id', $row->project_id)->where('follow_step_id', $stepId)->first();
        [$activityWas, $stepWas] = [$activity(), $step()];
        $this->done($account, $id);
        [$activityMark, $stepMark] = [self::mark($activity()), self::mark($step())];

        return [
            'activity' => $activityMark === self::mark($activityWas) ? null : ['id' => $activityId, 'status' => $activityWas->status, 'result' => $activityWas->result, 'mark' => $activityMark],
            'step' => $stepMark === self::mark($stepWas) ? null : ['id' => $stepId, 'was' => $stepWas === null ? null : (array) $stepWas, 'mark' => $stepMark],
        ];
    }

    /**
     * Takes "done" back (X17.3.6, undo of the action on several rows): the row is open again, and its activity and its step are as they were.
     * Refused when the activity or the step was changed since.
     *
     * @param  array<string, mixed>  $was  what doneToUndo() gave
     */
    public function reopen(WebAccount $account, int $id, array $was): void
    {
        $row = $this->row($account, $id);
        abort_if($row->done_on === null, 422);
        DB::transaction(function () use ($account, $row, $was) {
            $same = fn (?object $now, string $mark) => self::mark($now) === $mark || throw ValidationException::withMessages(['done' => __('queues.legal.undo_changed')]);
            if ($was['activity'] !== null) {
                $activity = DB::table('activities')->where('id', $was['activity']['id'])->lockForUpdate()->first();
                $same($activity, $was['activity']['mark']);
                DB::table('activities')->where('id', $activity->id)->update(['status' => $was['activity']['status'], 'result' => $was['activity']['result'], 'updated_by_account_id' => $account->id, 'updated_at' => now()]);
                $this->audit->record($account->id, 'agenda.synced', 'succeeded', (int) $row->city_id, details: [['field' => 'activity',
                    'before' => __('agenda.status.done', [], 'ar'), 'after' => __('agenda.status.'.$was['activity']['status'], [], 'ar').' — '.substr((string) $activity->on_date, 0, 10)]]);
            }
            if ($was['step'] !== null) {
                $same(DB::table('project_follow_steps')->where('project_id', $row->project_id)->where('follow_step_id', $was['step']['id'])->lockForUpdate()->first(), $was['step']['mark']);
                $this->path->putBack($account, (int) $row->project_id, (int) $was['step']['id'], $was['step']['was']);
            }
            DB::table('legal_queue_items')->where('id', $row->id)->update(['done_on' => null, 'done_by_account_id' => null, 'updated_at' => now()]);
            $this->audit->record($account->id, 'legal_queue.undone', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
                details: [['field' => 'kind', 'before' => $row->kind, 'after' => null]]);
        });
    }

    /** The step of the path a kind of row carries out. */
    private function stepOf(string $kind): ?object
    {
        return match (true) {
            isset(self::RECORDS[$kind]) => $this->path->steps()->firstWhere('proof', self::RECORDS[$kind]),
            $kind === 'inspection' => $this->path->steps()->firstWhere('name_ar', 'كشف المحامي'),
            default => null,
        };
    }

    private static function mark(?object $row): string
    {
        return md5((string) json_encode($row));
    }

    /** Deletes a row added by mistake (the papers and records stay). */
    public function delete(WebAccount $account, int $id): void
    {
        $row = $this->row($account, $id);
        DB::table('legal_queue_items')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'legal_queue.deleted', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
            details: [['field' => 'kind', 'before' => $row->kind, 'after' => null]]);
    }

    private function row(WebAccount $account, int $id): object
    {
        $row = DB::table('legal_queue_items')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $this->allowed($account, (int) $row->city_id);

        return $row;
    }

    private function allowed(WebAccount $account, int $city): void
    {
        if (! $this->access->check($account, $city, 'legal_queue.manage')) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
    }
}
