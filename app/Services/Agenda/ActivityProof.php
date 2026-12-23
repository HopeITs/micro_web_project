<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Assessments\ChecklistService;
use App\Services\FollowUp\FollowPath;
use App\Services\Lifecycle\LifecycleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The agenda and the real records, both ways (owner, 15 Dec 2026, mapping approved as A1 + A2 + B1 + B2):
 * - an activity is "done" only when the record that proves it exists (a visit in the checklist, a price quote, a contract …);
 * - simple records are filled in the «done» window itself (B1), the others on their own page (B2);
 * - a record saved anywhere marks its open activity done (A1), or creates a done activity when none was planned (A2);
 * - every automatic change is reported to the user (what, which project, why) and written to the audit log.
 *
 * The proof of a kind is the proof of its follow-up step (FollowPath::proofs); the M&E visit has its own.
 */
final class ActivityProof
{
    /** Records from this day on create activities when none was planned (A2); older ones are history. Registrations count only for projects entered on the web (no desktop id), so a data transfer never creates them. */
    public const AUTO_SINCE = '2026-12-15';

    /** Filled in the «done» window (B1): they are fields of the checklist. */
    public const INLINE = ['church_opinion', 'key_people', 'checklist_shop_visit', 'checklist_home_visit', 'skills_test', 'team_meeting', 'checklist_committee', 'notified', 'checklist_management_training'];

    /** Recorded on their own page (B2): route and anchor. */
    public const PAGES = [
        'full_form' => ['applications.edit', ''], 'price_quote' => ['purchasing.show', ''], 'equipment_receipt' => ['purchasing.show', ''],
        'disbursement' => ['applications.paper-data', ''], 'contract' => ['applications.paper-data', ''],
        'attachment_legal' => ['projects.show', '#attachments'], 'attachment_financial' => ['projects.show', '#attachments'], 'attachment_hold' => ['projects.show', '#attachments'],
        'visit_opening' => ['visits.hub', ''], 'me_visit' => ['visits.hub', ''], 'me_visit_1' => ['visits.hub', ''], 'me_visit_2' => ['visits.hub', ''], 'me_visit_3' => ['visits.hub', ''], 'me_visit_4' => ['visits.hub', ''], 'me_visit_5' => ['visits.hub', ''], 'website_story' => ['projects.show', '#story'], 'website_english' => ['projects.show', '#story'], 'website_published' => ['projects.show', '#story'], 'checklist_print' => ['checklists.show', ''],
    ];

    /** Kinds with no step of the path whose record is known (owner, 16 Dec 2026: zero form = the preliminary form, full = completed later). */
    private const OWN = ['M&E visit' => 'me_visit', 'Zero form registration' => 'zero_form', 'Full form registration' => 'full_form'];

    /** Proofs that are no record of their own (set elsewhere or by hand): no requirement. */
    private const NONE = ['manual', 'responsible', 'decision'];

    public function __construct(private FollowPath $path, private ChecklistService $checklists, private AccountAccess $access, private AccountAuditTrail $audit) {}

    /** The record that proves an activity kind, or null when it has none (a meeting, a registration, the lawyer check). */
    public function proofOf(object $kind): ?string
    {
        if ($kind->follow_step_id === null) {
            return self::OWN[$kind->name_en ?? ''] ?? null;
        }
        $proof = $this->path->steps()->firstWhere('id', (int) $kind->follow_step_id)?->proof;

        return $proof === null || in_array($proof, self::NONE, true) ? null : $proof;
    }

    public function has(int $projectId, string $proof): bool
    {
        return isset($this->proven([$projectId])[$proof][$projectId]);
    }

