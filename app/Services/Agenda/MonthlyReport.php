<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\FollowUp\FollowBoard;
use App\Services\Lifecycle\LifecycleService;
use App\Support\AccountLabel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X13.3 the monthly plan and the monthly report (plan docs/planning/x13-follow-up-and-agenda/plan.md, owner decisions of 14 Dec 2026):
 * a numeric target per activity kind, city and month, compared with what the agenda holds (scheduled, done, postponed, canceled);
 * then what the project manager reads at the end of the month: the volunteers' work, the projects' movement, the committees, what is
 * late, M&E and the manager's notes.
 *
 * Read with `tasks.view` in the city (several cities add up); targets and notes are written with `lifecycle.manage`, one city at a time.
 * Funding (X13.5) and complaints (X13.6) join the report when they are built.
 */
final class MonthlyReport
{
    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private Agenda $agenda, private FollowBoard $board) {}

    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'tasks.view');
    }

    public function canPlan(WebAccount $account, int $city): bool
    {
        return $this->access->check($account, $city, 'lifecycle.manage');
    }

    /** @return list<int> the cities read: those chosen among the permitted ones, or all permitted */
    public function scope(WebAccount $account, array $chosen): array
    {
        $permitted = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $chosen), $permitted));

        return $chosen === [] ? $permitted : $chosen;
    }

    public static function validMonth(string $month): bool
    {
        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1;
    }

    /** @return array{0: string, 1: string} first and last day */
    private static function bounds(string $month): array
    {
        $first = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();

        return [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()];
    }

    // ---------------------------------------------------------------- the plan

    /**
     * One row per active kind: target, scheduled (everything but canceled), done, postponed, canceled, still open, and done/target.
     * An activity still open whose step got done another way counts as done, as on the agenda.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, array<string, int|float|null>>}
     */
    public function plan(WebAccount $account, string $month, array $cities): array
    {
        [$from, $to] = self::bounds($month);
        $targets = DB::table('monthly_targets')->whereIn('city_id', $cities)->where('month', $month)->whereNull('deleted_at')
            ->groupBy('activity_kind_id')->selectRaw('activity_kind_id, SUM(target) as target')->pluck('target', 'activity_kind_id');
        $activities = $this->agenda->between($account, $from, $to, ['cities' => $cities]);
        $counts = [];
        foreach ($activities as $a) {
            $counts[$a['kind_id']][$a['status']] = ($counts[$a['kind_id']][$a['status']] ?? 0) + 1;
        }
        $rows = [];
        $totals = [];
        foreach ($this->agenda->kinds() as $k) {
            $c = $counts[$k->id] ?? [];
            $target = isset($targets[$k->id]) ? (int) $targets[$k->id] : null;
            $done = $c['done'] ?? 0;
            $row = ['id' => (int) $k->id, 'name' => $k->name, 'place' => $k->place, 'needs_project' => (bool) $k->needs_project, 'target' => $target,
                'scheduled' => array_sum($c) - ($c['canceled'] ?? 0), 'done' => $done, 'delayed' => $c['delayed'] ?? 0, 'canceled' => $c['canceled'] ?? 0,
                'open' => ($c['scheduled'] ?? 0) + ($c['in_progress'] ?? 0)];
            $row['percent'] = $target ? (int) round($done * 100 / $target) : null;
            $rows[] = $row;
            foreach ([$k->place, 'all'] as $group) {
                foreach (['target', 'scheduled', 'done', 'delayed', 'canceled', 'open'] as $f) {
                    $totals[$group][$f] = ($totals[$group][$f] ?? 0) + (int) $row[$f];
                }
            }
        }
        foreach ($totals as $group => $t) {
            $totals[$group]['percent'] = $t['target'] ? (int) round($t['done'] * 100 / $t['target']) : null;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Writes a city's targets for a month (kind id => number; empty or 0 removes the target).
     *
     * @param  array<int|string, mixed>  $targets
     */
    public function saveTargets(WebAccount $account, int $city, string $month, array $targets): void
    {
        if (! self::validMonth($month)) {
            abort(422);
        }
        if (! $this->canPlan($account, $city)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        $kinds = $this->agenda->kinds()->pluck('name_ar', 'id');
        $clean = [];
        foreach ($targets as $kind => $value) {
            $value = trim((string) $value);
            if (! isset($kinds[(int) $kind])) {
                continue;
            }
            if ($value !== '' && (preg_match('/\A\d{1,4}\z/', $value) !== 1)) {
                throw ValidationException::withMessages(['targets.'.$kind => __('plan.errors.target')]);
            }
            $clean[(int) $kind] = $value === '' ? 0 : (int) $value;
        }
        $now = now();
        $changes = [];
        DB::transaction(function () use ($city, $month, $clean, $now, $kinds, &$changes) {
            $before = DB::table('monthly_targets')->where('city_id', $city)->where('month', $month)->whereNull('deleted_at')->pluck('target', 'activity_kind_id');
            foreach ($clean as $kind => $target) {
                $was = isset($before[$kind]) ? (int) $before[$kind] : 0;
                if ($was === $target) {
                    continue;
                }
                $key = ['city_id' => $city, 'month' => $month, 'activity_kind_id' => $kind];
                if ($target === 0) {
                    DB::table('monthly_targets')->where($key)->update(['deleted_at' => $now, 'updated_at' => $now]);
                } elseif (DB::table('monthly_targets')->where($key)->exists()) {
                    DB::table('monthly_targets')->where($key)->update(['target' => $target, 'deleted_at' => null, 'updated_at' => $now]);
                } else {
                    DB::table('monthly_targets')->insert($key + ['target' => $target, 'created_at' => $now, 'updated_at' => $now]);
                }
                $changes[] = ['field' => $kinds[$kind], 'before' => $was ?: null, 'after' => $target ?: null];
            }
        });
        $changes !== [] && $this->audit->record($account->id, 'plan.targets_saved', 'succeeded', $city, details: [['field' => 'month', 'before' => null, 'after' => $month], ...$changes]);
    }

    /** Copies the previous month's targets of a city into a month that has none yet. Returns how many were copied. */
    public function copyPrevious(WebAccount $account, int $city, string $month): int
    {
        $previous = Carbon::createFromFormat('Y-m-d', $month.'-01')->subMonthNoOverflow()->format('Y-m');
        if (DB::table('monthly_targets')->where('city_id', $city)->where('month', $month)->whereNull('deleted_at')->exists()) {
            return 0;
        }
        $targets = DB::table('monthly_targets')->where('city_id', $city)->where('month', $previous)->whereNull('deleted_at')->pluck('target', 'activity_kind_id')->all();
        $this->saveTargets($account, $city, $month, $targets);

        return count($targets);
    }

    // ---------------------------------------------------------------- the report

    /**
     * The volunteers' month: activities on them, done, hours of done activities with times, outside and inside.
     *
     * @return list<array<string, mixed>>
     */
    public function people(WebAccount $account, string $month, array $cities): array
    {
        [$from, $to] = self::bounds($month);
        $out = [];
        foreach ($this->agenda->between($account, $from, $to, ['cities' => $cities]) as $a) {
            $minutes = $a['status'] === 'done' && $a['starts_at'] && $a['ends_at'] ? max(0, self::minutes($a['ends_at']) - self::minutes($a['starts_at'])) : 0;
            foreach ($a['team'] as $t) {
                $p = &$out[$t['id']];
                $p ??= ['id' => $t['id'], 'name' => $t['name'], 'count' => 0, 'done' => 0, 'minutes' => 0, 'external' => 0, 'internal' => 0, 'late' => 0];
                $p['count']++;
                $a['status'] === 'done' && $p['done']++;
                $p['minutes'] += $minutes;
                $a['status'] !== 'canceled' && $p[$a['kind_place']]++;
                in_array($a['status'], Agenda::OPEN, true) && $a['on_date'] < now()->toDateString() && $p['late']++;
                unset($p);
            }
        }
        usort($out, fn ($a, $b) => [$b['done'], $a['name']] <=> [$a['done'], $b['name']]);

        return array_values($out);
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    /**
     * The projects' movement in the month: new applications, then each state entered (Under Review, Accepted, Delayed, Rejected,
     * Financed, Finished, Withdrew, Canceled …) with the reasons of the delays and rejections.
     *
     * @return array{new: int, states: list<array{name: string, name_en: string, count: int, reasons: list<array{name: string, count: int}>}>}
     */
    public function movement(string $month, array $cities): array
    {
        [$from, $to] = self::bounds($month);
        $en = app()->getLocale() === 'en';
        $new = DB::table('projects')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereBetween('request_date', [$from, $to])->count();
        $entries = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->leftJoin('state_reasons as r', 'r.id', '=', 'h.state_reason_id')
            ->whereIn('h.city_id', $cities)->whereNull('h.deleted_at')->whereBetween('h.changed_on', [$from, $to])
            ->get(['s.id', 's.name_ar', 's.name_en', 's.sort_order', 'r.name_ar as reason_ar', 'r.name_en as reason_en', 'h.project_id']);
        $states = [];
        foreach ($entries->groupBy('id')->sortBy(fn ($g) => $g->first()->sort_order) as $group) {
            $s = $group->first();
            $reasons = [];
            if (in_array($s->name_en, [LifecycleService::REJECTED, LifecycleService::DELAYED], true)) {
                foreach ($group->groupBy(fn ($e) => $en && $e->reason_en ? $e->reason_en : ($e->reason_ar ?? '—')) as $name => $g) {
                    $reasons[] = ['name' => (string) $name, 'count' => $g->unique('project_id')->count()];
                }
                usort($reasons, fn ($a, $b) => $b['count'] <=> $a['count']);
            }
            $states[] = ['name' => $en ? $s->name_en : $s->name_ar, 'name_en' => $s->name_en, 'count' => $group->unique('project_id')->count(), 'reasons' => $reasons];
        }

        return ['new' => $new, 'states' => $states];
    }

    /**
     * The committees of the month: held (done) and still planned, per committee kind; the decisions are the month's Accepted,
     * Delayed and Rejected in the movement.
     *
     * @return list<array{name: string, done: int, planned: int, projects: int}>
     */
    public function committees(WebAccount $account, string $month, array $cities, ?array $plan = null): array
    {
        [$from, $to] = self::bounds($month);
        $kinds = $this->agenda->kinds()->filter(fn ($k) => $this->agenda->committee((int) $k->id) !== null);
        $activities = collect($this->agenda->between($account, $from, $to, ['cities' => $cities, 'kind' => $kinds->pluck('id')->map(fn ($i) => (string) $i)->all()]));

        return $kinds->map(fn ($k) => [
            'name' => $k->name,
            'done' => $activities->where('kind_id', (int) $k->id)->where('status', 'done')->count(),
            'planned' => $activities->where('kind_id', (int) $k->id)->whereIn('status', ['scheduled', 'in_progress'])->count(),
            'projects' => $activities->where('kind_id', (int) $k->id)->where('status', 'done')->pluck('project_id')->filter()->unique()->count(),
        ])->values()->all();
    }

    /**
     * What is late now: files with no progress for more than the stuck days, rejected files still waiting for their message, files
     * without a responsible volunteer, and activities whose day passed while still open.
     *
     * @return array<string, int>
     */
    public function late(WebAccount $account, array $cities): array
    {
        $files = $this->board->files($account, ['cities' => $cities]);
        $today = now()->toDateString();
        $activities = DB::table('activities')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereIn('status', ['scheduled', 'in_progress'])
            ->where('on_date', '<', $today)->count();

        return [
            'stuck' => count(array_filter($files, fn ($f) => $f['stuck'])),
            'rejected' => count(array_filter($files, fn ($f) => $f['urgent'])),
            'nobody' => count(array_filter($files, fn ($f) => $f['responsible_id'] === null)),
            'activities' => $activities,
        ];
    }

    /**
     * M&E of the month: follow-up visits made, other visits by kind, instalments due in the month and paid, and instalments unpaid
     * whose date passed by the end of the month. The instalments are counted in $moneyCities only (MoneyAccess); null when there is none.
     *
     * @return array{me_visits: int, visits: list<array{kind: string, count: int}>, due: ?int, paid: ?int, overdue: ?int}
     */
    public function monitoring(string $month, array $cities, array $moneyCities): array
    {
        [$from, $to] = self::bounds($month);
        $visits = DB::table('visits')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereBetween('visit_date', [$from, $to])
            ->groupBy('kind')->selectRaw('kind, COUNT(*) as n')->orderByDesc('n')->get()
            ->map(fn ($v) => ['kind' => (string) ($v->kind ?? '—'), 'count' => (int) $v->n])->all();
        $due = DB::table('loan_installments')->whereIn('city_id', $moneyCities)->whereNull('deleted_at')->whereNull('adjustment')->whereBetween('due_on', [$from, $to]);

        return [
            'me_visits' => DB::table('me_visits')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereBetween('visit_date', [$from, $to])->count(),
            'visits' => $visits,
            'due' => $moneyCities === [] ? null : (clone $due)->count(),
            'paid' => $moneyCities === [] ? null : (clone $due)->where('is_paid', true)->count(),
            'overdue' => $moneyCities === [] ? null : DB::table('loan_installments')->whereIn('city_id', $moneyCities)->whereNull('deleted_at')->whereNull('adjustment')->where('due_on', '<=', min($to, now()->toDateString()))
                ->where(fn ($w) => $w->where('is_paid', false)->orWhereNull('is_paid'))->count(),
        ];
    }

    // ---------------------------------------------------------------- the manager's notes

    /** @return list<array{city_id: int, city: string, body: string, by: ?string, on: ?string}> */
    public function notes(string $month, array $cities): array
    {
        $en = app()->getLocale() === 'en';

        return DB::table('monthly_report_notes as n')->join('cities as c', 'c.id', '=', 'n.city_id')->leftJoin('web_accounts as w', 'w.id', '=', 'n.account_id')
            ->whereIn('n.city_id', $cities)->where('n.month', $month)->whereNull('n.deleted_at')->orderBy('c.id')
            ->get(['n.city_id', 'c.name_ar', 'c.name_en', 'n.body', 'w.username', 'w.display_name_ar', 'n.updated_at'])
            ->map(fn ($n) => ['city_id' => (int) $n->city_id, 'city' => $en ? $n->name_en : $n->name_ar, 'body' => (string) $n->body, 'by' => $n->username === null ? null : AccountLabel::of($n->username, $n->display_name_ar),
                'on' => $n->updated_at === null ? null : substr((string) $n->updated_at, 0, 10)])->all();
    }

    public function saveNote(WebAccount $account, int $city, string $month, string $body): void
    {
        if (! self::validMonth($month)) {
            abort(422);
        }
        if (! $this->canPlan($account, $city)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        $body = mb_substr(trim($body), 0, 10000);
        $key = ['city_id' => $city, 'month' => $month];
        $row = DB::table('monthly_report_notes')->where($key)->first();
        $now = now();
        if ($row === null && $body !== '') {
            DB::table('monthly_report_notes')->insert($key + ['body' => $body, 'account_id' => $account->id, 'created_at' => $now, 'updated_at' => $now]);
        } elseif ($row !== null) {
            DB::table('monthly_report_notes')->where('id', $row->id)
                ->update(['body' => $body === '' ? $row->body : $body, 'account_id' => $account->id, 'deleted_at' => $body === '' ? $now : null, 'updated_at' => $now]);
        }
        $this->audit->record($account->id, 'plan.note_saved', 'succeeded', $city, details: [['field' => 'month', 'before' => null, 'after' => $month]]);
    }
}
