<?php

declare(strict_types=1);

namespace App\Services\Kobo;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Field\VisitSupport;
use App\Services\Finance\Fields;
use App\Services\Lifecycle\LifecycleService;
use App\Services\ProjectNumberAllocator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * X10 T2 — what a phone downloads to fill the Kobo visit forms offline (plan `docs/planning/x10-offline-visits/plan.md`).
 *
 * Cities: those where the account holds applications.view and visits.view, and visits.manage (`opening`) or me_visits.manage
 * (`monitoring`). Projects: those {@see KoboVisitService::blocked()} would accept (funded, not a rehabilitation grant) whose state is
 * not finished, cancelled or closed, computed with a fixed number of queries. Never in the pack, for any role: mobile, national
 * number, amounts, e-mail or any identity field beyond the display name.
 */
final class OfflinePack
{
    /** Funded and still open: FinanceService::FUNDED without Finished, Canceled and Closed. */
    public const OPEN_STATES = [LifecycleService::ACCEPTED, LifecycleService::FINANCED];

    private const VEHICLE_SUBCATEGORIES = [1, 2];

    private const VEHICLE_NAMES = ['Taxi', 'Other Vehicles'];

    /** The `KoboRules::for()` keys the phone needs. */
    private const RULE_KEYS = ['required', 'relevant', 'constraint', 'message', 'hint', 'appearance'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private VisitSupport $support, private KoboAutofill $autofill, private KoboVisitService $visits) {}

