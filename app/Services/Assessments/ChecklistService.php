<?php

declare(strict_types=1);

namespace App\Services\Assessments;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Applications\ApplicationService;
use App\Services\Applications\ProjectScores;
use App\Services\People\PeopleService;
use App\Services\Strength\StrengthService;
use App\Support\AccountLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The assessment checklist of an application (M4.7, desktop CheckList_Form), on the unified schema. A checklist belongs to a person:
 * every beneficiary of the project (the owner and each partner) has their own, chosen on the page as on the desktop; without a choice
 * it is the project's beneficiary. The need assessment is computed from the application data and never stored ({@see NeedAssessment}). The
 * 10 manual project scores belong to the application form ({@see ProjectScores}), as on the desktop.
 * Reading needs `assessments.view`,
 * writing, deleting and printing `assessments.manage` (the desktop showed Save/Delete/Print to administrators and data entry only).
 * Each yes/no question opens its own details (`when`); answering No clears them on save, as the desktop emptied them.
 */
final class ChecklistService
{
    /** Member lists: key persons, visitors/team, committee (checklist_positions.type). */
    public const LOCATIONS = ['k', 't', 'c'];

    /** checklists columns. `when` = the yes/no column that opens it; `members` = which member list a reference uses. */
    public const HEADER = [
        'visits' => [
            'has_home_visit' => ['kind' => 'bool'],
            'home_visit_date' => ['kind' => 'date', 'when' => 'has_home_visit'],
            'home_visit_time' => ['kind' => 'text', 'max' => 20, 'when' => 'has_home_visit'],
            'home_visitor_1_id' => ['kind' => 'member', 'members' => 't', 'when' => 'has_home_visit', 'needed' => true],
            'home_visitor_2_id' => ['kind' => 'member', 'members' => 't', 'when' => 'has_home_visit'],
            'home_visit_note' => ['kind' => 'textarea', 'when' => 'has_home_visit'],
            'has_project_visit' => ['kind' => 'bool'],
            'project_visit_date' => ['kind' => 'date', 'when' => 'has_project_visit'],
            'project_visit_time' => ['kind' => 'text', 'max' => 20, 'when' => 'has_project_visit'],
            'project_visitor_1_id' => ['kind' => 'member', 'members' => 't', 'when' => 'has_project_visit', 'needed' => true],
            'project_visitor_2_id' => ['kind' => 'member', 'members' => 't', 'when' => 'has_project_visit'],
            'project_visit_note' => ['kind' => 'textarea', 'when' => 'has_project_visit'],
            'visits_report' => ['kind' => 'textarea'],
        ],
        'experience' => [
            'needs_professional_test' => ['kind' => 'bool'],
            'professional_test_need_note' => ['kind' => 'textarea', 'when' => 'needs_professional_test'],
            'has_professional_test' => ['kind' => 'bool'],
            'professional_test_date' => ['kind' => 'date', 'when' => 'has_professional_test'],
            // Desktop: the examiner is typed (ProTest_Note), the supervisor is picked from the team list (ProTest_User_ID).
            'professional_test_note' => ['kind' => 'text', 'max' => 255, 'when' => 'has_professional_test', 'needed' => true],
            'professional_tester_id' => ['kind' => 'member', 'members' => 't', 'when' => 'has_professional_test', 'needed' => true],
            'professional_test_result' => ['kind' => 'choice', 'options' => ['1', '0', '-1'], 'when' => 'has_professional_test'],
            'has_professional_training' => ['kind' => 'bool'],
            'professional_trainer' => ['kind' => 'text', 'max' => 255, 'when' => 'has_professional_training', 'needed' => true],
            'professional_training_place' => ['kind' => 'text', 'max' => 255, 'when' => 'has_professional_training', 'needed' => true],
            'professional_training_start' => ['kind' => 'date', 'when' => 'has_professional_training'],
            'professional_training_end' => ['kind' => 'date', 'when' => 'has_professional_training'],
            'professional_training_note' => ['kind' => 'textarea', 'when' => 'has_professional_training', 'needed' => true],
            'professional_training_result' => ['kind' => 'textarea', 'when' => 'has_professional_training'],
            'has_management_training' => ['kind' => 'bool'],
            'management_trainer' => ['kind' => 'text', 'max' => 255, 'when' => 'has_management_training', 'needed' => true],
            'management_training_place' => ['kind' => 'text', 'max' => 255, 'when' => 'has_management_training', 'needed' => true],
            'management_training_date' => ['kind' => 'date', 'when' => 'has_management_training'],
            'management_training_result' => ['kind' => 'textarea', 'when' => 'has_management_training'],
            'has_social_media_training' => ['kind' => 'bool'],
            'social_media_trainer' => ['kind' => 'text', 'max' => 255, 'when' => 'has_social_media_training', 'needed' => true],
            'social_media_training_place' => ['kind' => 'text', 'max' => 255, 'when' => 'has_social_media_training', 'needed' => true],
            'social_media_training_date' => ['kind' => 'date', 'when' => 'has_social_media_training'],
            'social_media_training_result' => ['kind' => 'textarea', 'when' => 'has_social_media_training'],
        ],
        'decision' => [
            'team_date' => ['kind' => 'date'],
            'committee_date' => ['kind' => 'date'],
            'notes' => ['kind' => 'textarea'],
            'rejection_message' => ['kind' => 'bool'],
            'rejection_message_date' => ['kind' => 'date', 'when' => 'rejection_message'],
            'rejection_message_sender_account_id' => ['kind' => 'account', 'when' => 'rejection_message', 'needed' => true],
        ],
    ];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private ApplicationService $applications, private PeopleService $people) {}

    /** @return array<string, array> every header field, flat */
    public static function fields(): array
    {
        return array_merge(...array_values(self::HEADER));
    }

    public function project(WebAccount $account, int $projectId): object
    {
        $project = $this->applications->project($account, $projectId);
        if (! $this->access->check($account, (int) $project->city_id, 'assessments.view')) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return $project;
    }

    public function canManage(WebAccount $account, object $project): bool
    {
        return $this->access->check($account, (int) $project->city_id, 'assessments.manage');
    }

    private function writable(WebAccount $account, int $projectId): object
    {
        $project = $this->project($account, $projectId);
        if (! $this->canManage($account, $project)) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return $project;
    }

    /** The project's beneficiary (the checklist's person), or null. */
    public function beneficiary(int $projectId): ?object
    {
        return DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('a.project_id', $projectId)->whereNull('a.deleted_at')
            ->orderByRaw('CASE WHEN a.role = ? THEN 0 ELSE 1 END', [ApplicationService::BENEFICIARY])->orderBy('a.id')->first(['p.*']);
    }

    /**
     * The people of the project who may each have a checklist, the beneficiary first.
     *
     * @return Collection<int, object{id: int, name: string, role: ?string, has_checklist: bool}>
     */
    public function applicants(int $projectId): Collection
    {
        $rows = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('a.project_id', $projectId)->whereNull('a.deleted_at')
            ->orderByRaw('CASE WHEN a.role = ? THEN 0 ELSE 1 END', [ApplicationService::BENEFICIARY])->orderBy('a.id')
            ->get(['p.id', 'p.first_name', 'p.father_name', 'p.last_name', 'a.role'])->unique('id')->values();
        $filled = DB::table('checklists')->whereIn('person_id', $rows->pluck('id')->all() ?: [0])->whereNull('deleted_at')->pluck('person_id')->map(fn ($id) => (int) $id)->all();

        return $rows->map(fn ($r) => (object) [
            'id' => (int) $r->id, 'name' => trim(implode(' ', array_filter([$r->first_name, $r->father_name, $r->last_name]))), 'role' => $r->role,
            'has_checklist' => in_array((int) $r->id, $filled, true),
        ]);
    }

    /** The person whose checklist is open: the chosen applicant of this project (anyone else is refused), or the beneficiary. */
    public function assessee(int $projectId, ?int $personId = null): ?object
    {
        if ($personId === null) {
            return $this->beneficiary($projectId);
        }
        abort_unless(DB::table('project_applicants')->where('project_id', $projectId)->where('person_id', $personId)->whereNull('deleted_at')->exists(), 404);

        return DB::table('people')->where('id', $personId)->first();
    }

    /** The person's checklist for this project: the one linked to the project, else the person's latest (old records had no project). */
    private function header(int $personId, int $projectId): ?object
    {
        return DB::table('checklists')->where('person_id', $personId)->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN project_id = ? THEN 0 WHEN project_id IS NULL THEN 1 ELSE 2 END', [$projectId])->orderByDesc('id')->first();
    }

    // ---------------------------------------------------------------- lists

    /**
     * Checklist members of the city for a list ('k', 't', 'c', or null for all), with their position as group.
     *
     * @return Collection<int, object{id: int, label: string, group: ?string}>
     */
    public function members(int $city, ?string $location, array $keep = []): Collection
    {
        if ($location === 't') {
            return $this->teamMembers($city, $keep);
        }
        $en = app()->getLocale() === 'en';

        return DB::table('checklist_members as m')->leftJoin('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')->where('m.city_id', $city)
            ->where(fn ($q) => $q->where('m.is_active', true)->when($keep !== [], fn ($k) => $k->orWhereIn('m.id', array_map('intval', $keep))))
            ->when($location !== null, fn ($q) => $q->where('p.type', $location))
            ->orderBy('m.sort_order')->orderBy('m.name_ar')->get(['m.id', 'm.name_ar', 'm.name_en', 'p.name_ar as position_ar', 'p.name_en as position_en'])
            ->map(fn ($m) => (object) ['id' => (int) $m->id, 'label' => $en && $m->name_en ? $m->name_en : $m->name_ar, 'group' => $en && $m->position_en ? $m->position_en : $m->position_ar]);
    }

    /**
     * The team/visitor list is the city's site accounts (owner decision, 16 Dec 2026): each account that may be a visitor in the city
     * (`visits.visitor`) or was matched to a desktop visitor has ONE entry, named as the account is named (its Arabic name on Arabic pages).
     * The stored value stays a `checklist_members` id, so older checklists and the printed papers are unchanged. Desktop visitors that no
     * account was matched to disappear from the choice (they stay on the checklists that already hold them, through `$keep`).
     *
     * @return Collection<int, object{id: int, label: string, group: ?string}>
     */
    private function teamMembers(int $city, array $keep): Collection
    {
        $this->ensureTeamMembers($city);
        $keep = array_map('intval', $keep);
        $rows = DB::table('checklist_members as m')->join('web_accounts as a', 'a.id', '=', 'm.account_id')->leftJoin('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')
            ->where('m.city_id', $city)->where('p.type', 't')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('m.is_active', true)->whereNull('a.disabled_at'))->when($keep !== [], fn ($k) => $k->orWhereIn('m.id', $keep)))
            ->orderBy('m.id')->get(['m.id', 'm.account_id', 'a.username', 'a.display_name_ar', 'p.name_ar as position_ar', 'p.name_en as position_en']);
        $en = app()->getLocale() === 'en';

        // One entry per account: the one already chosen on this checklist, else the oldest.
        return $rows->groupBy('account_id')->map(fn ($g) => $g->first(fn ($r) => in_array((int) $r->id, $keep, true)) ?? $g->first())
            ->map(fn ($r) => (object) ['id' => (int) $r->id, 'label' => AccountLabel::of($r->username, $r->display_name_ar), 'group' => $en && $r->position_en ? $r->position_en : $r->position_ar])
            ->sortBy('label')->values();
    }

    /** Gives every eligible account of the city that has no visitor entry yet one (said on the checklist page and audited). */
    private function ensureTeamMembers(int $city): void
    {
        $key = 'checklist.team_ensured.'.$city;
        if (request()->attributes->has($key)) {
            return;
        }
        request()->attributes->set($key, true);
        $missing = DB::table('web_accounts as a')->join('account_city_capabilities as c', fn ($j) => $j->on('c.account_id', '=', 'a.id')->where('c.city_id', $city)->where('c.capability', 'visits.visitor'))
            ->whereNull('a.disabled_at')
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('checklist_members as m')->whereColumn('m.account_id', 'a.id')->where('m.city_id', $city))
            ->get(['a.id', 'a.username', 'a.display_name_ar']);
        if ($missing->isEmpty()) {
            return;
        }
        $position = DB::table('checklist_positions')->where('type', 't')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->value('id');
        $next = (int) DB::table('checklist_members')->where('city_id', $city)->max('sort_order');
        $added = [];
        foreach ($missing as $a) {
            $name = trim((string) $a->display_name_ar) !== '' ? trim((string) $a->display_name_ar) : (string) $a->username;
            DB::table('checklist_members')->insert(['city_id' => $city, 'name_ar' => $name, 'checklist_position_id' => $position, 'account_id' => $a->id, 'sort_order' => ++$next,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $added[] = $name;
        }
        $this->audit->record(auth()->id(), 'checklists.team_added', 'succeeded', $city, details: [['field' => 'team', 'before' => null, 'after' => implode('، ', $added)]]);
        request()->attributes->set('checklist.team_added', array_merge(request()->attributes->get('checklist.team_added', []), $added));
    }

    /** Names of the accounts added to a visitor list during this request (to tell the user). @return list<string> */
    public function teamAdded(): array
    {
        return request()->attributes->get('checklist.team_added', []);
    }

    /** Enabled accounts holding a role in the city: who may have sent a rejection message. */
    public function senders(int $city): Collection
    {
        return DB::table('web_accounts as a')->join('account_city_roles as r', 'r.account_id', '=', 'a.id')->where('r.city_id', $city)->whereNull('r.revoked_at')->whereNull('a.disabled_at')
            ->select('a.id', 'a.username')->distinct()->orderBy('a.username')->get()->map(fn ($a) => (object) ['id' => (int) $a->id, 'label' => (string) $a->username]);
    }

    public function opinions(): Collection
    {
        return DB::table('checklist_opinions')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en'])
            ->map(fn ($o) => (object) ['id' => (int) $o->id, 'label' => app()->getLocale() === 'en' && $o->name_en ? $o->name_en : $o->name_ar]);
    }

    /** The computed need assessment of the chosen applicant (null without one); nothing is stored. */
    public function need(int $projectId, ?int $personId = null): ?array
    {
        return app(NeedAssessment::class)->compute($projectId, $this->assessee($projectId, $personId)?->id);
    }

    // ---------------------------------------------------------------- state

    /** The form state of an applicant's checklist in a project; `$audit` false for the redraw of a window whose opening was recorded. */
    public function load(WebAccount $account, int $projectId, ?int $personId = null, bool $audit = true): array
    {
        $project = $this->project($account, $projectId);
        $person = $this->assessee($projectId, $personId);
        $header = $person ? $this->header((int) $person->id, $projectId) : null;
        $values = [];
        foreach (self::fields() as $field => $spec) {
            $v = $header->{$field} ?? null;
            $values[$field] = match (true) {
                $v === null => '',
                $spec['kind'] === 'bool' => (int) $v === 1 ? '1' : ((int) $v === 0 ? '0' : ''),
                $spec['kind'] === 'date' => substr((string) $v, 0, 10),
                default => (string) $v,
            };
        }
        $members = array_fill_keys(self::LOCATIONS, []);
        if ($person) {
            foreach (DB::table('checklist_member_opinions')->where('person_id', $person->id)->whereNull('deleted_at')->orderBy('id')->get() as $row) {
                $location = in_array($row->location, self::LOCATIONS, true) ? $row->location : 't';
                $members[$location][] = [
                    'id' => (int) $row->id, 'checklist_member_id' => (string) $row->checklist_member_id, 'checklist_opinion_id' => (string) ($row->checklist_opinion_id ?? ''),
                    'notes' => (string) ($row->notes ?? ''), 'name_notes' => (string) ($row->name_notes ?? ''), 'role_notes' => (string) ($row->role_notes ?? ''),
                ];
            }
        }
        if ($header !== null && $audit) {
            $this->audit->record($account->id, 'assessments.view', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId);
        }

        return ['header' => $values, 'members' => $members, 'removed' => [], 'exists' => $header !== null, 'person_id' => $person ? (int) $person->id : null];
    }

    // ---------------------------------------------------------------- saving

    public function save(WebAccount $account, int $projectId, array $state): void
    {
        $project = $this->writable($account, $projectId);
        $city = (int) $project->city_id;
        $chosen = isset($state['person_id']) ? (int) $state['person_id'] : null;
        $person = $this->assessee($projectId, $chosen) ?? throw ValidationException::withMessages(['header' => __('checklists.errors.no_beneficiary')]);
        $current = $this->header((int) $person->id, $projectId);
        $errors = [];
        $header = $this->validateHeader($state['header'] ?? [], $city, (array) ($current ?? []), $errors);
        $rows = $this->validateMembers($state['members'] ?? [], $city, (int) $person->id, $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(function () use ($account, $project, $city, $person, $current, $header, $rows, $state) {
            $now = now();
            // v1.3 change details: header fields and member rows per list.
            $details = AccountAuditTrail::changes((array) ($current ?? []), $header) ?? [];
            $memberCounts = [];
            if ($current === null) {
                DB::table('checklists')->insert($header + ['city_id' => $city, 'person_id' => $person->id, 'project_id' => $project->id, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('checklists')->where('id', $current->id)->update($header + ['project_id' => $current->project_id ?? $project->id, 'updated_at' => $now]);
            }
            foreach ($rows as $row) {
                $id = $row['id'];
                unset($row['id']);
                $memberCounts[$row['location']] ??= [0, 0, 0];
                if ($id === null) {
                    DB::table('checklist_member_opinions')->insert($row + ['city_id' => $city, 'person_id' => $person->id, 'recorded_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                    $memberCounts[$row['location']][0]++;
                } else {
                    $old = DB::table('checklist_member_opinions')->where('id', $id)->first();
                    if (AccountAuditTrail::changes($old, $row) !== null) {
                        $memberCounts[$row['location']][1]++;
                    }
                    DB::table('checklist_member_opinions')->where('id', $id)->update($row + ['updated_at' => $now]);
                }
            }
            $removed = array_map('intval', $state['removed'] ?? []);
            if ($removed !== []) {
                foreach (DB::table('checklist_member_opinions')->whereIn('id', $removed)->where('person_id', $person->id)->whereNull('deleted_at')->pluck('location') as $location) {
                    $memberCounts[$location] ??= [0, 0, 0];
                    $memberCounts[$location][2]++;
                }
                DB::table('checklist_member_opinions')->whereIn('id', $removed)->where('person_id', $person->id)->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_at' => $now]);
            }
            foreach ($memberCounts as $location => $c) {
                if ($c !== [0, 0, 0]) {
                    $details[] = ['field' => 'members.'.$location, 'before' => null, 'after' => '+'.$c[0].' ~'.$c[1].' -'.$c[2]];
                }
            }
            $this->audit->record($account->id, 'assessments.saved', 'succeeded', $city, subjectType: 'application_entity', subjectId: (int) $project->id,
                details: $details === [] ? null : $details);
        });
    }

    /** Deletes the applicant's checklist and its member opinions (the desktop Delete button); the project's scores stay with the application. */
    public function delete(WebAccount $account, int $projectId, ?int $personId = null): void
    {
        $project = $this->writable($account, $projectId);
        $person = $this->assessee($projectId, $personId);
        DB::transaction(function () use ($account, $project, $person, $projectId) {
            $now = now();
            if ($person) {
                $header = $this->header((int) $person->id, $projectId);
                if ($header) {
                    DB::table('checklists')->where('id', $header->id)->update(['deleted_at' => $now, 'updated_at' => $now]);
                }
                DB::table('checklist_member_opinions')->where('person_id', $person->id)->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_at' => $now]);
            }
            $this->audit->record($account->id, 'assessments.saved', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: (int) $project->id,
                details: [['field' => 'checklist', 'before' => 'Checklist', 'after' => null]]);
        });
    }

    private function validateHeader(array $input, int $city, array $current, array &$errors): array
    {
        $fields = self::fields();
        $plain = [];
        foreach ($fields as $field => $spec) {
            $plain[$field] = match ($spec['kind']) {
                'member' => ['kind' => 'lookup', 'table' => 'checklist_members', 'city' => true] + array_intersect_key($spec, ['when' => 1]),
                'account' => ['kind' => 'int', 'min' => 1, 'max' => PHP_INT_MAX] + array_intersect_key($spec, ['when' => 1]),
                default => array_diff_key($spec, ['needed' => 1, 'members' => 1]),
            };
        }
        try {
            $values = $this->people->validate($plain, $input, $city, $current, 'header.');
        } catch (ValidationException $e) {
            $errors += $e->errors();

            return [];
        }
        foreach ($fields as $field => $spec) {
            // A member must belong to its list (visitors are the team list).
            if ($spec['kind'] === 'member' && $values[$field] !== null && ($spec['members'] ?? null) !== null
                && $values[$field] !== (int) ($current[$field] ?? 0) && ! $this->members($city, $spec['members'])->contains('id', $values[$field])) {
                $errors['header.'.$field] = [__('people.errors.choice')];
            }
            if ($spec['kind'] === 'account' && $values[$field] !== null && $values[$field] !== (int) ($current[$field] ?? 0) && ! $this->senders($city)->contains('id', $values[$field])) {
                $errors['header.'.$field] = [__('people.errors.choice')];
            }
            // The details a "Yes" needs (desktop check_data). A stored "Yes" that never had the detail stays savable (desktop records
            // hold such gaps; owner decision, 26 Nov 2026): it is asked for when the visit, test or message is newly recorded.
            $oldGap = ($spec['needed'] ?? false) && (int) ($current[$spec['when']] ?? 0) === 1 && (string) ($current[$field] ?? '') === '';
            if (($spec['needed'] ?? false) && ! $oldGap && ($values[$spec['when']] ?? null) === true && ($values[$field] === null || $values[$field] === '')) {
                $errors['header.'.$field] = [__('checklists.errors.needed')];
            }
        }
        $values['rejection_message'] = $values['rejection_message'] === null ? null : (int) $values['rejection_message'];

        return $values;
    }

    /** @return list<array<string, mixed>> */
    private function validateMembers(array $lists, int $city, int $personId, array &$errors): array
    {
        $rows = [];
        $opinions = $this->opinions()->pluck('id')->all();
        foreach (self::LOCATIONS as $location) {
            $allowed = $this->members($city, $location, array_column($lists[$location] ?? [], 'checklist_member_id'))->pluck('id')->all();
            foreach (array_values($lists[$location] ?? []) as $i => $row) {
                $key = "members.$location.$i.";
                $member = (int) ($row['checklist_member_id'] ?? 0);
                if ($member === 0 && trim(implode('', array_map('strval', array_diff_key($row, ['id' => 0])))) === '') {
                    continue; // an untouched empty row
                }
                // A stored row keeps its member even when that person now belongs to another list (the desktop allowed it).
                $unchanged = ($row['id'] ?? null) && $member !== 0 && DB::table('checklist_member_opinions')->where('id', (int) $row['id'])->where('person_id', $personId)
                    ->where('location', $location)->where('checklist_member_id', $member)->whereNull('deleted_at')->exists();
                if (! $unchanged && ! in_array($member, $allowed, true)) {
                    $errors[$key.'checklist_member_id'] = [__('people.errors.choice')];
                }
                $opinion = ($row['checklist_opinion_id'] ?? '') === '' ? null : (int) $row['checklist_opinion_id'];
                if ($location !== 'k' && $opinion !== null && ! in_array($opinion, $opinions, true)) {
                    $errors[$key.'checklist_opinion_id'] = [__('people.errors.choice')];
                }
                $id = ($row['id'] ?? null) ? (int) $row['id'] : null;
                if ($id !== null && ! DB::table('checklist_member_opinions')->where('id', $id)->where('person_id', $personId)->whereNull('deleted_at')->exists()) {
                    abort(404);
                }
                $text = fn (string $f, int $max) => mb_substr(trim((string) ($row[$f] ?? '')), 0, $max) ?: null;
                $rows[] = [
                    'id' => $id, 'location' => $location, 'checklist_member_id' => $member, 'checklist_opinion_id' => $location === 'k' ? null : $opinion,
                    'notes' => $text('notes', 65535), 'name_notes' => $location === 'k' ? $text('name_notes', 255) : null, 'role_notes' => $location === 'k' ? $text('role_notes', 255) : null,
                ];
            }
        }

        return $rows;
    }

    /** Everything the printable checklist needs (cl.docx layout). */
    public function printable(WebAccount $account, int $projectId, ?int $personId = null): array
    {
        $project = $this->writable($account, $projectId);
        $state = $this->load($account, $projectId, $personId);
        $city = DB::table('cities')->where('id', $project->city_id)->first();
        $names = DB::table('checklist_members as m')->leftJoin('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')->where('m.city_id', $project->city_id)
            ->get(['m.id', 'm.name_ar', 'p.name_ar as position'])->keyBy('id');
        $this->audit->record($account->id, 'assessments.printed', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId);

        return [
            'project' => $project, 'city' => $city, 'person' => $this->assessee($projectId, $personId), 'state' => $state, 'names' => $names,
            'opinions' => $this->opinions()->keyBy('id'), 'need' => $this->need($projectId, $personId),
            'strength' => app(StrengthService::class)->result($projectId),
            'decision' => DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.project_id', $projectId)
                ->where('h.is_current', true)->whereNull('h.deleted_at')->first(['s.name_ar', 's.name_en', 'h.changed_on']),
        ];
    }
}
