<?php

declare(strict_types=1);

namespace App\Services\FollowUp;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Website\WebsiteProgress;
use App\Support\AccountLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The follow-up path of a project (X13.1, owner decisions of 14 Dec 2026; plan docs/planning/x13-follow-up-and-agenda/plan.md).
 *
 * The record that proves a step (a checklist date, a price quote, a signed contract, an attachment of the right kind…) is read every
 * time, so a step follows the data without hooks in the other modules. A step is done when its record is complete and a person
 * answered "yes, it is done" (owner, 23 Dec 2026): until then it is open, waiting for the answer. The answer is stored in
 * `project_follow_steps` with the source `auto` and holds as long as any record exists. Stored too: the tick of a step without a
 * record of its own (`manual`), "not needed", and the ticks carried over from the old task board (`seeded`). The steps of AUTOMATIC
 * ask no question. The order of the list is the order of the work; the next step is the first step that applies and is neither done
 * nor marked not needed.
 */
final class FollowPath
{
    /** States after which the steps of the accepted and financed phases apply. */
    public const ACCEPTED_STATES = [LifecycleService::ACCEPTED, LifecycleService::FINANCED, LifecycleService::FINISHED, LifecycleService::CLOSED, LifecycleService::CANCELED];

    /** States that stop the path after the study. */
    public const STOPPED_STATES = [LifecycleService::REJECTED, LifecycleService::WITHDREW];

    /** States whose projects leave "my files". */
    public const FINAL_STATES = [LifecycleService::FINISHED, LifecycleService::CLOSED, LifecycleService::CANCELED, LifecycleService::WITHDREW];

    /** Proofs that are set elsewhere: never ticked on the path. */
    public const SET_ELSEWHERE = ['responsible', 'decision'];

    /** The key person of the checklist lists whose opinion is the church's («رأي الطائفة»). */
    public const CHURCH_MEMBER = 'الطائفة';

    /** Proofs that make a step done by themselves, with no question: the volunteer, the decision and what the website says. */
    public const AUTOMATIC = ['responsible', 'decision', 'website_english', 'website_published'];

    /** The checklist fields that prove a step: the date without which there is no record, and what a complete record needs beside it. */
    private const CHECKLIST = [
        'checklist_shop_visit' => ['project_visit_date', ['visitor' => 'project_visitor_1_id']],
        'checklist_home_visit' => ['home_visit_date', ['visitor' => 'home_visitor_1_id']],
        'skills_test' => ['professional_test_date', ['examiner' => 'professional_test_note', 'tester' => 'professional_tester_id']],
        'team_meeting' => ['team_date', []],
        'checklist_committee' => ['committee_date', []],
        'notified' => ['rejection_message_date', ['sender' => 'rejection_message_sender_account_id']],
        'checklist_management_training' => ['management_training_date', ['trainer' => 'management_trainer', 'place' => 'management_training_place']],
    ];

    private ?Collection $steps = null;

    public function __construct(private AccountAccess $access, private AccessRoles $roles, private AccountAuditTrail $audit, private LifecycleService $lifecycle) {}

    /** The active steps in order. */
    public function steps(): Collection
    {
        return $this->steps ??= DB::table('follow_steps')->where('is_active', true)->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name_ar', 'name_en', 'phase', 'applies_to', 'applies_when', 'role', 'proof', 'task_definition_id']);
    }

    public function canView(WebAccount $account, int $city): bool
    {
        return $this->access->check($account, $city, 'tasks.view');
    }

    // ---------------------------------------------------------------- reading many projects at once

    /**
     * The path of each project: its steps with `applies` (yes / later / no) and `status` (done / open / not_needed), and its next step.
     * `record` is none / partial / complete (null for a step without a record of its own), `missing` what a partial record lacks, `ask`
     * whether the step only waits for the answer to "is it done?", and `hint` that state in words.
     *
     * @param  Collection<int, object>  $projects  rows with id, city_id, project_subtype_id, responsible_account_id
     * @return array<int, array{state: ?string, state_ar: ?string, changed_on: ?string, steps: list<array<string, mixed>>, next: ?array<string, mixed>, done: int, total: int, last_on: ?string}>
     */
    public function paths(Collection $projects): array
    {
        $ids = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }
        $states = $this->states($ids);
        $kinds = $this->kinds($projects);
        $records = $this->records($ids, $projects, $states);
        $rows = DB::table('project_follow_steps')->whereIn('project_id', $ids)->whereNull('deleted_at')
            ->get(['project_id', 'follow_step_id', 'status', 'done_on', 'done_by_account_id', 'source', 'note'])
            ->groupBy('project_id')->map(fn ($r) => $r->keyBy('follow_step_id'));
        $en = app()->getLocale() === 'en';

