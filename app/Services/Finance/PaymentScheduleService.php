<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\LoanInstallment;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\ProjectNumberAllocator;
use App\Support\Datasets\InstallmentsDataset;
use App\Support\Datasets\QuerySpec;
use App\Support\MoneyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The payment schedule across the permitted cities (M4.9, desktop Payments_Form) on the unified tables. Owner decision 4 (21 Nov 2026):
 * it opens on the unpaid instalments due by the end of this month, overdue ones included, with count tiles (overdue, due this month,
 * paid this month) that filter the list; year, month, city, donor group and currency filters; count and sum per currency (never added
 * across currencies). Reading needs `applications.view`, `finance.view` and `finance.manage` in a city (MoneyAccess); the export also `finance.export` there.
 */
final class PaymentScheduleService
{
    /** due: unpaid due by the end of this month (the default); overdue; month: unpaid due from today to the month end; paid_month; unpaid; paid. */
    public const VIEWS = ['due', 'overdue', 'month', 'paid_month', 'unpaid', 'paid', 'all'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit) {}

    /** Cities whose instalments the account may read: finance read access is not enough, they show what was paid and what is late (MoneyAccess). */
    public function cities(WebAccount $account): Collection
    {
        return $this->access->citiesWithAll($account, ['applications.view', 'finance.view', MoneyAccess::CAPABILITY]);
    }

    /**
     * What the page shows around the table: totals per currency, the permitted cities and groups, and the list query
     * (every filter and the view applied, no select or order: the page chooses its columns) with the date column it is ordered by by default.
     *
     * @param  array{view?: string, cities?: list<int>, year?: ?int, month?: ?int, group?: ?int, currency?: ?string}  $filters
     * @return array{query: EloquentBuilder, dateColumn: string, totals: Collection, cityOptions: Collection, groups: Collection, canExport: bool}
     */
    public function overview(WebAccount $account, array $filters, bool $audit = true): array
    {
        $permitted = $audit ? $this->opened($account) : $this->permitted($account, false);
        $ids = $this->selected($filters, $permitted);
        $query = $this->listBuilder($ids, $filters);
        $totals = (new InstallmentsDataset)->lean($query->toBase()->reorder()->select(DB::raw('l.currency as currency, COUNT(*) as installments, SUM(loan_installments.amount) as total'))->groupBy('l.currency')->orderBy('l.currency'))->get()
            ->map(fn ($row) => (object) ['currency' => $row->currency, 'installments' => (int) $row->installments, 'total' => Money::canonical($row->total) ?? '0']);

        return [
            'query' => $query, 'dateColumn' => $this->dateColumn($filters), 'totals' => $totals, 'cityOptions' => $permitted,
            'groups' => DB::table('donor_groups')->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en']),
            'canExport' => $permitted->contains(fn ($city) => $this->access->check($account, (int) $city->id, 'finance.export')),
        ];
    }

    /** The page was opened: refused without finance in any city, else audited once. Returns the permitted cities. */
    public function opened(WebAccount $account): Collection
    {
        $permitted = $this->permitted($account, false);
        $this->audit->record($account->id, 'finance.list', 'succeeded');

        return $permitted;
    }

    /** @return Collection the permitted cities (an export: only those with finance.export); none is a refusal */
    private function permitted(WebAccount $account, bool $export): Collection
    {
        $permitted = $this->cities($account);
        if ($export) {
            $permitted = $permitted->filter(fn ($city) => $this->access->check($account, (int) $city->id, 'finance.export'))->values();
        }
        if ($permitted->isEmpty()) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return $permitted;
    }

