<?php

declare(strict_types=1);

namespace App\Services\Strength;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\People\PeopleService;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Staff\AuditLogService;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use App\Support\Datasets\SearchTerms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * X9.5: the list of all project strength assessments of the cities where the account may see projects (`projects.view`, the same rule as
 * the assessment page, StrengthService::project). One row per assessment. The score, the status and the monthly net profit are not stored: they
 * are worked out per row with StrengthScoring::compute, so the status tabs, the filters and the sort are applied in PHP over the city-scoped
 * set (cost: one compute per assessment of the scope on every render; there is one assessment per project and the numbers are small, like
 * the executive files list). A row that cannot be scored yet (no exchange rate) has no score, status or profit and sorts last.
 * The owner's national number and mobile are never read here.
 */
final class StrengthListQuery
{
    /** The statuses of the tabs, best first ("rejected" is shown as "Risk"). */
    public const STATUSES = ['excellent', 'good', 'fair', 'weak', 'rejected'];

    public const SORTS = ['number' => 'asc', 'owner' => 'asc', 'trade' => 'asc', 'neighbourhood' => 'asc', 'city' => 'asc', 'score' => 'desc', 'status' => 'desc',
        'profit' => 'desc', 'currency' => 'asc', 'version' => 'asc', 'updated' => 'desc', 'by' => 'asc'];

    public const PER_PAGE = [20, 50, 100];

    /** X9.12: the columns of the list and of its Excel, in their default order (each is also a sort key). */
    public const COLUMNS = ['number', 'owner', 'trade', 'neighbourhood', 'city', 'score', 'status', 'profit', 'currency', 'version', 'updated', 'by'];

    /** The numeric columns (right-aligned, numbers in the Excel). */
    public const NUMERIC = ['score', 'profit'];

    /** @return array<string, string> column => heading */
    public static function columnLabels(): array
    {
        $labels = [];
        foreach (self::COLUMNS as $key) {
            $labels[$key] = $key === 'city' ? __('hc.city') : __('strength.list.'.$key);
        }

        return $labels;
    }

    /** @return array<string, mixed> one row's cells for the Excel, by column */
    public static function exportCells(object $r): array
    {
        $en = app()->isLocale('en');

        return ['number' => $r->number, 'owner' => $r->owner, 'trade' => $r->trade, 'neighbourhood' => $r->neighbourhood, 'city' => $en ? $r->city_en : $r->city_ar,
            'score' => $r->score, 'status' => $r->status === null ? '' : __('strength.status.'.$r->status), 'profit' => $r->profit === null ? null : round((float) $r->profit, 2),
            'currency' => (string) $r->currency, 'version' => (string) $r->rules_version, 'updated' => $r->updated_on, 'by' => $r->updated_by];
    }

    public function __construct(private AccountAccess $access) {}

    /** The cities where the account may open the list, inside the active city context. @return Collection<int, object> */
    public function cities(WebAccount $account): Collection
    {
        $cities = $this->access->citiesWithAll($account, ['projects.view']);
        $context = app(CityContext::class);
        if ($context->active()) {
            $allowed = array_map('intval', $context->cityIds());
            $cities = $cities->filter(fn ($c) => in_array((int) $c->id, $allowed, true))->values();
        }

        return $cities;
    }

    /** The cities of the list, narrowed to the chosen ones that are permitted; 403 when the account may read none. @return list<int> */
    public function cityIds(WebAccount $account, array $chosen = []): array
    {
        $permitted = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_if($permitted === [], 403);
        $picked = array_values(array_intersect(array_map('intval', $chosen), $permitted));

        return $picked ?: $permitted;
    }