        $visitCount = $this->visitCounts($projects);
        $out = [];
        foreach ($projects as $project) {
            $id = (int) $project->id;
            $state = $states[$id] ?? null;
            $steps = [];
            $next = null;
            $done = 0;
            $total = 0;
            foreach ($this->steps() as $step) {
                $applies = $this->applies($step, $state?->name_en, $kinds[$id] ?? null);
                // A visit step beyond the number of visits the project's type gets is not part of its path (VisitPlan, the desktop's notice rules).
                if ($applies !== 'no' && preg_match('/^me_visit_(\d)$/', (string) $step->proof, $m) && (int) $m[1] > ($visitCount[$id] ?? 99)) {
                    $applies = 'no';
                }
                $row = $rows[$id][$step->id] ?? null;
                $missing = $step->proof === 'manual' ? null : ($records[$step->proof][$id] ?? null);
                $proved = $missing === [];
                // What decides: "not needed", a tick, or a "yes" whose record is still there. A stored "not done" decides nothing.
                if ($row !== null && ($row->status === 'open' || ($row->status === 'done' && $row->source === 'auto' && $missing === null))) {
                    $row = null;
                }
                [$status, $source] = match (true) {
                    $row !== null => [$row->status, $row->source],
                    $proved && in_array($step->proof, self::AUTOMATIC, true) => ['done', 'auto'],
                    default => ['open', null],
                };
                $ask = $proved && $status === 'open' && $applies === 'yes';
                $labels = $applies === 'yes' ? self::missingLabels($missing ?? []) : [];
                $item = ['id' => (int) $step->id, 'name' => $en && $step->name_en ? $step->name_en : $step->name_ar, 'name_ar' => $step->name_ar,
                    'phase' => $step->phase, 'role' => $step->role, 'proof' => $step->proof, 'applies' => $applies, 'status' => $status, 'source' => $source,
                    'proved' => $proved, 'record' => $step->proof === 'manual' ? null : ($missing === null ? 'none' : ($proved ? 'complete' : 'partial')), 'missing' => $labels, 'ask' => $ask,
                    'hint' => match (true) {
                        $ask => __('follow.awaiting'),
                        $status === 'open' && $labels !== [] => __('follow.partial', ['missing' => self::sentence($labels)]),
                        default => null,
                    }, 'done_on' => $row?->done_on, 'note' => $row?->note];
                if ($applies === 'yes') {
                    $total++;
                    if ($status !== 'open') {
                        $done++;
                    } elseif ($next === null) {
                        $next = $item;
                    }
                }
                $steps[] = $item;
            }
            $out[$id] = ['state' => $state?->name_en, 'state_ar' => $state?->name_ar, 'changed_on' => $state?->changed_on, 'steps' => $steps, 'next' => $next, 'done' => $done, 'total' => $total,
                // The day of the last step done, for since().
                'last_on' => isset($rows[$id]) ? $rows[$id]->max('done_on') : null];
        }