    /** @return list<int> */
    private function selected(array $filters, Collection $permitted): array
    {
        $allowed = $permitted->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $allowed));

        return $chosen !== [] ? $chosen : $allowed;
    }

    /**
     * Instalment → loan → project (none deleted) in the cities, with the group and currency filters and, when given,
     * the search box (`search`) and the smart filters (`spec`, a QuerySpec; `$except`'s field is skipped for its facet counts).
     * Starts from the dataset's city-scoped model, so these can only narrow the permitted cities.
     */
    public function builder(array $cityIds, array $filters, ?string $except = null): EloquentBuilder
    {
        $dataset = new InstallmentsDataset;
        $query = $dataset->query()->whereIn('loan_installments.city_id', $cityIds === [] ? [0] : $cityIds);
        if (! empty($filters['group'])) {
            $query->where('p.donor_group_id', (int) $filters['group']);
        }
        if (! empty($filters['currency'])) {
            $query->where('l.currency', $filters['currency']);
        }
        if (($filters['search'] ?? '') !== '') {
            $dataset->search($query, (string) $filters['search']);
        }
        if (($filters['spec'] ?? null) instanceof QuerySpec) {
            $filters['spec']->apply($query, $dataset, $except !== null ? [$except] : [], false);
        }

        return $query;
    }

    private function base(array $cityIds, array $filters): EloquentBuilder
    {
        return $this->builder($cityIds, $filters);
    }

    /** Whether the search box or smart filters narrow the list (then the default "due" view shows every instalment). */
    public static function narrowed(array $filters): bool
    {
        // The group and currency filters never relax the view (they were separate selects before they joined the filter bar).
        $narrowing = ($filters['spec'] ?? null) instanceof QuerySpec ? array_filter($filters['spec']->filters, fn ($f) => ! in_array($f['field'], ['group', 'currency'], true)) : [];

        return ($filters['search'] ?? '') !== '' || $narrowing !== [];
    }

    /** @return list<int> the cities of the account's finance access, narrowed by the chosen ones */
    public function cityIdsFor(WebAccount $account, array $filters): array
    {
        return $this->selected($filters, $this->permitted($account, false));
    }

    /** The date column the list is ordered by: the received date of the paid views, else the due date. */
    private function dateColumn(array $filters): string
    {
        $view = in_array($filters['view'] ?? 'due', self::VIEWS, true) ? ($filters['view'] ?? 'due') : 'due';

        return in_array($view, ['paid', 'paid_month'], true) ? 'loan_installments.received_on' : 'loan_installments.due_on';
    }

    /** The instalments of the cities with the view, year and month applied (no select, no order). */
    private function listBuilder(array $cityIds, array $filters): EloquentBuilder
    {
        $view = in_array($filters['view'] ?? 'due', self::VIEWS, true) ? ($filters['view'] ?? 'due') : 'due';
        $query = $this->base($cityIds, $filters);
        if ($view === 'due' && self::narrowed($filters)) {
            $view = 'all';
        }
        $this->narrow($query, $view, $filters);

        return $query;
    }

    /** The view with the chosen year and month (of the date column that goes with the view the filters ask for). */
    private function narrow(EloquentBuilder $query, string $view, array $filters): void
    {
        $dateColumn = $this->dateColumn($filters);
        $this->view($query, $view);
        if (! empty($filters['year'])) {
            $year = (int) $filters['year'];
            $from = ! empty($filters['month']) ? CarbonImmutable::create($year, (int) $filters['month'], 1) : CarbonImmutable::create($year, 1, 1);
            $to = ! empty($filters['month']) ? $from->endOfMonth() : $from->endOfYear();
            $query->whereBetween($dateColumn, [$from->toDateString(), $to->toDateString()]);
        } elseif (! empty($filters['month'])) {
            $expression = DB::connection()->getDriverName() === 'sqlite' ? "CAST(strftime('%m', {$dateColumn}) AS INTEGER)" : "MONTH({$dateColumn})";
            $query->whereRaw($expression.' = ?', [(int) $filters['month']]);
        }
    }

    /**
     * How many rows of the query each view holds, all in one query: a view's conditions stand inside its own COUNT(CASE WHEN ...).
     *
     * @param  list<string>  $views
     * @return array<string, int>
     */
    private function countViews(EloquentBuilder $query, array $views, array $filters): array
    {
        $counts = $query->toBase()->reorder()->select([]);
        foreach ($views as $view) {
            $conditions = LoanInstallment::query()->withoutGlobalScopes();
            $this->narrow($conditions, $view, ['view' => $view] + $filters);
            $base = $conditions->toBase();
            $sql = $base->wheres === [] ? '1 = 1' : preg_replace('/\Awhere /', '', $base->getGrammar()->compileWheres($base));
            $counts->selectRaw("COUNT(CASE WHEN {$sql} THEN 1 END) as v_{$view}", $base->getBindings());
        }
        $row = (new InstallmentsDataset)->lean($counts)->first();

        return array_combine($views, array_map(fn (string $view) => (int) $row->{'v_'.$view}, $views));
    }

    /**
     * The list query of the page for its export token (view, year, month and the bar's filters applied, limited to the account's
     * finance cities, no select or order) and the date column of the default order.
     *
     * @return array{0: EloquentBuilder, 1: string}
     */
    public function exportList(WebAccount $account, array $filters): array
    {
        return [$this->listBuilder($this->cityIdsFor($account, $filters), $filters), $this->dateColumn($filters)];
    }

    /**
     * The tab counts of the page: instalments of each view under the chosen year, month, search and filters (the view itself left out).
     *
     * @return array<string, int> view => count, for all, due, overdue, month and paid_month
     */
    public function viewCounts(array $cityIds, array $filters): array
    {
        return $this->countViews($this->base($cityIds, $filters), ['all', 'due', 'overdue', 'month', 'paid_month'], $filters);
    }

    /**
     * The calendar of the list (X17.3.6): how many of its instalments are due on each day of a month, and how many of them are paid. One query over
     * that month only; $list is the query of the list with its view, conditions and cities.
     *
     * @return Collection<int, object{date: string, installments: int, paid: int}> only the days with instalments
     */
    public function dueByDay(EloquentBuilder $list, string $month): Collection
    {
        $first = CarbonImmutable::createFromFormat('Y-m-d', $month.'-01');
        $query = (clone $list)->where('loan_installments.due_on', '>=', $first->toDateString())->where('loan_installments.due_on', '<', $first->addMonth()->toDateString())
            ->toBase()->reorder()->select(DB::raw('loan_installments.due_on as due_on, COUNT(*) as installments, SUM(CASE WHEN loan_installments.is_paid = 1 THEN 1 ELSE 0 END) as paid'))
            ->groupBy('loan_installments.due_on')->orderBy('loan_installments.due_on');

        return (new InstallmentsDataset)->lean($query)->get()
            ->map(fn ($row) => (object) ['date' => substr((string) $row->due_on, 0, 10), 'installments' => (int) $row->installments, 'paid' => (int) $row->paid]);
    }

    /** The instalments of the list due on one day. */
    public function dueOn(EloquentBuilder $list, string $day): EloquentBuilder
    {
        return (clone $list)->where('loan_installments.due_on', '>=', $day)->where('loan_installments.due_on', '<', CarbonImmutable::parse($day)->addDay()->toDateString());
    }

    /** @return array{0: Builder, 1: string} */
    private function filtered(array $cityIds, array $filters): array
    {
        $query = $this->listBuilder($cityIds, $filters);
        $query->select(['loan_installments.id', 'loan_installments.amount', 'loan_installments.due_on', 'loan_installments.is_paid', 'loan_installments.received_on', 'l.currency', 'p.id as project_id', 'p.project_number', 'p.city_id', 'c.code as city_code',
            'c.name_ar as city_ar', 'c.name_en as city_en', 'g.name_ar as group_ar', 'g.name_en as group_en']);

        return [$query->toBase(), $this->dateColumn($filters)];
    }

    private function view(EloquentBuilder $query, string $view): void
    {
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();
        match ($view) {
            'due' => $query->where('loan_installments.is_paid', false)->where('loan_installments.due_on', '<=', $monthEnd),
            'overdue' => $query->where('loan_installments.is_paid', false)->where('loan_installments.due_on', '<', $today),
            'month' => $query->where('loan_installments.is_paid', false)->whereBetween('loan_installments.due_on', [$today, $monthEnd]),
            'paid_month' => $query->where('loan_installments.is_paid', true)->whereBetween('loan_installments.received_on', [$monthStart, $monthEnd]),
            'unpaid' => $query->where('loan_installments.is_paid', false),
            'paid' => $query->where('loan_installments.is_paid', true),
            default => null,
        };
    }

    /**
     * Every instalment matching the filters (not one page) for the export, in schedule order. Authorization and the audit record happen
     * here, before the first byte is sent.
     *
     * @return \Generator<int, list<string|int|null>>
     */
    public function exportRows(WebAccount $account, array $filters): \Generator
    {
        $permitted = $this->permitted($account, true);
        [$query, $dateColumn] = $this->filtered($this->selected($filters, $permitted), $filters);
        $this->audit->record($account->id, 'reports.exported', 'succeeded');
        $query->orderBy($dateColumn)->orderBy('loan_installments.id');
        $en = app()->getLocale() === 'en';

        return (function () use ($query, $en) {
            foreach ($query->lazy(500)->chunk(500) as $chunk) {
                $names = $this->names($chunk->pluck('project_id')->unique()->all());
                foreach ($chunk as $row) {
                    yield [
                        $en ? $row->city_en : $row->city_ar, ProjectNumberAllocator::display($row->city_code, (int) $row->project_number), $names[$row->project_id] ?? '',
                        ($en && $row->group_en ? $row->group_en : $row->group_ar) ?? '', $row->currency, Money::canonical($row->amount) ?? '0', Fields::day($row->due_on),
                        $row->is_paid ? __('finance.installments.paid') : __('finance.installments.not_paid'), $row->is_paid ? Fields::day($row->received_on) : '',
                    ];
                }
            }
        })();
    }

    /** @return array<int, string> project id → "first last ابن/ة father" of its beneficiary */
    private function names(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $rows = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $projectIds)->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name', 'pe.father_name']);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->project_id] ??= trim(trim(($row->first_name ?? '').' '.($row->last_name ?? '')).' ابن/ة '.($row->father_name ?? ''));
        }

        return $out;
    }
}
