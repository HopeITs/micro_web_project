<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ProjectReportFilters;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use App\Support\Datasets\SearchTerms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * X7 T12c: the list of all executive files of the cities where the account reads them (applications.view + executive_files.view, the same
 * rule as the per-project page, ExecutiveFileService::project). One row per file; the expiry date is the current date plus the months
 * (.NET AddMonths, ExecutiveFileService::expiry) so the status, the sort and the year filter are worked out in PHP, not in SQL: the number
 * of executive files is small, and the two databases disagree on month arithmetic. The beneficiary's national number and mobile are never read here.
 *
 * Status: expired (expiry before today), soon (within EXPIRY_DAYS, as the desk tile), valid, or incomplete (no current date or months).
 */
final class ExecutiveFilesList
{
    public const STATUSES = ['expired', 'soon', 'valid', 'incomplete'];

    public const SORTS = ['number' => 'asc', 'beneficiary' => 'asc', 'city' => 'asc', 'file' => 'asc', 'impound' => 'asc', 'begin' => 'desc', 'current' => 'desc', 'months' => 'desc', 'expiry' => 'asc'];

    public const PER_PAGE = [20, 50, 100];

    public const EXPIRY_DAYS = 30;

    public function __construct(private AccountAccess $access) {}

    /** The cities where the account may open the list, inside the active city context. @return Collection<int, object> */
    public function cities(WebAccount $account): Collection
    {
        $cities = $this->access->citiesWithAll($account, ['applications.view', 'executive_files.view']);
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
        $query = DB::table('executive_files as ef')->whereNull('ef.deleted_at')->whereIn('ef.city_id', $cities === [] ? [0] : $cities)
            ->join('projects as pr', fn ($j) => $j->on('pr.id', '=', 'ef.project_id')->whereNull('pr.deleted_at'))
            ->join('cities as ci', 'ci.id', '=', 'ef.city_id')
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
                                foreach (['bp.first_name', 'bp.father_name', 'bp.last_name', 'ef.file_number'] as $column) {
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

    /** @return Collection<int, object> every file of the cities that matches the search, with its expiry and status (no tab or filter yet) */
    public function all(array $cities, string $search, ?int $project = null): Collection
    {
        $today = CarbonImmutable::today();
        $soon = $today->addDays(self::EXPIRY_DAYS)->toDateString();
        $now = $today->toDateString();

        return $this->base($cities, $search)->when($project !== null, fn (Builder $q) => $q->where('pr.id', $project))->get(['ef.id', 'ef.project_id', 'ef.city_id', 'ef.file_number', 'ef.begin_on', 'ef.current_on', 'ef.impound_on', 'ef.impound_type', 'ef.months',
            'pr.project_number', 'ci.code as city_code', 'ci.name_ar as city_ar', 'ci.name_en as city_en', 'bp.first_name', 'bp.last_name'])
            ->map(function ($row) use ($now, $soon) {
                $row->begin_on = Fields::day($row->begin_on);
                $row->current_on = Fields::day($row->current_on);
                $row->impound_on = Fields::day($row->impound_on);
                $row->expiry = ExecutiveFileService::expiry($row->current_on, $row->months);
                $row->status = $row->expiry === null ? 'incomplete' : ($row->expiry < $now ? 'expired' : ($row->expiry < $soon ? 'soon' : 'valid'));
                $row->beneficiary = trim(($row->first_name ?? '').' '.($row->last_name ?? ''));
                $row->number = ProjectNumberAllocator::display((string) $row->city_code, (int) $row->project_number);
                $row->impound_type = (string) $row->impound_type;

                return $row;
            });
    }

    /**
     * The drawer filters: impound type (values are the types written on the files) and the year of the expiry.
     *
     * @param  array{impound?: list<string>, year?: list<string>}  $filters
     */
    public function narrow(Collection $rows, array $filters): Collection
    {
        $impound = array_map('strval', $filters['impound'] ?? []);
        $year = array_map('strval', $filters['year'] ?? []);

        return $rows->filter(fn ($r) => ($impound === [] || in_array($r->impound_type, $impound, true))
            && ($year === [] || ($r->expiry !== null && in_array(substr($r->expiry, 0, 4), $year, true))))->values();
    }

    /** Orders the rows by a column; an unknown column keeps the project number order. */
    public function sorted(Collection $rows, string $sort, string $dir): Collection
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : 'number';
        $dir = $dir === 'asc' || $dir === 'desc' ? $dir : self::SORTS[$sort];
        $key = fn ($r) => match ($sort) {
            'number' => [$r->city_code, (int) $r->project_number],
            'beneficiary' => mb_strtolower($r->beneficiary),
            'city' => $r->city_code,
            'file' => mb_strtolower((string) $r->file_number),
            'impound' => mb_strtolower($r->impound_type),
            'begin' => (string) $r->begin_on,
            'current' => (string) $r->current_on,
            'months' => (int) $r->months,
            default => (string) $r->expiry,
        };
        // Rows without a value go last whichever way the column is sorted.
        $empty = fn ($r) => match ($sort) {
            'begin' => $r->begin_on === '', 'current' => $r->current_on === '', 'expiry' => $r->expiry === null, 'months' => $r->months === null, default => false,
        };
        [$blank, $full] = $rows->partition($empty);
        $full = $full->sortBy(fn ($r) => $key($r), SORT_REGULAR, $dir === 'desc')->values();

        return $full->concat($blank->sortBy(fn ($r) => $key($r), SORT_REGULAR)->values())->values();
    }

    /** @return array<string, string> the impound types written on the files of the cities (value => value) */
    public function impoundOptions(array $cities): array
    {
        $types = DB::table('executive_files')->whereNull('deleted_at')->whereIn('city_id', $cities === [] ? [0] : $cities)->whereNotNull('impound_type')->where('impound_type', '!=', '')
            ->distinct()->orderBy('impound_type')->pluck('impound_type')->all();

        return array_combine($types, $types);
    }

    /** @return array<string, string> the years of the expiry dates of the rows (year => year) */
    public function yearOptions(Collection $rows): array
    {
        $years = $rows->pluck('expiry')->filter()->map(fn ($d) => substr((string) $d, 0, 4))->unique()->sort()->values()->all();

        return array_combine($years, $years);
    }
}