        return $out;
    }

    /**
     * The path of one project, read once per request: the project page asks for it from the next-step box and from the path card
     * (AccountAccess::forget() drops it when a record that proves a step is written).
     *
     * @return array{state: ?string, state_ar: ?string, changed_on: ?string, steps: list<array<string, mixed>>, next: ?array<string, mixed>, done: int, total: int}
     */
    public function pathFor(object $project): array
    {
        $memo = request()->attributes->get(AccountAccess::FOLLOW_MEMO, []);
        $id = (int) $project->id;
        if (! isset($memo[$id])) {
            $memo[$id] = $this->paths(collect([$project]))[$id];
            request()->attributes->set(AccountAccess::FOLLOW_MEMO, $memo);
        }

        return $memo[$id];
    }

    /** Whether a step applies to a project now: yes, later (after a decision still to come) or no. */
    public function applies(object $step, ?string $state, ?string $kind): string
    {
        if ($step->applies_to !== 'all' && $kind !== null && $kind !== $step->applies_to) {
            return 'no';
        }

        return match ($step->applies_when) {
            'always' => 'yes',
            'accepted' => in_array($state, self::ACCEPTED_STATES, true) ? 'yes' : (in_array($state, self::STOPPED_STATES, true) ? 'no' : 'later'),
            'rejected' => $state === LifecycleService::REJECTED ? 'yes' : 'no',
            'delayed' => $state === LifecycleService::DELAYED ? 'yes' : 'no',
            default => 'no',
        };
    }

    /** @param list<int> $ids @return array<int, object> current state (name_en, name_ar, changed_on) per project */
    private function states(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 900) as $chunk) {
            $rows = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
                ->whereIn('h.project_id', $chunk)->whereNull('h.deleted_at')
                ->orderByDesc('h.is_current')->orderByDesc('h.changed_on')->orderByDesc('h.id')
                ->get(['h.project_id', 's.name_en', 's.name_ar', 'h.changed_on']);
            foreach ($rows as $row) {
                $out[(int) $row->project_id] ??= $row;
            }
        }

        return $out;
    }

    /** "new" or "expansion" from the project subtype (Development/Expand), or null when the subtype does not say. */
    /**
     * How many M&E visits each project gets: the rules of the desktop's visit notices (ProjectNotices::generateVisitSchedule) — standard M1, M2, M3 and
     * MFinal (4); agricultural M1–M5; solar M1, M2; a rehabilitation grant none (its only visit is the closing one).
     *
     * @return array<int, int>
     */
    private function visitCounts(Collection $projects): array
    {
        $rows = DB::table('projects as p')->leftJoin('project_types as t', 't.id', '=', 'p.project_type_id')->leftJoin('fund_types as f', 'f.id', '=', 'p.fund_type_id')
            ->whereIn('p.id', $projects->pluck('id')->all())->get(['p.id', 't.name_ar as type', 'f.name_ar as fund']);
        $out = [];
        foreach ($rows as $r) {
            $type = (string) $r->type;
            $out[(int) $r->id] = match (true) {
                str_contains($type, 'زراع') => 5,
                str_contains($type, 'طاقة شمسية') => 2,
                str_contains($type, 'ترميم') && str_contains((string) $r->fund, 'منحة') => 0,
                default => 4,
            };
        }

        return $out;
    }

    private function kinds(Collection $projects): array
    {
        $ids = $projects->pluck('project_subtype_id')->filter()->unique()->all();
        $subtypes = $ids === [] ? collect() : DB::table('project_subtypes')->whereIn('id', $ids)->pluck('name_en', 'id');
        $out = [];
        foreach ($projects as $p) {
            $name = (string) ($subtypes[$p->project_subtype_id ?? 0] ?? '');
            $out[(int) $p->id] = match (true) {
                str_contains($name, 'Expand') => 'expansion',
                str_contains($name, 'New') => 'new',
                default => null,
            };
        }

        return $out;
    }

    /**
     * Which projects have the complete record that proves each step (the table approved by the owner on 23 Dec 2026, see records()).
     *
     * @param  list<int>  $ids
     * @param  array<int, object>|null  $states  the states paths() has already read, so they are not asked twice (page query budget)
     * @return array<string, array<int, true>>
     */
    public function proofs(array $ids, ?Collection $projects = null, ?array $states = null): array
    {
        return array_filter(array_map(fn (array $byProject) => array_map(fn () => true, array_filter($byProject, fn (array $missing) => $missing === [])),
            $this->records($ids, $projects, $states)));
    }

    /**
     * The record behind each step and what it still misses: an empty list is a complete record, no key is no record at all. This is the
     * only place that says when a record exists (the presence rule of the path until 23 Dec 2026, which follow:keep-done carries over)
     * and when it is complete. Of several records of one step the most complete one counts; a date in the future is not complete.
     *
     * @param  list<int>  $ids
     * @param  array<int, object>|null  $states
     * @return array<string, array<int, list<string>>> proof => project => keys of `follow.missing`
     */
    public function records(array $ids, ?Collection $projects = null, ?array $states = null): array
    {
        $out = [];
        $today = now()->toDateString();
        /** @param array<string, bool> $parts what the record needs => whether it is there */
        $offer = function (string $proof, int|string $project, array $parts = [], string|false|null $date = false) use (&$out, $today) {
            $missing = array_keys(array_filter($parts, fn ($there) => ! $there));
            if ($date === null) {
                array_unshift($missing, 'date');
            } elseif ($date !== false && substr($date, 0, 10) > $today) {
                array_unshift($missing, 'past_date');
            }
            $known = $out[$proof][(int) $project] ?? null;
            if ($known === null || count($missing) < count($known)) {
                $out[$proof][(int) $project] = $missing;
            }
        };
        $mark = function (string $proof, iterable $projectIds) use ($offer) {
            foreach ($projectIds as $id) {
                $offer($proof, $id);
            }
        };
        $filled = fn ($value) => trim((string) $value) !== '';
        foreach (array_chunk($ids, 900) as $chunk) {
            $projectRows = $projects?->whereIn('id', $chunk) ?? DB::table('projects')->whereIn('id', $chunk)->get(['id', 'responsible_account_id']);
            $mark('responsible', $projectRows->filter(fn ($p) => $p->responsible_account_id !== null)->pluck('id'));

            $columns = array_merge(...array_map(fn ($c) => [$c[0], ...array_values($c[1])], array_values(self::CHECKLIST)));
            foreach (DB::table('checklists')->whereIn('project_id', $chunk)->whereNull('deleted_at')->get(['project_id', ...$columns]) as $c) {
                foreach (self::CHECKLIST as $proof => [$date, $parts]) {
                    $c->{$date} !== null && $offer($proof, $c->project_id, array_map(fn ($column) => $filled($c->{$column}), $parts), (string) $c->{$date});
                }
            }

            // One query for the records with a table of their own (the project page has a query budget): their date and up to two parts they need.
            $has = fn (string $column) => "CASE WHEN TRIM(COALESCE({$column}, '')) <> '' THEN 1 ELSE 0 END";
            $rows = fn (string $proof, string $table, string $date, string $a = '1', string $b = '1') => DB::table($table)->whereIn('project_id', $chunk)->whereNull($table.'.deleted_at')
                ->selectRaw("? as proof, project_id, {$date} as record_date, {$a} as part_a, {$b} as part_b", [$proof]);
            $priced = 'CASE WHEN EXISTS (SELECT 1 FROM price_quote_items i WHERE i.price_quote_id = price_quotes.id AND i.deleted_at IS NULL AND i.unit_price > 0) THEN 1 ELSE 0 END';
            $union = $rows('skills_test', 'skills_tests', 'tested_on', $has('tradesperson_name'), $has('volunteer_name'))
                ->unionAll($rows('price_quote', 'price_quotes', 'quoted_on', $has('supplier_name'), $priced))
                ->unionAll($rows('disbursement', 'disbursement_requests', 'requested_on', $has('request_number')))
                ->unionAll($rows('equipment_receipt', 'equipment_receipts', 'received_on'))
                ->unionAll($rows('contract', 'partnership_contracts', 'signed_on')->whereNotNull('signed_on'))
                ->unionAll($rows('visit_opening', 'visits', 'visit_date')->where('kind', 'like', '%-op'))
                ->unionAll($rows('website_story', 'website_stories', 'NULL')->where('status', 'sent'));
            $records = $union->get();

            $files = DB::table('attachments as a')->join('attachment_types as t', 't.id', '=', 'a.attachment_type_id')
                ->whereIn('a.project_id', $chunk)->whereNull('a.deleted_at')->distinct()->get(['a.project_id', 't.category', 't.name_en'])->groupBy('project_id');
            foreach ($files as $id => $list) {
                $papers = $list->pluck('name_en')->all();
                $list->contains('category', 'أوراق قانونية - Legal') && $offer('attachment_legal', $id, ['trust_deed' => in_array('Trust Deed', $papers, true), 'contracts' => in_array('Contracts and Approvals', $papers, true)]);
                $list->contains('category', 'أوراق مالية - Financial') && $offer('attachment_financial', $id, ['invoice' => in_array('Invoice', $papers, true)]);
                in_array('Detention', $papers, true) && $offer('attachment_hold', $id);
            }
            foreach ($records as $r) {
                $parts = match ($r->proof) {
                    'skills_test' => ['examiner' => (bool) $r->part_a, 'tester' => (bool) $r->part_b],
                    'price_quote' => ['supplier' => (bool) $r->part_a, 'priced_item' => (bool) $r->part_b],
                    'disbursement' => ['request_number' => (bool) $r->part_a],
                    'equipment_receipt' => ['delivery_protocol' => ($files[$r->project_id] ?? collect())->contains('name_en', 'Delivery Protocol')],
                    default => [],
                };
                // The saved visit form is the record of a visit: its date is not asked for, but it may not be in the future.
                $date = $r->proof === 'website_story' || ($r->proof === 'visit_opening' && $r->record_date === null) ? false : $r->record_date;
                $offer($r->proof, $r->project_id, $parts, $date);
            }

            // The key people's opinions of the checklist (per applicant): the member named «الطائفة» is the church's opinion (X13, 15 Dec 2026);
            // the others are positions, so the person is named beside the opinion.
            $opinions = DB::table('checklist_member_opinions as o')->join('checklist_members as m', 'm.id', '=', 'o.checklist_member_id')
                ->join('project_applicants as a', fn ($j) => $j->on('a.person_id', '=', 'o.person_id')->whereNull('a.deleted_at'))
                ->whereIn('a.project_id', $chunk)->whereNull('o.deleted_at')->where('o.location', 'k')->distinct()
                ->selectRaw("a.project_id, m.name_ar, {$has('o.notes')} as has_text, {$has('o.name_notes')} as has_name")->get();
            foreach ($opinions as $o) {
                $o->name_ar === self::CHURCH_MEMBER ? $offer('church_opinion', $o->project_id, ['text' => (bool) $o->has_text])
                    : $offer('key_people', $o->project_id, ['name' => (bool) $o->has_name, 'text' => (bool) $o->has_text]);
            }
            $mark('checklist_print', DB::table('account_audit_events')->where('event_type', 'assessments.printed')->where('subject_type', 'application_entity')
                ->whereIn('subject_id', $chunk)->distinct()->pluck('subject_id'));
            // The M&E visits are steps of their own: M1, M2, M3 … by the visit number the record carries (owner, 17 Dec 2026).
            foreach (DB::table('me_visits')->whereIn('project_id', $chunk)->whereNull('deleted_at')->distinct()->get(['project_id', 'visit_number', 'visit_date']) as $v) {
                $offer('me_visit_'.$v->visit_number, $v->project_id, [], $v->visit_date ?? false);
            }

            $decided = [...self::ACCEPTED_STATES, ...self::STOPPED_STATES, LifecycleService::DELAYED];
            $mark('decision', collect($states === null ? $this->states($chunk) : array_intersect_key($states, array_flip($chunk)))->filter(fn ($s) => in_array($s->name_en, $decided, true))->keys());
        }

        // The English story and the publication are read from the website (owner, 23 Dec 2026); a website that does not answer proves nothing.
        if ($this->steps()->contains(fn ($s) => in_array($s->proof, ['website_english', 'website_published'], true))) {
            $stages = app(WebsiteProgress::class)->forProjects($ids) ?? [];
            $mark('website_english', array_keys(array_filter($stages, fn ($s) => in_array($s, WebsiteProgress::ENGLISH, true))));
            $mark('website_published', array_keys($stages, 'published', true));
        }

        return $out;
    }

    /** @param list<string> $missing @return list<string> the names of the missing parts */
    public static function missingLabels(array $missing): array
    {
        return array_map(fn (string $key) => __('follow.missing.'.$key), $missing);
    }

    /** The missing parts as they are written in a sentence. @param list<string> $labels */
    public static function sentence(array $labels): string
    {
        return implode(app()->getLocale() === 'ar' ? '، ' : ', ', $labels);
    }

    // ---------------------------------------------------------------- one project (the project page)

    /** Read model of the path card, or null when the account may not see it. */
    public function card(WebAccount $account, int $projectId): ?array
    {
        $project = $this->lifecycle->project($account, $projectId);
        $city = (int) $project->city_id;
        if (! $this->canView($account, $city)) {
            return null;
        }
        $path = $this->pathFor($project);
        foreach ($path['steps'] as &$step) {
            $step['can'] = $step['applies'] === 'yes' && $this->canTick($account, $project, (object) $step);
        }
        unset($step);
        $canAssign = $this->canAssign($account, $city);
        $candidates = $canAssign ? $this->candidates($city) : collect();
        $id = $project->responsible_account_id === null ? null : (int) $project->responsible_account_id;
        // The name usually comes from the list already loaded (the project page has a query budget).
        $responsible = $id === null ? null : ($candidates->firstWhere('id', $id)->name ?? AccountLabel::map([$id])->first());

        return $path + ['responsible' => $responsible, 'responsible_id' => $id, 'canAssign' => $canAssign, 'candidates' => $candidates];
    }

    /** Who may tick a step: the responsible volunteer, a holder of the step's role, or whoever may tick every task in the city; all need `tasks.manage`. */
    public function canTick(WebAccount $account, object $project, object $step): bool
    {
        $city = (int) $project->city_id;
        if (in_array($step->proof, self::SET_ELSEWHERE, true)) {
            return false;
        }
        if ($this->access->check($account, $city, 'tasks.manage_all')) {
            return true;
        }
        if (! $this->access->check($account, $city, 'tasks.manage')) {
            return false;
        }

        return (int) ($project->responsible_account_id ?? 0) === (int) $account->id || $step->role === null || in_array($step->role, $this->roles->roles($account, $city), true);
    }

    /**
     * The steps of a project that only wait for "is it done?" and that the account may answer. Nothing is read for an account that may tick
     * nothing in the city.
     *
     * @return list<array<string, mixed>>
     */
    public function waiting(WebAccount $account, int $projectId, int $city): array
    {
        if (! $this->canView($account, $city) || ! $this->access->check($account, $city, 'applications.view')
            || (! $this->access->check($account, $city, 'tasks.manage_all') && ! $this->access->check($account, $city, 'tasks.manage'))) {
            return [];
        }
        $project = $this->lifecycle->project($account, $projectId);

        return array_values(array_filter($this->pathFor($project)['steps'], fn ($s) => $s['ask'] && $this->canTick($account, $project, (object) $s)));
    }

    public function canAssign(WebAccount $account, int $city): bool
    {
        return $this->access->check($account, $city, 'lifecycle.manage');
    }

    /** Accounts that may be made responsible in the city: an active role other than guest, not disabled. */
    public function candidates(int $city): Collection
    {
        // Kept for the rest of this request only: the project page asks for it from two cards (page query budget).
        $key = 'follow_path.candidates.'.$city;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $this->readCandidates($city));
        }

        return request()->attributes->get($key);
    }

    private function readCandidates(int $city): Collection
    {
        return DB::table('web_accounts as a')->join('account_city_roles as r', 'r.account_id', '=', 'a.id')
            ->where('r.city_id', $city)->whereNull('r.revoked_at')->where('r.role', '<>', 'guest')->whereNull('a.disabled_at')
            ->distinct()->orderBy('a.username')->get(['a.id', 'a.username', 'a.display_name_ar'])->each(fn ($c) => $c->name = AccountLabel::of($c->username, $c->display_name_ar));
    }

    /**
     * Sets a step done, open or not needed. Done needs the complete record that proves the step and is the answer "yes, it is done"
     * (source `auto`); a step without a record of its own is ticked by hand. Open takes the answer, the tick or "not needed" back.
     */
    public function set(WebAccount $account, int $projectId, int $stepId, string $status, ?string $note = null): void
    {
        abort_unless(in_array($status, ['done', 'open', 'not_needed'], true), 422);
        $project = $this->lifecycle->project($account, $projectId);
        $city = (int) $project->city_id;
        $step = $this->steps()->firstWhere('id', $stepId);
        abort_if($step === null, 404);
        if (! $this->canView($account, $city) || ! $this->canTick($account, $project, $step)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        $before = $this->paths(collect([$project]))[$projectId]['steps'];
        $current = collect($before)->firstWhere('id', $stepId);
        $was = $current['status'] ?? 'open';
        if ($status === 'done' && $step->proof !== 'manual' && ! ($current['proved'] ?? false)) {
            throw ValidationException::withMessages(['step' => __(($current['missing'] ?? []) === [] ? 'follow.errors.no_record' : 'follow.errors.partial',
                ['step' => app()->getLocale() === 'en' && $step->name_en ? $step->name_en : $step->name_ar, 'missing' => self::sentence($current['missing'] ?? [])])]);
        }
        $now = now();
        // A step with a record keeps no "not done": the answer is removed (its row waits, deleted, for the next one) and the step waits again.
        $recorded = $step->proof !== 'manual';
        $values = ['city_id' => $city, 'status' => $status, 'done_on' => $status === 'open' ? null : $now->toDateString(),
            'done_by_account_id' => $account->id, 'source' => $recorded && $status === 'done' ? 'auto' : 'manual', 'note' => $note === null ? null : mb_substr(trim($note), 0, 1000),
            'deleted_at' => $recorded && $status === 'open' ? $now : null, 'updated_at' => $now];
        $key = ['project_id' => $projectId, 'follow_step_id' => $stepId];
        if (DB::table('project_follow_steps')->where($key)->exists()) {
            DB::table('project_follow_steps')->where($key)->update($values);
        } elseif ($values['deleted_at'] === null) {
            DB::table('project_follow_steps')->insert($key + $values + ['created_at' => $now]);
        }
        $label = fn (string $s) => $step->name_ar.' — '.__('follow.status.'.$s, [], 'ar');
        $this->audit->record($account->id, 'follow.step_set', 'succeeded', $city, subjectType: 'application_entity', subjectId: $projectId,
            details: [['field' => 'follow_step', 'before' => $label($was), 'after' => $label($status)]]);
        MySteps::forget((int) $account->id);
    }

    /**
     * Puts a step back as it was before set() (X17.3.6: the undo of an action). Without an earlier answer the step waits again.
     *
     * @param  ?array<string, mixed>  $was  its row before, or null when it had none
     */
    public function putBack(WebAccount $account, int $projectId, int $stepId, ?array $was): void
    {
        if ($was === null) {
            $this->set($account, $projectId, $stepId, 'open');

            return;
        }
        $project = $this->lifecycle->project($account, $projectId);
        $city = (int) $project->city_id;
        $step = $this->steps()->firstWhere('id', $stepId) ?? abort(404);
        if (! $this->canView($account, $city) || ! $this->canTick($account, $project, $step)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        DB::table('project_follow_steps')->where('project_id', $projectId)->where('follow_step_id', $stepId)
            ->update(array_intersect_key($was, array_flip(['status', 'done_on', 'done_by_account_id', 'source', 'note', 'deleted_at'])) + ['updated_at' => now()]);
        $label = fn (string $s) => $step->name_ar.' — '.__('follow.status.'.$s, [], 'ar');
        $this->audit->record($account->id, 'follow.step_set', 'succeeded', $city, subjectType: 'application_entity', subjectId: $projectId,
            details: [['field' => 'follow_step', 'before' => $label('done'), 'after' => $label($was['deleted_at'] === null ? (string) $was['status'] : 'open')]]);
        MySteps::forget((int) $account->id);
    }

    /** Names the responsible volunteer (or clears it). */
    public function assign(WebAccount $account, int $projectId, ?int $accountId): void
    {
        $project = $this->lifecycle->project($account, $projectId);
        $city = (int) $project->city_id;
        if (! $this->canAssign($account, $city)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        $this->write($account, $project, $accountId);
    }

    /** Writes the responsible volunteer; the caller authorized the change (the state change to Under Review does it inside its lock). */
    public function write(WebAccount $account, object $project, ?int $accountId): void
    {
        $city = (int) $project->city_id;
        if ($accountId !== null && ! $this->candidates($city)->contains('id', $accountId)) {
            throw ValidationException::withMessages(['responsible_id' => __('follow.errors.responsible')]);
        }
        $before = $project->responsible_account_id === null ? null : (int) $project->responsible_account_id;
        if ($before === $accountId) {
            return;
        }
        DB::table('projects')->where('id', $project->id)->update(['responsible_account_id' => $accountId, 'updated_at' => now()]);
        $name = fn (?int $id) => $id === null ? null : DB::table('web_accounts')->where('id', $id)->value('username');
        $this->audit->record($account->id, 'follow.responsible_set', 'succeeded', $city, subjectType: 'application_entity', subjectId: (int) $project->id,
            details: [['field' => 'responsible', 'before' => $name($before), 'after' => $name($accountId)]]);
        MySteps::forget((int) $account->id);
    }

    /** A rejected file waits first for its message, whatever study step is still open (meeting of 12 Dec 2026); a recorded message that only lacks a detail or the answer is not waited for. */
    public static function awaitsMessage(array $path): bool
    {
        return $path['state'] === LifecycleService::REJECTED
            && collect($path['steps'])->contains(fn ($s) => $s['proof'] === 'notified' && $s['applies'] === 'yes' && $s['status'] === 'open' && $s['record'] === 'none');
    }

    /** The step a project stands at, or null when its state asks for no step: only registered, stopped (a rejected file once its applicant was told) or over. */
    public static function standsAt(array $path): ?array
    {
        return match (true) {
            self::awaitsMessage($path) => collect($path['steps'])->firstWhere('proof', 'notified'),
            in_array($path['state'], [LifecycleService::ON_HOLD, ...self::STOPPED_STATES, ...self::FINAL_STATES], true) => null,
            default => $path['next'],
        };
    }

    /** The day a file has waited at its step since, as on the follow-up page: the later of the state change and the last done step. */
    public static function since(array $path): ?string
    {
        return max(substr((string) $path['changed_on'], 0, 10), substr((string) $path['last_on'], 0, 10)) ?: null;
    }

    // ---------------------------------------------------------------- the desk

    /**
     * Files followed on the desk: the account's own (responsible), or with `$all` every file of the cities it manages. A file is a
     * project whose state is not final; rejected and withdrawn files stay until their path is complete (the rejection message).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, can_all: bool, all: bool}
     */
    public function files(WebAccount $account, bool $all, int $limit = 25): array
    {
        $managed = $this->access->cities($account, 'lifecycle.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $viewable = $this->access->cities($account, 'tasks.view')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $all = $all && $managed !== [];
        $query = DB::table('projects as p')->whereNull('p.deleted_at')
            ->when($all, fn ($q) => $q->whereIn('p.city_id', $managed)->where(fn ($q) => $q->whereNotNull('p.responsible_account_id')->orWhereExists(
                fn ($s) => $s->from('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
                    ->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')->where('s.name_en', LifecycleService::UNDER_REVIEW))),
                fn ($q) => $q->whereIn('p.city_id', $viewable)->where('p.responsible_account_id', $account->id))
            ->whereNotExists(fn ($s) => $s->from('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
                ->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('s.name_en', self::FINAL_STATES));
        $projects = $query->orderBy('p.id')->limit(500)
            ->get(['p.id', 'p.city_id', 'p.project_number', 'p.project_subtype_id', 'p.responsible_account_id']);
        $paths = $this->paths($projects);
        $codes = DB::table('cities')->pluck('code', 'id');
        $names = AccountLabel::map($projects->pluck('responsible_account_id'));
        $people = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $projects->pluck('id')->all())
            ->whereNull('a.deleted_at')->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name'])
            ->groupBy('project_id')->map(fn ($r) => trim($r->first()->first_name.' '.$r->first()->last_name));

        $rows = [];
        foreach ($projects as $p) {
            $path = $paths[(int) $p->id];
            if ($path['next'] === null) {
                continue;
            }
            $rejected = self::awaitsMessage($path);
            $rows[] = ['id' => (int) $p->id, 'code' => $codes[$p->city_id] ?? '', 'number' => $p->project_number, 'name' => $people[$p->id] ?? null,
                'state' => $path['state_ar'] === null ? null : (app()->getLocale() === 'en' ? $path['state'] : $path['state_ar']), 'state_en' => $path['state'],
                'next' => $path['next']['name'], 'next_id' => $path['next']['id'], 'hint' => $path['next']['hint'], 'ask' => $path['next']['ask'], 'urgent' => $rejected, 'done' => $path['done'], 'total' => $path['total'],
                'since' => $path['changed_on'], 'mine' => (int) $p->responsible_account_id === (int) $account->id, 'responsible' => $p->responsible_account_id === null ? null : ($names[$p->responsible_account_id] ?? null)];
        }
        // Rejections waiting for their message first, then the files waiting longest.
        usort($rows, fn ($a, $b) => [$b['urgent'], (string) $a['since']] <=> [$a['urgent'], (string) $b['since']]);

        return ['rows' => array_slice($rows, 0, $limit), 'total' => count($rows), 'can_all' => $managed !== [], 'all' => $all];
    }
}