    /** The cities of the scope where the account may export (reports.export, as the other lists). @return list<int> */
    public function exportCities(WebAccount $account, array $scope): array
    {
        $allowed = $this->access->cities($account, 'reports.export')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_intersect(array_map('intval', $scope), $allowed));
    }

    private function base(array $cities, string $search): Builder
    {
        $role = ProjectReportFilters::BENEFICIARY_ROLE;
        $applicant = DB::table('project_applicants as pa')->join('people as pp', 'pp.id', '=', 'pa.person_id')->whereNull('pa.deleted_at')->whereNull('pp.deleted_at')
            ->select('pa.project_id')->selectRaw("COALESCE(MIN(CASE WHEN pa.role = '{$role}' THEN pa.id END), MIN(pa.id)) as applicant_id")->groupBy('pa.project_id');
        $query = DB::table('project_strength_assessments as sa')->whereNull('sa.deleted_at')->whereIn('sa.city_id', $cities === [] ? [0] : $cities)
            ->join('projects as pr', fn ($j) => $j->on('pr.id', '=', 'sa.project_id')->whereNull('pr.deleted_at'))
            ->join('cities as ci', 'ci.id', '=', 'sa.city_id')
            ->leftJoin('careers as ca', 'ca.id', '=', 'pr.career_id')
            ->leftJoin('streets as st', 'st.id', '=', 'pr.street_id')
            ->leftJoin('web_accounts as ua', 'ua.id', '=', 'sa.updated_by_account_id')
            ->leftJoinSub($applicant, 'bap', 'bap.project_id', '=', 'pr.id')
            ->leftJoin('project_applicants as ba', 'ba.id', '=', 'bap.applicant_id')
            ->leftJoin('people as bp', 'bp.id', '=', 'ba.person_id');

        $terms = SearchTerms::split($search);
        if ($terms !== []) {
            $query->where(function (Builder $any) use ($terms) {
                foreach ($terms as $term) {
                    $digits = preg_replace('/\D/', '', $term);
                    if ($digits !== '' && preg_match('/^[A-Za-z]{0,3}[\s\-]?\d+$/', $term) === 1) {
                        $any->orWhere('pr.project_number', (int) $digits);

                        continue;
                    }
                    $any->orWhere(function (Builder $all) use ($term) {
                        foreach (SearchTerms::words($term) as $word) {
                            $all->where(function (Builder $q) use ($word) {
                                foreach (['bp.first_name', 'bp.father_name', 'bp.last_name'] as $column) {
                                    ArabicSearch::orWhereLike($q, $column, $word);
                                }
                            });
                        }
                    });
                }
            });
        }

        return $query;
    }

    /** @return Collection<int, object> every assessment of the cities that matches the search, scored (no tab or filter yet) */
    public function all(array $cities, string $search, ?int $project = null): Collection
    {
        $en = app()->isLocale('en');
        $pick = fn (?string $ar, ?string $english): string => (string) ($en ? (($english ?? '') !== '' ? $english : $ar) : $ar);

        return $this->base($cities, $search)->when($project !== null, fn (Builder $q) => $q->where('pr.id', $project))->get(['sa.*', 'pr.project_number', 'ci.code as city_code', 'ci.name_ar as city_ar', 'ci.name_en as city_en',
            'ca.name_ar as trade_ar', 'ca.name_en as trade_en', 'st.name_ar as hood_ar', 'st.name_en as hood_en', 'ua.username as updated_by_name',
            'bp.first_name', 'bp.father_name', 'bp.last_name'])
            ->map(function ($row) use ($pick) {
                try {
                    $result = StrengthScoring::compute((array) $row);
                } catch (InvalidArgumentException) {
                    $result = null;
                }
                $row->score = $result === null ? null : round((float) $result['total'], 1);
                $row->status = $result === null ? null : (string) $result['status'];
                $row->profit = $result === null ? null : $result['financials']['monthlyNetProfit'];
                $row->number = ProjectNumberAllocator::display((string) $row->city_code, (int) $row->project_number);
                $row->owner = PeopleService::fullName((object) ['first_name' => $row->first_name, 'father_name' => $row->father_name, 'last_name' => $row->last_name]);
                $row->trade = $pick($row->trade_ar, $row->trade_en);
                $row->neighbourhood = $pick($row->hood_ar, $row->hood_en);
                $row->updated_on = $row->updated_at === null ? '' : CarbonImmutable::parse((string) $row->updated_at, 'UTC')->setTimezone(AuditLogService::TIMEZONE)->format('Y-m-d H:i'); // stored in UTC, shown in local time as the audit log does
                $row->updated_by = (string) $row->updated_by_name;

                return $row;
            });
    }

    /**
     * The drawer filters: trade, neighbourhood and currency (the values are the names/codes the rows show).
     *
     * @param  array{trade?: list<string>, neighbourhood?: list<string>, currency?: list<string>}  $filters
     */
    public function narrow(Collection $rows, array $filters): Collection
    {
        $trade = array_map('strval', $filters['trade'] ?? []);
        $hood = array_map('strval', $filters['neighbourhood'] ?? []);
        $currency = array_map('strval', $filters['currency'] ?? []);

        return $rows->filter(fn ($r) => ($trade === [] || in_array($r->trade, $trade, true))
            && ($hood === [] || in_array($r->neighbourhood, $hood, true))
            && ($currency === [] || in_array((string) $r->currency, $currency, true)))->values();
    }

    /** Orders the rows by a column; an unknown column keeps the project number order. Rows without a value go last either way. */
    public function sorted(Collection $rows, string $sort, string $dir): Collection
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : 'number';
        $dir = $dir === 'asc' || $dir === 'desc' ? $dir : self::SORTS[$sort];
        $key = fn ($r) => match ($sort) {
            'number' => [$r->city_code, (int) $r->project_number],
            'owner' => mb_strtolower($r->owner),
            'trade' => mb_strtolower($r->trade),
            'neighbourhood' => mb_strtolower($r->neighbourhood),
            'city' => $r->city_code,
            'score' => (float) $r->score,
            'status' => (int) array_search($r->status, array_reverse(self::STATUSES), true),
            'profit' => (float) $r->profit,
            'currency' => (string) $r->currency,
            'version' => (string) $r->rules_version,
            'updated' => (string) $r->updated_at,
            default => mb_strtolower($r->updated_by),
        };
        $empty = fn ($r) => in_array($sort, ['score', 'status', 'profit'], true) && $r->score === null;
        [$blank, $full] = $rows->partition($empty);
        $full = $full->sortBy(fn ($r) => $key($r), SORT_REGULAR, $dir === 'desc')->values();

        return $full->concat($blank->sortBy(fn ($r) => $key($r), SORT_REGULAR)->values())->values();
    }

    /** @return array<string, string> the distinct non-empty values of one row property, as a filter's choices */
    public function options(Collection $rows, string $property): array
    {
        $values = $rows->pluck($property)->map(fn ($v) => (string) $v)->filter(fn ($v) => $v !== '')->unique()->sort()->values()->all();

        return array_combine($values, $values);
    }
}
