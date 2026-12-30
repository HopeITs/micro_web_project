<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Staff\NoticeService;
use App\Support\TableTools\PickedRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X13.5 funding tranches and the balance check (plan approved 14 Dec 2026). A tranche belongs to a city and a donor (and maybe a donor
 * group), has a number, an amount in one currency and optional dates. Only the project manager (`funding.manage`) writes them.
 *
 * Balance = amount − what is committed against it, in the tranche's own currency. What is committed is read per project linked to the
 * tranche by the final tick of the logistics queue: the larger of the final amounts given to the project and the loans recorded for it
 * in that currency (a loan is the same money once it is booked, so the two are never added together). The hold amount is not spent.
 * A link that would go below zero is refused; a balance at or under NEAR of the amount warns the project manager (a notice and the page).
 */
final class FundingTranches
{
    /** X17.3.2: what each column of the list is ordered by (App\Support\RowOrder). */
    public const ORDERS = ['number' => ['number'], 'donor' => ['donor', 'group', 'donor'], 'city' => ['city'], 'amount' => ['currency', 'amount'], 'committed' => ['currency', 'spent'], 'balance' => ['currency', 'balance'], 'to' => ['to']];

    public const CURRENCIES = ['SYP', 'USD'];

    /** A balance at or under this share of the amount is "near zero". */
    public const NEAR = 0.10;

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private NoticeService $notices) {}

    /** @return Collection<int, object> cities where the account keeps the tranches */
    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'funding.manage');
    }

    /** What is committed against a tranche: [amount, rows linked, projects linked]. */
    public function committed(int $trancheId, ?int $exceptRow = null): array
    {
        $t = DB::table('funding_tranches')->where('id', $trancheId)->first(['id', 'currency']);
        if ($t === null) {
            return ['amount' => 0.0, 'rows' => 0, 'projects' => 0];
        }
        $rows = DB::table('logistics_queue_items')->where('funding_tranche_id', $trancheId)->whereNull('deleted_at')->whereNotNull('team_done_on')
            ->when($exceptRow !== null, fn ($w) => $w->where('id', '!=', $exceptRow))->get(['project_id', 'final_amount', 'currency']);
        $final = [];
        foreach ($rows as $r) {
            $r->currency === $t->currency && $final[(int) $r->project_id] = ($final[(int) $r->project_id] ?? 0) + (float) $r->final_amount;
        }
        $loans = $final === [] ? collect() : DB::table('loans')->whereIn('project_id', array_keys($final))->where('currency', $t->currency)->whereNull('deleted_at')
            ->groupBy('project_id')->selectRaw('project_id, SUM(amount) as total')->pluck('total', 'project_id');
        $sum = 0.0;
        foreach ($final as $project => $amount) {
            $sum += max($amount, (float) ($loans[$project] ?? 0));
        }

        return ['amount' => round($sum, 2), 'rows' => $rows->count(), 'projects' => count($final)];
    }

    /** @return array{amount: float, spent: float, balance: float, currency: string, near: bool, empty: bool, rows: int, projects: int} */
    public function balance(int $trancheId, ?int $exceptRow = null): array
    {
        $t = DB::table('funding_tranches')->where('id', $trancheId)->whereNull('deleted_at')->first(['amount', 'currency']) ?? abort(404);
        $c = $this->committed($trancheId, $exceptRow);
        $balance = round((float) $t->amount - $c['amount'], 2);

        return ['amount' => (float) $t->amount, 'spent' => $c['amount'], 'balance' => $balance, 'currency' => $t->currency, 'rows' => $c['rows'], 'projects' => $c['projects'],
            'empty' => $balance <= 0, 'near' => $balance <= round((float) $t->amount * self::NEAR, 2)];
    }

    /**
     * The tranches a city manager may choose from for a final tick, with their balances.
     *
     * @return list<array{id: int, label: string, currency: string, balance: float, amount: float, near: bool, empty: bool, expired: bool}>
     */
    public function options(int $city, ?string $currency = null): array
    {
        $en = app()->isLocale('en');
        $today = now()->toDateString();

        return DB::table('funding_tranches as t')->join('donors as d', 'd.id', '=', 't.donor_id')->where('t.city_id', $city)->whereNull('t.deleted_at')
            ->when($currency !== null, fn ($w) => $w->where('t.currency', $currency))->orderBy('t.id')
            ->get(['t.id', 't.tranche_number', 't.currency', 't.valid_from', 't.valid_to', 'd.name_ar', 'd.name_en'])
            ->map(function ($t) use ($en, $today) {
                $b = $this->balance((int) $t->id);

                return ['id' => (int) $t->id, 'label' => ($en && $t->name_en ? $t->name_en : $t->name_ar).' · '.$t->tranche_number, 'currency' => $t->currency, 'balance' => $b['balance'],
                    'amount' => $b['amount'], 'near' => $b['near'], 'empty' => $b['empty'],
                    'expired' => ($t->valid_to !== null && substr((string) $t->valid_to, 0, 10) < $today) || ($t->valid_from !== null && substr((string) $t->valid_from, 0, 10) > $today)];
            })->all();
    }

    /**
     * The check at the final tick: the tranche is the city's, in the same currency, and the amount fits its balance. Throws with a clear message.
     * Returns the balance after the link so the caller can warn.
     */
    public function assertFits(int $trancheId, int $city, string $currency, float $amount, int $project, ?int $exceptRow = null): array
    {
        $t = DB::table('funding_tranches')->where('id', $trancheId)->whereNull('deleted_at')->first();
        ($t === null || (int) $t->city_id !== $city) && throw ValidationException::withMessages(['team.tranche' => __('funding.errors.tranche')]);
        $t->currency !== $currency && throw ValidationException::withMessages(['team.currency' => __('funding.errors.currency', ['tranche' => $t->currency, 'row' => $currency])]);
        $b = $this->balance($trancheId, $exceptRow);
        $already = (float) DB::table('loans')->where('project_id', $project)->where('currency', $currency)->whereNull('deleted_at')->sum('amount');
        // What the project already commits here (the larger of its final amounts and its loans) is replaced, not added to.
        $new = max($amount, $already) - ($this->projectLinked($trancheId, $project, $exceptRow) ? $this->projectCommitted($trancheId, $project, $exceptRow) : 0);
        if ($new > $b['balance'] + 0.001) {
            throw ValidationException::withMessages(['team.final_amount' => __('funding.errors.exceeds', ['balance' => $this->money($b['balance']), 'currency' => $currency, 'amount' => $this->money($new)])]);
        }

        return ['after' => round($b['balance'] - max($new, 0), 2), 'amount' => $b['amount'], 'currency' => $currency];
    }

    private function projectLinked(int $trancheId, int $project, ?int $exceptRow): bool
    {
        return DB::table('logistics_queue_items')->where('funding_tranche_id', $trancheId)->where('project_id', $project)->whereNull('deleted_at')->whereNotNull('team_done_on')
            ->when($exceptRow !== null, fn ($w) => $w->where('id', '!=', $exceptRow))->exists();
    }

    private function projectCommitted(int $trancheId, int $project, ?int $exceptRow): float
    {
        $t = DB::table('funding_tranches')->where('id', $trancheId)->value('currency');
        $final = (float) DB::table('logistics_queue_items')->where('funding_tranche_id', $trancheId)->where('project_id', $project)->where('currency', $t)->whereNull('deleted_at')->whereNotNull('team_done_on')
            ->when($exceptRow !== null, fn ($w) => $w->where('id', '!=', $exceptRow))->sum('final_amount');
        $loans = (float) DB::table('loans')->where('project_id', $project)->where('currency', $t)->whereNull('deleted_at')->sum('amount');

        return max($final, $loans);
    }

    /** The project managers of a city (holders of funding.manage, enabled accounts). */
    private function managers(int $city): Collection
    {
        return DB::table('account_city_capabilities as g')->join('web_accounts as a', 'a.id', '=', 'g.account_id')->where('g.city_id', $city)->where('g.capability', 'funding.manage')
            ->whereNull('g.revoked_at')->whereNull('a.disabled_at')->pluck('g.account_id')->map(fn ($i) => (int) $i)->unique()->values();
    }

    /**
     * A final tick found no tranche in the amount's currency: asks the project managers of the city to add one. A manager who already has the
     * same unread request for the city, currency and project is not told twice. Returns the number of notices stored.
     */
    public function requestTranche(int $city, string $currency, int $projectId, ?int $sender): int
    {
        $project = DB::table('projects')->where('id', $projectId)->first(['id', 'project_number', 'city_id']);
        $title = __('funding.notice.request_title', ['currency' => $currency], 'ar');
        $body = __('funding.notice.request_body', ['project' => $project === null ? '' : (string) $project->project_number, 'currency' => $currency], 'ar');
        $n = 0;
        foreach ($this->managers($city) as $account) {
            if (DB::table('web_notices')->where('account_id', $account)->where('city_id', $city)->where('project_id', $projectId)->where('title', $title)->where('seen', false)->exists()) {
                continue;
            }
            $this->notices->add($city, 0, $project, NoticeService::MESSAGE, now()->toDateString(), $title, $body, $account, $sender);
            $n++;
        }

        return $n;
    }

    /** Tells the project managers of the city that a tranche is near zero (or used up). Returns the number of notices. */
    public function warn(int $trancheId, ?object $project, ?int $sender): int
    {
        $t = DB::table('funding_tranches as t')->join('donors as d', 'd.id', '=', 't.donor_id')->where('t.id', $trancheId)->first(['t.*', 'd.name_ar as donor_ar']);
        if ($t === null) {
            return 0;
        }
        $b = $this->balance($trancheId);
        if (! $b['near']) {
            return 0;
        }
        $accounts = DB::table('account_city_capabilities as g')->join('web_accounts as a', 'a.id', '=', 'g.account_id')->where('g.city_id', $t->city_id)->where('g.capability', 'funding.manage')
            ->whereNull('g.revoked_at')->whereNull('a.disabled_at')->pluck('g.account_id')->unique();
        $title = __($b['empty'] ? 'funding.notice.empty_title' : 'funding.notice.near_title', [], 'ar');
        $body = __('funding.notice.body', ['tranche' => $t->tranche_number, 'donor' => $t->donor_ar, 'balance' => $this->money($b['balance']), 'currency' => $t->currency], 'ar');
        foreach ($accounts as $account) {
            $this->notices->add((int) $t->city_id, 0, $project, NoticeService::MESSAGE, now()->toDateString(), $title, $body, (int) $account, $sender);
        }

        return $accounts->count();
    }

    public function money(float $v): string
    {
        return number_format($v, 2, '.', ',');
    }

    // ---------------------------------------------------------------- the list and its edits

    /**
     * @param  list<int>  $cities
     * @param  array{tab?: string, q?: string, donor?: list<string>, currency?: list<string>}  $filters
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
        $en = app()->isLocale('en');
        $today = now()->toDateString();
        $rows = DB::table('funding_tranches as t')->join('donors as d', 'd.id', '=', 't.donor_id')->join('cities as c', 'c.id', '=', 't.city_id')
            ->leftJoin('donor_groups as g', 'g.id', '=', 't.donor_group_id')->whereNull('t.deleted_at')->whereIn('t.city_id', $cities)
            ->tap(fn ($w) => PickedRows::narrow($w, 't.id', $filters))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where('t.tranche_number', 'like', $like)->orWhere('d.name_ar', 'like', $like)->orWhere('d.name_en', 'like', $like)->orWhere('g.name_ar', 'like', $like)->orWhere('t.note', 'like', $like);
            }))
            ->when(($filters['donor'] ?? []) !== [], fn ($w) => $w->whereIn('t.donor_id', array_map('intval', $filters['donor'])))
            ->when(($filters['currency'] ?? []) !== [], fn ($w) => $w->whereIn('t.currency', array_map('strval', $filters['currency'])))
            ->orderByDesc('t.id')->limit(2000)
            ->get(['t.*', 'c.code', 'c.name_ar as city_ar', 'c.name_en as city_en', 'd.name_ar as donor_ar', 'd.name_en as donor_en', 'g.name_ar as group_ar', 'g.name_en as group_en']);

        return $rows->map(function ($t) use ($en, $today) {
            $b = $this->balance((int) $t->id);
            $expired = $t->valid_to !== null && substr((string) $t->valid_to, 0, 10) < $today;
            $status = $b['empty'] ? 'empty' : ($b['near'] ? 'near' : ($expired ? 'expired' : 'ok'));

            return ['id' => (int) $t->id, 'city_id' => (int) $t->city_id, 'city' => $en && $t->city_en ? $t->city_en : $t->city_ar, 'donor_id' => (int) $t->donor_id,
                'donor' => $en && $t->donor_en ? $t->donor_en : $t->donor_ar, 'group' => $en && $t->group_en ? $t->group_en : $t->group_ar, 'donor_group_id' => $t->donor_group_id,
                'number' => $t->tranche_number, 'amount' => (float) $t->amount, 'spent' => $b['spent'], 'balance' => $b['balance'], 'currency' => $t->currency, 'status' => $status,
                'from' => $t->valid_from ? substr((string) $t->valid_from, 0, 10) : null, 'to' => $t->valid_to ? substr((string) $t->valid_to, 0, 10) : null,
                'note' => $t->note, 'projects' => $b['projects']];
        })->filter(fn ($r) => match ($filters['tab'] ?? 'all') {
            'open' => in_array($r['status'], ['ok', 'near'], true), 'near' => in_array($r['status'], ['near', 'empty'], true), 'expired' => $r['status'] === 'expired', default => true,
        })->values()->all();
    }

    /** @return array{donors: array<int, string>, groups: array<int, array<int, string>>} the lists the form chooses from */
    public function lists(): array
    {
        $en = app()->isLocale('en');
        $donors = DB::table('donors')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()->mapWithKeys(fn ($d) => [(int) $d->id => $en && $d->name_en ? $d->name_en : $d->name_ar])->all();
        $groups = [];
        foreach (DB::table('donor_groups')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get() as $g) {
            $groups[(int) $g->donor_id][(int) $g->id] = $en && $g->name_en ? $g->name_en : $g->name_ar;
        }

        return ['donors' => $donors, 'groups' => $groups];
    }

    /** Adds (`$id` null) or changes a tranche. Refuses an amount below what is already committed, or a currency change once projects are linked. */
    public function save(WebAccount $account, ?int $id, int $city, array $data): int
    {
        $this->allowed($account, $city);
        $existing = $id === null ? null : (DB::table('funding_tranches')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404));
        $existing !== null && (int) $existing->city_id !== $city && abort(403);
        $e = [];
        $donor = (int) ($data['donor_id'] ?? 0);
        DB::table('donors')->where('id', $donor)->where('is_active', true)->exists() || $e['form.donor_id'] = __('funding.errors.donor');
        $group = (int) ($data['donor_group_id'] ?? 0);
        $group > 0 && ! DB::table('donor_groups')->where('id', $group)->where('donor_id', $donor)->exists() && $e['form.donor_group_id'] = __('funding.errors.group');
        $number = trim((string) ($data['tranche_number'] ?? ''));
        ($number === '' || mb_strlen($number) > 50) && $e['form.tranche_number'] = __('funding.errors.number');
        $number !== '' && DB::table('funding_tranches')->where('city_id', $city)->where('donor_id', $donor)->where('tranche_number', $number)->whereNull('deleted_at')
            ->when($id !== null, fn ($w) => $w->where('id', '!=', $id))->exists() && $e['form.tranche_number'] = __('funding.errors.number_taken');
        $amount = str_replace([',', ' '], '', (string) ($data['amount'] ?? ''));
        (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 1e13) && $e['form.amount'] = __('funding.errors.amount');
        $currency = (string) ($data['currency'] ?? '');
        in_array($currency, self::CURRENCIES, true) || $e['form.currency'] = __('funding.errors.currency_pick');
        $from = ($data['valid_from'] ?? '') ?: null;
        $to = ($data['valid_to'] ?? '') ?: null;
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            $v !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) && $e['form.valid_'.$k] = __('funding.errors.date');
        }
        $from !== null && $to !== null && $from > $to && $e['form.valid_to'] = __('funding.errors.dates');
        if ($existing !== null && $e === []) {
            $c = $this->committed((int) $id);
            $c['rows'] > 0 && $currency !== $existing->currency && $e['form.currency'] = __('funding.errors.linked_currency');
            (float) $amount < $c['amount'] && $e['form.amount'] = __('funding.errors.below_committed', ['spent' => $this->money($c['amount']), 'currency' => $existing->currency]);
        }
        $e !== [] && throw ValidationException::withMessages($e);
        $values = ['donor_id' => $donor, 'donor_group_id' => $group > 0 ? $group : null, 'tranche_number' => $number, 'amount' => $amount, 'currency' => $currency,
            'valid_from' => $from, 'valid_to' => $to, 'note' => trim((string) ($data['note'] ?? '')) ?: null, 'updated_at' => now()];
        if ($existing === null) {
            $id = (int) DB::table('funding_tranches')->insertGetId($values + ['city_id' => $city, 'created_at' => now()]);
        } else {
            DB::table('funding_tranches')->where('id', $id)->update($values);
        }
        $this->audit->record($account->id, 'funding_tranche.saved', 'succeeded', $city,
            details: [['field' => 'amount', 'before' => $existing === null ? null : (string) $existing->amount.' '.$existing->currency, 'after' => $amount.' '.$currency], ['field' => 'tranche_number', 'before' => $existing?->tranche_number, 'after' => $number]]);

        return (int) $id;
    }

    /** Deleting is refused while projects are linked to the tranche (said to the user). */
    public function delete(WebAccount $account, int $id): void
    {
        $t = DB::table('funding_tranches')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $this->allowed($account, (int) $t->city_id);
        if (DB::table('logistics_queue_items')->where('funding_tranche_id', $id)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['delete' => __('funding.errors.linked_delete')]);
        }
        DB::table('funding_tranches')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'funding_tranche.deleted', 'succeeded', (int) $t->city_id);
    }

    private function allowed(WebAccount $account, int $city): void
    {
        if (! $this->access->check($account, $city, 'funding.manage')) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
    }
}