    /**
     * The cities the account may record visits in offline.
     *
     * @return Collection<int, object{id: int, code: string, name: string, opening: bool, monitoring: bool}>
     */
    public function cities(WebAccount $account): Collection
    {
        $opening = $this->access->cities($account, 'visits.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $monitoring = $this->access->cities($account, 'me_visits.manage')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ar = app()->isLocale('ar');

        return $this->access->citiesWithAll($account, ['applications.view', 'visits.view'])
            ->map(fn ($c) => (object) ['id' => (int) $c->id, 'code' => (string) $c->code, 'name' => (string) ($ar ? $c->name_ar : $c->name_en),
                'opening' => in_array((int) $c->id, $opening, true), 'monitoring' => in_array((int) $c->id, $monitoring, true)])
            ->filter(fn ($c) => $c->opening || $c->monitoring)->values();
    }

    /** One city's pack. Another city: 403, audited. */
    public function pack(WebAccount $account, int $cityId): array
    {
        $city = $this->cities($account)->firstWhere('id', $cityId);
        if ($city === null) {
            $this->audit->record($account->id, 'access.denied', 'denied', DB::table('cities')->where('id', $cityId)->exists() ? $cityId : null);
            abort(403);
        }

        return [
            'city' => ['id' => $city->id, 'code' => $city->code, 'name' => $city->name, 'opening' => $city->opening, 'monitoring' => $city->monitoring],
            'today' => VisitSupport::today(),
            'visitors' => $this->support->visitorOptions($city->id)->map(fn ($v) => ['id' => (int) $v->id, 'name' => (string) $v->name])->values()->all(),
            'projects' => $this->projects($city->id, $city->code),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function projects(int $cityId, string $code): array
    {
        // The current state of each project of the city (LifecycleService::current(): the row flagged current, else the newest).
        $states = [];
        $rows = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->join('projects as p', 'p.id', '=', 'h.project_id')
            ->where('p.city_id', $cityId)->whereNull('p.deleted_at')->whereNull('h.deleted_at')
            ->orderBy('h.project_id')->orderByDesc('h.changed_on')->orderByDesc('h.id')->get(['h.project_id', 'h.is_current', 's.name_en']);
        foreach ($rows as $row) {
            $id = (int) $row->project_id;
            if (! isset($states[$id]) || (! $states[$id][1] && (bool) $row->is_current)) {
                $states[$id] = [(string) $row->name_en, (bool) $row->is_current];
            }
        }
        $ids = array_keys(array_filter($states, fn ($s) => in_array($s[0], self::OPEN_STATES, true)));
        if ($ids === []) {
            return [];
        }

        $projects = DB::table('projects')->whereIn('id', $ids)->orderBy('project_number')->get(['id', 'city_id', 'project_number', 'name', 'project_type_id', 'fund_type_id',
            'project_subcategory_id', 'donor_id', 'career_id', 'street_id', 'speciality', 'address_after_fund', 'place_address']);
        $types = DB::table('project_types')->pluck('name_ar', 'id');
        $funds = DB::table('fund_types')->pluck('name_ar', 'id');
        // VisitSupport::classify(): a rehabilitation grant takes no Kobo visit.
        $projects = $projects->reject(fn ($p) => str_contains((string) ($types[$p->project_type_id] ?? ''), 'ترميم') && str_contains((string) ($funds[$p->fund_type_id] ?? ''), 'منحة'))->values();
        if ($projects->isEmpty()) {
            return [];
        }
        $ids = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();
        $vehicles = $this->vehicles($cityId, $projects);

        $people = [];
        foreach (DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->whereIn('a.project_id', $ids)->whereNull('a.deleted_at')
            ->orderBy('a.project_id')->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')
            ->get(['a.project_id', 'p.id', 'p.first_name', 'p.last_name', 'p.father_name', 'a.role']) as $p) {
            $project = (int) $p->project_id;
            if (isset($people[$project][(int) $p->id])) {
                continue;
            }
            // VisitSupport::people(): the name as the desktop forms show it; nothing else of the person.
            $people[$project][(int) $p->id] = ['id' => (int) $p->id, 'name' => trim(trim(($p->first_name ?? '').' '.($p->last_name ?? '')).' ابن/ة '.($p->father_name ?? '')),
                'role' => (string) ($p->role ?? ''), 'beneficiary' => $p->role === 'مستفيد'];
        }
        $loans = [];
        foreach (DB::table('loans')->whereIn('project_id', $ids)->whereNull('deleted_at')->orderBy('id')->get(['project_id', 'taken_on']) as $loan) {
            $loans[(int) $loan->project_id] ??= Fields::day($loan->taken_on);
        }
        $opened = [];
        foreach (DB::table('visits')->whereIn('project_id', $ids)->whereNull('deleted_at')->orderBy('id')->get(['project_id', 'kind']) as $visit) {
            $opened[(int) $visit->project_id][] = (string) $visit->kind;
        }
        $used = [];
        foreach (DB::table('me_visits')->whereIn('project_id', $ids)->whereNull('deleted_at')->orderBy('id')->get(['project_id', 'person_id', 'kind', 'visit_number']) as $visit) {
            $used[(int) $visit->project_id][] = ['person' => (int) $visit->person_id, 'kind' => (string) $visit->kind, 'number' => (string) $visit->visit_number];
        }
        $known = $this->autofill->knownFor($projects);

        return $projects->map(function ($p) use ($code, $types, $vehicles, $people, $loans, $opened, $used, $known) {
            $id = (int) $p->id;
            $list = array_values($people[$id] ?? []);
            $vehicle = $vehicles[$id] ?? false;
            $type = (string) ($types[$p->project_type_id] ?? '');

            return [
                'id' => $id, 'number' => ProjectNumberAllocator::display($code, (int) $p->project_number), 'name' => (string) ($p->name ?? ''),
                'beneficiary' => $list[0]['name'] ?? '', 'loan_date' => $loans[$id] ?? null, 'vehicle' => $vehicle,
                // KoboVisitService::category().
                'category' => $vehicle ? 'vehicle' : (KoboSchedule::productionType($type) ?? (str_contains($type, 'طاقة شمسية') ? 'energy' : 'general')),
                'opened' => array_values(array_unique($opened[$id] ?? [])), 'people' => $list, 'used' => $used[$id] ?? [], 'known' => $known[$id],
            ];
        })->all();
    }

    /**
     * VisitSupport::vehicle() for many projects: desktop sub-categories 1 and 2 (by the legacy map of the city), else the names.
     *
     * @return array<int, bool> by project id
     */
    private function vehicles(int $cityId, Collection $projects): array
    {
        $subs = $projects->pluck('project_subcategory_id')->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->unique()->values()->all();
        $legacy = DB::table('lookup_legacy_map')->where('city_id', $cityId)->where('lookup_table', 'project_subcategories')->whereIn('lookup_id', $subs ?: [0])->pluck('legacy_id', 'lookup_id');
        $names = DB::table('project_subcategories')->whereIn('id', $subs ?: [0])->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $out = [];
        foreach ($projects as $p) {
            $sub = $p->project_subcategory_id;
            $out[(int) $p->id] = match (true) {
                $sub === null => false,
                $legacy->has($sub) && $legacy[$sub] !== null => in_array((int) $legacy[$sub], self::VEHICLE_SUBCATEGORIES, true),
                default => ($n = $names->get($sub)) !== null && (in_array($n->name_ar, self::VEHICLE_NAMES, true) || in_array($n->name_en, self::VEHICLE_NAMES, true)),
            };
        }

        return $out;
    }

    // ---------------------------------------------------------------- the forms

    /**
     * The active forms of the account's offline cities, keyed `city:uid` (roles depend on the city's row): the columns the phone needs,
     * {@see KoboVisitService::spec()} and each field's rules.
     *
     * @return array<string, array<string, mixed>>
     */
    public function forms(WebAccount $account): array
    {
        $out = [];
        foreach ($this->formRows($account) as $form) {
            $spec = $this->visits->spec($form);
            $rules = [];
            foreach ($spec['fields'] as $field) {
                $rule = array_intersect_key(KoboRules::for((string) $form->form_uid, $field['path']), array_flip(self::RULE_KEYS));
                if ($rule !== []) {
                    $rules[$field['path']] = $rule;
                }
            }
            $out[$form->city_id.':'.$form->form_uid] = [
                'city' => (int) $form->city_id, 'uid' => (string) $form->form_uid, 'name' => (string) $form->form_name, 'type' => (string) $form->visit_type,
                'category' => (string) $form->visit_category, 'fixed_stage' => $form->fixed_stage === null ? null : (int) $form->fixed_stage, 'spec' => $spec, 'rules' => $rules,
            ];
        }

        return $out;
    }

    /** sha1 of the catalogue and rules files' hashes and the forms' keys and `updated_at`; the phone sends it back with each visit. */
    public function formsVersion(WebAccount $account): string
    {
        static $files = null;
        $files ??= hash_file('sha256', resource_path('kobo/question-catalog.json')).hash_file('sha256', resource_path('kobo/form-rules.json'));

        return sha1($files.json_encode($this->formRows($account)->map(fn ($f) => [(int) $f->city_id, (string) $f->form_uid, (string) $f->updated_at])->all()));
    }

    private function formRows(WebAccount $account): Collection
    {
        $cities = $this->cities($account)->pluck('id')->all();

        return DB::table('kobo_forms')->whereIn('city_id', $cities ?: [0])->where('is_active', true)->whereNull('deleted_at')->orderBy('city_id')->orderBy('form_uid')->get();
    }
}