    /**
     * What is proved for the projects: the proofs of the path, plus the two registrations.
     *
     * @param  list<int>  $ids
     * @return array<string, array<int, true>>
     */
    public function proven(array $ids): array
    {
        $proofs = $this->path->proofs($ids);
        foreach (DB::table('projects')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'application_stage']) as $p) {
            $proofs['zero_form'][(int) $p->id] = true;
            if (($p->application_stage ?? 'full') === 'full') {
                $proofs['full_form'][(int) $p->id] = true;
            }
        }

        return $proofs;
    }

    public function link(string $proof, int $projectId): ?string
    {
        if (in_array($proof, self::INLINE, true)) {
            return route('checklists.show', ['locale' => app()->getLocale(), 'project' => $projectId]);
        }
        [$route, $anchor] = self::PAGES[$proof] ?? [null, ''];

        return $route === null ? null : route($route, ['locale' => app()->getLocale(), 'project' => $projectId]).$anchor;
    }

    // ---------------------------------------------------------------- B1: the small form of the «done» window

    /**
     * What window() and fill() need when there is no activity: a step pressed on the project follow-up page, dated today.
     *
     * @return array{project_id: int, city_id: int, on_date: string, starts_at: null, place: null, project: string, beneficiary: ?string}
     */
    public static function forProject(int $projectId): array
    {
        $p = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $projectId)->first(['p.city_id', 'c.code', 'p.project_number']);
        $person = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $projectId)->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->first(['pe.first_name', 'pe.last_name']);

        return ['project_id' => $projectId, 'city_id' => (int) $p->city_id, 'on_date' => now()->toDateString(), 'starts_at' => null, 'place' => null,
            'project' => $p->code.'-'.$p->project_number, 'beneficiary' => $person === null ? null : trim($person->first_name.' '.$person->last_name)];
    }

    /**
     * What the «done» window needs to fill the record: the fields, their defaults from the activity, and the lists to choose from.
     *
     * @param  array<string, mixed>  $activity  as Agenda::find or forProject() gives it
     * @return array{proof: string, inline: bool, link: ?string, can: bool, defaults: array<string, string>, key_people: Collection, team: Collection, senders: Collection}
     */
    public function window(WebAccount $account, array $activity, string $proof): array
    {
        $project = DB::table('projects')->where('id', $activity['project_id'])->first(['id', 'city_id']);
        $inline = in_array($proof, self::INLINE, true);
        $can = $inline && $this->access->check($account, (int) $project->city_id, 'assessments.view') && $this->checklists->canManage($account, $project);
        $city = (int) $project->city_id;

        return [
            'proof' => $proof, 'inline' => $inline, 'link' => $this->link($proof, (int) $project->id), 'can' => $can,
            'defaults' => ['date' => $activity['on_date'], 'time' => (string) ($activity['starts_at'] ?? ''), 'text' => '', 'member' => '', 'visitor_1' => '', 'visitor_2' => '',
                'tester' => '', 'examiner' => '', 'result' => '', 'trainer' => '', 'place' => (string) ($activity['place'] ?? ''), 'sender' => (string) $account->id],
            'key_people' => $can && $proof === 'key_people' ? $this->checklists->members($city, 'k')->where('id', '!=', $this->churchId($city))->values() : collect(),
            'team' => $can && in_array($proof, ['checklist_shop_visit', 'checklist_home_visit', 'skills_test'], true) ? $this->checklists->members($city, 't') : collect(),
            'senders' => $can && $proof === 'notified' ? $this->checklists->senders($city) : collect(),
        ];
    }

    /**
     * Writes the record of the «done» window into the checklist, through ChecklistService (its rules, rights and audit).
     *
     * @param  array<string, mixed>  $activity
     * @param  array<string, string>  $data
     * @return string what was recorded, for the notice
     */
    public function fill(WebAccount $account, array $activity, string $proof, array $data): string
    {
        abort_unless(in_array($proof, self::INLINE, true), 422);
        $projectId = (int) $activity['project_id'];
        $state = $this->checklists->load($account, $projectId);
        $date = (string) ($data['date'] ?? '');
        $needDate = ! in_array($proof, ['church_opinion', 'key_people'], true);
        if ($needDate && (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1 || ! strtotime($date))) {
            throw ValidationException::withMessages(['proof.date' => __('agenda.errors.date')]);
        }
        $text = trim((string) ($data['text'] ?? ''));
        $h = &$state['header'];
        switch ($proof) {
            case 'church_opinion':
                $text === '' && throw ValidationException::withMessages(['proof.text' => __('agenda.proof.errors.opinion')]);
                $church = $this->churchId((int) $activity['city_id'])
                    ?? throw ValidationException::withMessages(['proof.text' => __('agenda.proof.errors.no_church')]);
                $state['members']['k'][] = ['id' => null, 'checklist_member_id' => (string) $church, 'checklist_opinion_id' => '', 'notes' => $text, 'name_notes' => '', 'role_notes' => ''];
                break;
            case 'key_people':
                (($data['member'] ?? '') === '' || $text === '') && throw ValidationException::withMessages(['proof.member' => __('agenda.proof.errors.key_people')]);
                $state['members']['k'][] = ['id' => null, 'checklist_member_id' => (string) $data['member'], 'checklist_opinion_id' => '', 'notes' => $text,
                    'name_notes' => mb_substr(trim((string) ($data['name'] ?? '')), 0, 255), 'role_notes' => ''];
                break;
            case 'checklist_shop_visit':
            case 'checklist_home_visit':
                $p = $proof === 'checklist_shop_visit' ? 'project' : 'home';
                $h['has_'.$p.'_visit'] = '1';
                $h[$p.'_visit_date'] = $date;
                $h[$p.'_visit_time'] = mb_substr((string) ($data['time'] ?? ''), 0, 20);
                $h[$p.'_visitor_1_id'] = (string) ($data['visitor_1'] ?? '');
                $h[$p.'_visitor_2_id'] = (string) ($data['visitor_2'] ?? '');
                $text !== '' && $h[$p.'_visit_note'] = $text;
                break;
            case 'skills_test':
                $h['has_professional_test'] = '1';
                $h['professional_test_date'] = $date;
                $h['professional_test_note'] = mb_substr(trim((string) ($data['examiner'] ?? '')), 0, 255);
                $h['professional_tester_id'] = (string) ($data['tester'] ?? '');
                $h['professional_test_result'] = (string) ($data['result'] ?? '');
                break;
            case 'team_meeting':
                $h['team_date'] = $date;
                break;
            case 'checklist_committee':
                $h['committee_date'] = $date;
                break;
            case 'notified':
                $h['rejection_message'] = '1';
                $h['rejection_message_date'] = $date;
                $h['rejection_message_sender_account_id'] = (string) ($data['sender'] ?? $account->id);
                break;
            case 'checklist_management_training':
                $h['has_management_training'] = '1';
                $h['management_training_date'] = $date;
                $h['management_trainer'] = mb_substr(trim((string) ($data['trainer'] ?? '')), 0, 255);
                $h['management_training_place'] = mb_substr(trim((string) ($data['place'] ?? '')), 0, 255);
                break;
        }
        unset($h);
        try {
            $this->checklists->save($account, $projectId, $state);
        } catch (ValidationException $e) {
            // The checklist's own messages, shown in the window.
            throw ValidationException::withMessages(['proof.record' => collect($e->errors())->flatten()->unique()->implode(' ')]);
        }

        return __('agenda.proof.labels.'.$proof);
    }

    /** The city's key person «الطائفة» (the church), if the list has it. */
    private function churchId(int $city): ?int
    {
        $id = DB::table('checklist_members as m')->join('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')->where('m.city_id', $city)
            ->where('p.type', 'k')->where('m.is_active', true)->where('m.name_ar', FollowPath::CHURCH_MEMBER)->value('m.id');

        return $id === null ? null : (int) $id;
    }

    /** Whether a checklist field the window would write is already filled (it is then kept, and the window says so). */
    public function filledDate(int $projectId, string $proof): ?string
    {
        $column = ['checklist_shop_visit' => 'project_visit_date', 'checklist_home_visit' => 'home_visit_date', 'skills_test' => 'professional_test_date',
            'team_meeting' => 'team_date', 'checklist_committee' => 'committee_date', 'notified' => 'rejection_message_date', 'checklist_management_training' => 'management_training_date'][$proof] ?? null;

        return $column === null ? null : DB::table('checklists')->where('project_id', $projectId)->whereNull('deleted_at')->whereNotNull($column)->value($column);
    }

    // ---------------------------------------------------------------- A1 + A2: records saved anywhere

    /**
     * Brings the agenda in line with the records of the cities: open activities whose record now exists are marked done (A1); records
     * saved since AUTO_SINCE with no activity of their kind get a done activity marked "automatic" (A2). Returns what was changed, for
     * the notice; an activity once created and then deleted is never created again.
     *
     * @param  list<int>  $cities
     * @return array{done: list<array<string, mixed>>, created: list<array<string, mixed>>}
     */
    public function sync(WebAccount $account, array $cities, Agenda $agenda): array
    {
        $out = ['done' => [], 'created' => []];
        if ($cities === []) {
            return $out;
        }
        $kinds = $agenda->kinds()->each(fn ($k) => $k->proof = $this->proofOf($k))->filter(fn ($k) => $k->proof !== null)->keyBy('id');
        if ($kinds->isEmpty()) {
            return $out;
        }
        $now = now();
        $codes = DB::table('cities')->pluck('code', 'id');
        $numbers = fn (array $ids) => DB::table('projects')->whereIn('id', $ids)->get(['id', 'city_id', 'project_number'])->keyBy('id');

        // A1: open activities whose record exists.
        $open = DB::table('activities')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNotNull('project_id')
            ->whereIn('status', Agenda::OPEN)->whereIn('activity_kind_id', $kinds->keys()->all())->get(['id', 'project_id', 'activity_kind_id', 'on_date', 'city_id', 'result']);
        if ($open->isNotEmpty()) {
            $proofs = $this->proven($open->pluck('project_id')->unique()->map(fn ($i) => (int) $i)->values()->all());
            $projects = $numbers($open->pluck('project_id')->unique()->all());
            foreach ($open as $a) {
                $kind = $kinds[$a->activity_kind_id];
                if (! isset($proofs[$kind->proof][(int) $a->project_id])) {
                    continue;
                }
                $why = __('agenda.proof.auto_done', ['record' => __('agenda.proof.labels.'.$kind->proof, [], 'ar')], 'ar');
                DB::table('activities')->where('id', $a->id)->update(['status' => 'done', 'result' => trim(($a->result ? $a->result."\n" : '').$why), 'updated_at' => $now]);
                $p = $projects[$a->project_id];
                $out['done'][] = ['id' => (int) $a->id, 'kind' => $kind->name, 'project' => $codes[$p->city_id].'-'.$p->project_number, 'project_id' => (int) $a->project_id,
                    'date' => substr((string) $a->on_date, 0, 10), 'record' => __('agenda.proof.labels.'.$kind->proof), 'city' => (int) $a->city_id];
            }
        }

        // A2: records since AUTO_SINCE without an activity of their kind.
        $byProof = $kinds->groupBy('proof');
        foreach ($this->dated(array_keys($byProof->all()), $cities) as $record) {
            $kind = $byProof[$record['proof']]->first();
            $exists = DB::table('activities')->where('project_id', $record['project_id'])->where('activity_kind_id', $kind->id)->exists(); // deleted ones count too
            if ($exists) {
                continue;
            }
            $p = DB::table('projects')->where('id', $record['project_id'])->first(['id', 'city_id', 'project_number', 'responsible_account_id']);
            $id = (int) DB::table('activities')->insertGetId(['city_id' => $p->city_id, 'activity_kind_id' => $kind->id, 'project_id' => $p->id, 'on_date' => $record['date'],
                'status' => 'done', 'note' => __('agenda.proof.auto_created', ['record' => __('agenda.proof.labels.'.$record['proof'], [], 'ar')], 'ar'),
                'created_by_account_id' => null, 'updated_by_account_id' => null, 'created_at' => $now, 'updated_at' => $now]);
            $who = $record['account'] ?? $p->responsible_account_id;
            if ($who !== null) {
                DB::table('activity_assignees')->insert(['activity_id' => $id, 'account_id' => $who, 'created_at' => $now]);
            }
            $out['created'][] = ['id' => $id, 'kind' => $kind->name, 'project' => $codes[$p->city_id].'-'.$p->project_number, 'project_id' => (int) $p->id,
                'date' => $record['date'], 'record' => __('agenda.proof.labels.'.$record['proof']), 'city' => (int) $p->city_id];
        }

        foreach (collect([...$out['done'], ...$out['created']])->groupBy('city') as $city => $rows) {
            $this->audit->record($account->id, 'agenda.synced', 'succeeded', (int) $city, details: $rows->map(fn ($r) => ['field' => 'activity',
                'before' => in_array($r, $out['done'], true) ? __('agenda.status.scheduled', [], 'ar') : null, 'after' => $r['kind'].' — '.$r['project'].' — '.$r['date']])->values()->all());
        }

        return $out;
    }

    /**
     * Records of the cities dated from AUTO_SINCE on, with their project and date.
     *
     * @param  list<string>  $proofs
     * @param  list<int>  $cities
     * @return list<array{proof: string, project_id: int, date: string}>
     */
    public function dated(array $proofs, array $cities): array
    {
        $since = self::AUTO_SINCE;
        $today = now()->toDateString();
        $q = [];
        $checklist = ['checklist_shop_visit' => 'project_visit_date', 'checklist_home_visit' => 'home_visit_date', 'skills_test' => 'professional_test_date', 'team_meeting' => 'team_date',
            'checklist_committee' => 'committee_date', 'notified' => 'rejection_message_date', 'checklist_management_training' => 'management_training_date'];
        foreach ($proofs as $proof) {
            $rows = match (true) {
                isset($checklist[$proof]) => DB::table('checklists')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNotNull('project_id')
                    ->whereBetween($checklist[$proof], [$since, $today])->get(['project_id', $checklist[$proof].' as d']),
                in_array($proof, ['church_opinion', 'key_people'], true) => DB::table('checklist_member_opinions as o')->join('checklist_members as m', 'm.id', '=', 'o.checklist_member_id')
                    ->join('project_applicants as a', fn ($j) => $j->on('a.person_id', '=', 'o.person_id')->whereNull('a.deleted_at'))
                    ->whereIn('o.city_id', $cities)->whereNull('o.deleted_at')->where('o.location', 'k')->where('o.created_at', '>=', $since)
                    ->where('m.name_ar', $proof === 'church_opinion' ? '=' : '!=', FollowPath::CHURCH_MEMBER)->get(['a.project_id', 'o.created_at as d']),
                $proof === 'price_quote' => DB::table('price_quotes')->whereIn('city_id', $cities)->whereNull('deleted_at')->where('created_at', '>=', $since)->get(['project_id', DB::raw('COALESCE(quoted_on, created_at) as d')]),
                $proof === 'disbursement' => DB::table('disbursement_requests')->whereIn('city_id', $cities)->whereNull('deleted_at')->where('created_at', '>=', $since)->get(['project_id', DB::raw('COALESCE(requested_on, created_at) as d')]),
                $proof === 'equipment_receipt' => DB::table('equipment_receipts')->whereIn('city_id', $cities)->whereNull('deleted_at')->where('created_at', '>=', $since)->get(['project_id', DB::raw('COALESCE(received_on, created_at) as d')]),
                $proof === 'contract' => DB::table('partnership_contracts')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereBetween('signed_on', [$since, $today])->get(['project_id', 'signed_on as d']),
                $proof === 'visit_opening' => DB::table('visits')->whereIn('city_id', $cities)->whereNull('deleted_at')->where('kind', 'like', '%-op')->whereBetween('visit_date', [$since, $today])->get(['project_id', 'visit_date as d']),
                $proof === 'me_visit' => DB::table('me_visits')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNotNull('project_id')->whereBetween('visit_date', [$since, $today])->get(['project_id', 'visit_date as d']),
                $proof === 'website_story' => DB::table('website_stories')->whereIn('city_id', $cities)->where('status', 'sent')->whereNull('deleted_at')->where('sent_at', '>=', $since)->get(['project_id', 'sent_at as d']),
                in_array($proof, ['attachment_legal', 'attachment_financial', 'attachment_hold'], true) => DB::table('attachments as a')->join('attachment_types as t', 't.id', '=', 'a.attachment_type_id')
                    ->whereIn('a.city_id', $cities)->whereNull('a.deleted_at')->whereNotNull('a.project_id')->where('a.created_at', '>=', $since)
                    ->when($proof === 'attachment_hold', fn ($w) => $w->where('t.name_en', 'Detention'), fn ($w) => $w->where('t.category', $proof === 'attachment_legal' ? 'أوراق قانونية - Legal' : 'أوراق مالية - Financial'))
                    ->get(['a.project_id', 'a.created_at as d']),
                $proof === 'zero_form' => DB::table('projects')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNull('legacy_id')->where('created_at', '>=', $since)->where('request_date', '>=', $since)
                    ->where(fn ($w) => $w->where('application_stage', 'preliminary')->orWhereExists(fn ($e) => $e->from('project_state_history as h')
                        ->join('project_states as s', 's.id', '=', 'h.project_state_id')->whereColumn('h.project_id', 'projects.id')->where('s.name_en', LifecycleService::ON_HOLD)))
                    ->get(['id as project_id', 'created_at as d', 'program_registrar_account_id as account']),
                $proof === 'full_form' => DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->join('projects as p', 'p.id', '=', 'h.project_id')
                    ->whereIn('p.city_id', $cities)->whereNull('p.deleted_at')->where('s.name_en', LifecycleService::WAITING)->whereNull('p.legacy_id')->where('h.created_at', '>=', $since)->where('h.changed_on', '>=', $since)
                    ->get(['h.project_id', 'h.changed_on as d', DB::raw('COALESCE(p.edited_by_account_id, p.program_registrar_account_id) as account')]),
                $proof === 'checklist_print' => DB::table('account_audit_events')->where('event_type', 'assessments.printed')->whereIn('city_id', $cities)->where('occurred_at', '>=', $since)
                    ->whereNotNull('subject_id')->get(['subject_id as project_id', 'occurred_at as d']),
                default => collect(),
            };
            // The first record of each project.
            foreach ($rows->sortBy('d')->unique('project_id') as $r) {
                $q[] = ['proof' => $proof, 'project_id' => (int) $r->project_id, 'date' => substr((string) $r->d, 0, 10), 'account' => isset($r->account) ? (int) $r->account : null];
            }
        }

        return $q;
    }
}
