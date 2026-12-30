<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Agenda\ActivityProof;
use App\Services\Applications\ApplicationService;
use App\Services\ProjectNumberAllocator;
use App\Support\AccountLabel;
use App\Support\TableTools\PickedRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X13.4 the logistics queue (plan approved 14 Dec 2026): a row per project whose purchase is under way. It appears by itself when a
 * disbursement order or a handover is planned in the agenda, or when a disbursement request is saved (from 15 Dec 2026 on), and carries
 * the project's purchase request and disbursement request. Two ticks: first logistics (`logistics_queue.manage`), then the micro team
 * (`lifecycle.accept`, the city manager who gives the final decision after legal and logistics) with the final amount and the hold amount. The row is done only after both. The final tick also links the project to a funding tranche of the city (X13.5): the amount must fit the tranche's balance, in the same currency. The purchasing papers and the disbursement request are printed from the row (each keeps its own rights).
 */
final class LogisticsQueue
{
    /** X17.3.2: what each column of the list is ordered by (App\Support\RowOrder). */
    public const ORDERS = ['project' => ['project'], 'beneficiary' => ['beneficiary'], 'city' => ['city'], 'career' => ['career'], 'tick1' => ['logistics_on'], 'tick2' => ['team_on'], 'amount' => ['currency', 'final_amount']];

    public const FROM_ACTIVITY = ['أمر صرف', 'بروتوكول تسليم'];

    public const CURRENCIES = ['SYP', 'USD'];

    /** Papers printed from the row: key => [route, paper]. */
    public const PAPERS = ['purchase-request' => 'purchase', 'price-quote' => 'purchase', 'equipment-receipt' => 'purchase', 'disbursement-request' => 'finance'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private FundingTranches $tranches) {}

    /** @return Collection<int, object> cities where the account sees the queue (logistics, or the team that gives the second tick) */
    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'logistics_queue.manage')->concat($this->access->cities($account, 'lifecycle.accept'))->unique('id')->values();
    }

    /**
     * Rows of disbursement requests saved from AUTO_SINCE on that have no row yet (said on the page).
     *
     * @param  list<int>  $cities
     * @return list<string> the projects that were added
     */
    public function sync(array $cities): array
    {
        if ($cities === []) {
            return [];
        }
        $added = [];
        $requests = DB::table('disbursement_requests as d')->join('projects as p', 'p.id', '=', 'd.project_id')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->whereIn('d.city_id', $cities)->whereNull('d.deleted_at')->where('d.created_at', '>=', ActivityProof::AUTO_SINCE)
            ->whereNotExists(fn ($e) => $e->from('logistics_queue_items as q')->whereColumn('q.project_id', 'd.project_id'))
            ->get(['d.id', 'd.project_id', 'd.city_id', 'p.project_number', 'c.code']);
        foreach ($requests->unique('project_id') as $d) {
            $this->open((int) $d->project_id, (int) $d->city_id, null);
            $added[] = ProjectNumberAllocator::display((string) $d->code, (int) $d->project_number);
        }

        return $added;
    }

    /** A planned disbursement order or handover opens (or keeps) the project's row. Returns true when a row was added. */
    public function fromActivity(int $activityId): bool
    {
        $a = DB::table('activities as a')->join('activity_kinds as k', 'k.id', '=', 'a.activity_kind_id')->where('a.id', $activityId)->first(['a.*', 'k.name_ar as kind_ar']);
        if ($a === null || $a->project_id === null || $a->deleted_at !== null || $a->status === 'canceled' || ! in_array($a->kind_ar, self::FROM_ACTIVITY, true)) {
            return false;
        }
        if (DB::table('logistics_queue_items')->where('project_id', $a->project_id)->whereNull('deleted_at')->whereNull('team_done_on')->exists() || $a->status === 'done') {
            return false;
        }

        return $this->open((int) $a->project_id, (int) $a->city_id, $a->updated_by_account_id ?? $a->created_by_account_id) > 0;
    }

    private function open(int $projectId, int $city, ?int $actor): int
    {
        $now = now();
        $id = (int) DB::table('logistics_queue_items')->insertGetId(['city_id' => $city, 'project_id' => $projectId,
            'purchase_request_id' => DB::table('purchase_requests')->where('project_id', $projectId)->whereNull('deleted_at')->orderByDesc('id')->value('id'),
            'disbursement_request_id' => DB::table('disbursement_requests')->where('project_id', $projectId)->whereNull('deleted_at')->orderByDesc('id')->value('id'),
            'created_at' => $now, 'updated_at' => $now]);
        $this->audit->record($actor, 'logistics_queue.added', 'succeeded', $city, subjectType: 'application_entity', subjectId: $projectId);

        return $id;
    }

    /** Adds a row by hand for a project. */
    public function add(WebAccount $account, int $projectId): int
    {
        $project = DB::table('projects')->where('id', $projectId)->whereNull('deleted_at')->first(['id', 'city_id']) ?? throw ValidationException::withMessages(['add.project' => __('queues.errors.project')]);
        $this->allowed($account, (int) $project->city_id, 'logistics_queue.manage', 'lifecycle.accept');
        if (DB::table('logistics_queue_items')->where('project_id', $projectId)->whereNull('deleted_at')->whereNull('team_done_on')->exists()) {
            throw ValidationException::withMessages(['add.project' => __('queues.errors.open_row')]);
        }

        return $this->open($projectId, (int) $project->city_id, $account->id);
    }

    /**
     * @param  list<int>  $cities
     * @param  array{tab?: string, q?: string, ids?: list<int>}  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(WebAccount $account, array $cities, array $filters = []): array
    {
        $allowed = $this->cities($account)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $cities = array_values(array_intersect($cities === [] ? $allowed : array_map('intval', $cities), $allowed));
        if ($cities === []) {
            return [];
        }
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        $rows = DB::table('logistics_queue_items as i')->join('projects as p', 'p.id', '=', 'i.project_id')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->leftJoin('careers as cr', 'cr.id', '=', 'p.career_id')
            ->leftJoin('project_applicants as pa', fn ($j) => $j->on('pa.project_id', '=', 'p.id')->where('pa.role', ApplicationService::BENEFICIARY)->whereNull('pa.deleted_at'))
            ->leftJoin('people as pe', 'pe.id', '=', 'pa.person_id')
            ->leftJoin('funding_tranches as ft', 'ft.id', '=', 'i.funding_tranche_id')->leftJoin('donors as fd', 'fd.id', '=', 'ft.donor_id')
            ->leftJoin('web_accounts as lb', 'lb.id', '=', 'i.logistics_done_by_account_id')->leftJoin('web_accounts as tb', 'tb.id', '=', 'i.team_done_by_account_id')
            ->whereNull('i.deleted_at')->whereIn('i.city_id', $cities)
            ->when(isset($filters['ids']), fn ($w) => $w->whereIn('i.id', array_map('intval', $filters['ids'])))
            ->tap(fn ($w) => PickedRows::narrow($w, 'i.id', $filters))
            ->when(isset($filters['project']), fn ($w) => $w->where('i.project_id', (int) $filters['project']))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $number = ProjectNumberAllocator::parse($q);
                $w->where('pe.first_name', 'like', $like)->orWhere('pe.last_name', 'like', $like)->orWhere('cr.name_ar', 'like', $like);
                $number !== null && $w->orWhere('p.project_number', $number[1]);
                ctype_digit($q) && $w->orWhere('p.project_number', (int) $q);
            }))
            ->orderByRaw('CASE WHEN i.team_done_on IS NULL THEN 0 ELSE 1 END')->orderBy('i.id')->limit(2000)
            ->get(['i.*', 'p.project_number', 'c.code', 'c.name_ar as city_ar', 'c.name_en as city_en', 'cr.name_ar as career_ar', 'cr.name_en as career_en',
                'pe.first_name', 'pe.last_name', 'pe.father_name', 'lb.username as logistics_by', 'lb.display_name_ar as logistics_by_ar', 'tb.username as team_by', 'tb.display_name_ar as team_by_ar', 'ft.tranche_number as tranche_number', 'fd.name_ar as tranche_donor_ar', 'fd.name_en as tranche_donor_en']);
        $en = app()->isLocale('en');

        return $rows->map(function ($r) use ($account, $en) {
            $status = $r->team_done_on !== null ? 'done' : ($r->logistics_done_on !== null ? 'team' : 'logistics');

            return [
                'id' => (int) $r->id, 'status' => $status, 'project_id' => (int) $r->project_id, 'city_id' => (int) $r->city_id,
                'project' => ProjectNumberAllocator::display((string) $r->code, (int) $r->project_number), 'city' => $en && $r->city_en ? $r->city_en : $r->city_ar,
                'beneficiary' => trim(implode(' ', array_filter([$r->first_name, $r->father_name, $r->last_name]))) ?: null,
                'career' => $en && $r->career_en ? $r->career_en : $r->career_ar,
                'has_request' => $r->purchase_request_id !== null, 'has_disbursement' => $r->disbursement_request_id !== null,
                'logistics_on' => $r->logistics_done_on ? substr((string) $r->logistics_done_on, 0, 10) : null, 'logistics_by' => $r->logistics_by === null ? null : AccountLabel::of($r->logistics_by, $r->logistics_by_ar),
                'team_on' => $r->team_done_on ? substr((string) $r->team_done_on, 0, 10) : null, 'team_by' => $r->team_by === null ? null : AccountLabel::of($r->team_by, $r->team_by_ar),
                'tranche_id' => $r->funding_tranche_id === null ? null : (int) $r->funding_tranche_id,
                'tranche' => $r->tranche_number === null ? null : ($en && $r->tranche_donor_en ? $r->tranche_donor_en : $r->tranche_donor_ar).' · '.$r->tranche_number,
                'final_amount' => $r->final_amount, 'hold_amount' => $r->hold_amount, 'currency' => $r->currency,
                'can_logistics' => $this->access->check($account, (int) $r->city_id, 'logistics_queue.manage'),
                'can_team' => $this->access->check($account, (int) $r->city_id, 'lifecycle.accept'),
                'can_finance_paper' => $this->access->check($account, (int) $r->city_id, 'finance.view'),
                'can_purchase_paper' => $this->access->check($account, (int) $r->city_id, 'purchasing.view'),
            ];
        })->filter(fn ($r) => match ($filters['tab'] ?? 'open') {
            'open' => $r['status'] !== 'done', 'logistics' => $r['status'] === 'logistics', 'team' => $r['status'] === 'team', 'done' => $r['status'] === 'done', default => true,
        })->values()->all();
    }

    public function paperLink(array $row, string $paper): ?string
    {
        $locale = app()->getLocale();

        return match (self::PAPERS[$paper] ?? null) {
            'purchase' => $row['can_purchase_paper'] ? route('applications.purchase-paper', ['locale' => $locale, 'project' => $row['project_id'], 'paper' => $paper]) : null,
            'finance' => $row['can_finance_paper'] && $row['has_disbursement'] ? route('applications.finance-paper', ['locale' => $locale, 'project' => $row['project_id'], 'paper' => $paper]) : null,
            default => null,
        };
    }

    /** The first tick: logistics has bought and handed over. */
    public function tickLogistics(WebAccount $account, int $id): void
    {
        $row = $this->row($account, $id, 'logistics_queue.manage');
        abort_if($row->logistics_done_on !== null, 422);
        DB::table('logistics_queue_items')->where('id', $id)->update(['logistics_done_on' => now()->toDateString(), 'logistics_done_by_account_id' => $account->id, 'updated_at' => now()]);
        $this->audit->record($account->id, 'logistics_queue.ticked', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
            details: [['field' => 'logistics', 'before' => null, 'after' => now()->toDateString()]]);
    }

    /** Takes the first tick back (X17.3.6, undo of the action on several rows), while the city manager has not given the second. */
    public function untickLogistics(WebAccount $account, int $id): void
    {
        $row = $this->row($account, $id, 'logistics_queue.manage');
        abort_if($row->logistics_done_on === null || $row->team_done_on !== null, 422);
        DB::table('logistics_queue_items')->where('id', $id)->update(['logistics_done_on' => null, 'logistics_done_by_account_id' => null, 'updated_at' => now()]);
        $this->audit->record($account->id, 'logistics_queue.unticked', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
            details: [['field' => 'logistics', 'before' => substr((string) $row->logistics_done_on, 0, 10), 'after' => null]]);
    }

    /**
     * The second tick: the city manager writes the final amount and the hold amount and chooses the funding tranche; the row is then done.
     * The tranche must be the city's, in the same currency, with enough balance (refused otherwise). Without a tranche the tick is refused: if the city
     * has none in that currency the project managers get a notice asking them to add it, and the row keeps waiting (owner, 16 Dec 2026).
     *
     * @return array{tranche: ?string, after: ?float, currency: string, near: bool, warned: int} what the page says after the tick
     */
    public function tickTeam(WebAccount $account, int $id, array $data): array
    {
        $row = $this->row($account, $id, 'lifecycle.accept');
        $row->logistics_done_on === null && throw ValidationException::withMessages(['team' => __('queues.logistics.errors.first')]);
        abort_if($row->team_done_on !== null, 422);
        $amount = fn (string $f) => ($v = str_replace([',', ' '], '', (string) ($data[$f] ?? ''))) === '' ? null : $v;
        $final = $amount('final_amount');
        $hold = $amount('hold_amount');
        $errors = [];
        ($final === null || ! is_numeric($final) || (float) $final <= 0 || (float) $final > 1e13) && $errors['team.final_amount'] = __('queues.logistics.errors.amount');
        ($hold !== null && (! is_numeric($hold) || (float) $hold < 0 || (float) $hold > 1e13)) && $errors['team.hold_amount'] = __('queues.logistics.errors.amount');
        $currency = (string) ($data['currency'] ?? '');
        in_array($currency, self::CURRENCIES, true) || $errors['team.currency'] = __('queues.logistics.errors.currency');
        $errors !== [] && throw ValidationException::withMessages($errors);

        $tranche = (int) ($data['tranche'] ?? 0);
        $available = $this->tranches->options((int) $row->city_id, $currency);
        if ($available === []) {
            // Owner decision (16 Dec 2026): no tranche, no tick. The row waits and the project managers are asked to add the tranche.
            $this->tranches->requestTranche((int) $row->city_id, $currency, (int) $row->project_id, $account->id);
            throw ValidationException::withMessages(['team.tranche' => __('funding.errors.none_in_currency', ['currency' => $currency])]);
        }
        $tranche === 0 && throw ValidationException::withMessages(['team.tranche' => __('funding.errors.tranche_needed')]);

        $result = DB::transaction(function () use ($row, $id, $account, $final, $hold, $currency, $tranche) {
            // The first tick may have been taken back, or the second given, since the row was read.
            $now = DB::table('logistics_queue_items')->where('id', $id)->lockForUpdate()->first(['logistics_done_on', 'team_done_on']);
            abort_if($now === null || $now->logistics_done_on === null || $now->team_done_on !== null, 422);
            $fit = null;
            if ($tranche > 0) {
                // Two ticks at once must not both pass the balance check.
                DB::table('funding_tranches')->where('id', $tranche)->lockForUpdate()->value('id');
                $fit = $this->tranches->assertFits($tranche, (int) $row->city_id, $currency, (float) $final, (int) $row->project_id, $id);
            }
            DB::table('logistics_queue_items')->where('id', $id)->update(['final_amount' => $final, 'hold_amount' => $hold ?? 0, 'currency' => $currency, 'funding_tranche_id' => $tranche > 0 ? $tranche : null,
                'team_done_on' => now()->toDateString(), 'team_done_by_account_id' => $account->id, 'updated_at' => now()]);

            return $fit;
        });
        $label = null;
        $warned = 0;
        if ($tranche > 0) {
            $label = collect($this->tranches->options((int) $row->city_id))->firstWhere('id', $tranche)['label'] ?? null;
            $project = DB::table('projects')->where('id', $row->project_id)->first(['id', 'project_number', 'city_id']);
            $warned = $this->tranches->warn($tranche, $project, $account->id);
        }
        $this->audit->record($account->id, 'logistics_queue.ticked', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id,
            details: [['field' => 'final_amount', 'before' => null, 'after' => $final.' '.$currency], ['field' => 'hold_amount', 'before' => null, 'after' => ($hold ?? '0').' '.$currency],
                ['field' => 'funding_tranche', 'before' => null, 'after' => $label ?? '—']]);

        return ['tranche' => $label, 'after' => $result['after'] ?? null, 'currency' => $currency, 'near' => $tranche > 0 && $this->tranches->balance($tranche)['near'], 'warned' => $warned];
    }

    public function delete(WebAccount $account, int $id): void
    {
        $row = $this->row($account, $id, 'logistics_queue.manage', 'lifecycle.accept');
        DB::table('logistics_queue_items')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'logistics_queue.deleted', 'succeeded', (int) $row->city_id, subjectType: 'application_entity', subjectId: (int) $row->project_id);
    }

    private function row(WebAccount $account, int $id, string ...$capabilities): object
    {
        $row = DB::table('logistics_queue_items')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $this->allowed($account, (int) $row->city_id, ...$capabilities);

        return $row;
    }

    private function allowed(WebAccount $account, int $city, string ...$capabilities): void
    {
        foreach ($capabilities as $c) {
            if ($this->access->check($account, $city, $c)) {
                return;
            }
        }
        $this->audit->record($account->id, 'access.denied', 'denied');
        abort(403);
    }
}
