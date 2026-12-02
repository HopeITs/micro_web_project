<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Search\SearchService;
use App\Services\Reports\StatisticsService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * M4.17-C user scenarios: every axis counts each project once and equals a direct query on the seeded data, the funded series follows the
 * state keys, filters apply to every axis, a one-city account never sees another city, a guest is refused, the export is token based,
 * authorised and audited.
 *
 * Filter bar and reports (25 November 2026): "is none of" is the complement of "is one of"; the count beside a value is what ticking it
 * gives; cross tables add up to the single axis; top N plus others is everything; a pressed bar filters to exactly its number; the page
 * checks every value; the export follows the view; saved views keep keys only.
 */
class StatisticsScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function custom(string $name, array $capabilities, array $cities): WebAccount
    {
        $provisioner = app(AccountProvisioner::class);
        $account = $provisioner->createPlain($name, $name.'@hcsyria.org', Hash::make('a-long-test-password'), 'test:statistics');
        foreach ($cities as $city) {
            foreach ($capabilities as $capability) {
                $provisioner->grant($account, $city, $capability, 'test:statistics');
            }
        }
        DB::table('web_accounts')->where('id', $account->id)->update(['password_hash' => Hash::make('a-long-test-password'), 'password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    private function stats(string $axis, array $state = []): array
    {
        return app(StatisticsService::class)->axis(auth()->user(), $axis, $state);
    }

    /** Projects with a state in force, optionally in a city and in the given state names. */
    private function direct(?int $city = null, ?array $states = null): int
    {
        $q = DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->join('project_states as s', 's.id', '=', 'h.project_state_id')->whereNull('p.deleted_at');
        $city !== null && $q->where('p.city_id', $city);
        $states !== null && $q->whereIn('s.name_en', $states);

        return (int) $q->distinct()->count('p.id');
    }

    public function test_every_axis_counts_each_project_once_and_status_equals_a_direct_query(): void
    {
        $this->as('role.administrator');
        $all = $this->direct();
        $this->assertGreaterThan(0, $all);
        foreach (['status', 'fund_type', 'project_type', 'subtype', 'category', 'subcategory', 'partnership', 'parish', 'sex', 'marital', 'age'] as $axis) {
            $result = $this->stats($axis);
            $this->assertSame($all, $result['totals']['all'], "$axis lists every project once");
            $this->assertSame(['all', 'funded'], $result['series']);
        }
        $status = $this->stats('status');
        $this->assertSame($this->direct(null, StatisticsService::FUNDED), $status['totals']['funded']);
        foreach ($status['rows'] as $row) {
            $name = DB::table('project_states')->where('id', (int) $row['key'])->value('name_en');
            $this->assertSame($this->direct(null, [$name]), $row['counts']['all'], $name);
            $this->assertSame(in_array($name, StatisticsService::FUNDED, true) ? $row['counts']['all'] : 0, $row['counts']['funded'], $name);
        }
        // Computed axes run and never exceed the projects.
        foreach (['donor', 'fund_year', 'fund_amount', 'sustainability'] as $axis) {
            $result = $this->stats($axis);
            $this->assertLessThanOrEqual($all, array_sum($result['totals']), $axis);
        }
        $loans = (int) DB::table('loans')->whereNull('deleted_at')->distinct()->count('project_id');
        $this->assertSame($loans, $this->stats('fund_year')['totals']['all'], 'Fund year counts the projects with a loan.');
        $this->assertSame($loans, $this->stats('fund_amount')['totals']['all']);
    }

    public function test_a_filter_applies_to_every_axis_and_cities_split_the_numbers(): void
    {
        $this->as('role.administrator');
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $hms = (int) DB::table('cities')->where('code', 'HMS')->value('id');
        $one = $this->stats('status', ['cities' => [$dam]]);
        $this->assertSame($this->direct($dam), $one['totals']['all']);
        $this->assertSame([$dam], $one['shown']);
        $both = $this->stats('project_type', ['cities' => [$dam, $hms]]);
        $this->assertSame($this->direct($dam) + $this->direct($hms), $both['totals']['all']);
        $perCity = [0, 0];
        foreach ($both['rows'] as $row) {
            $perCity[0] += $row['by_city'][$dam] ?? 0;
            $perCity[1] += $row['by_city'][$hms] ?? 0;
        }
        $this->assertSame([$this->direct($dam), $this->direct($hms)], $perCity);

        // A state filter narrows every axis to those projects.
        $waiting = (int) DB::table('project_states')->where('name_en', 'Waiting')->value('id');
        $expected = DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->where('project_state_id', $waiting)->distinct()->count('project_id');
        foreach (['status', 'category', 'sex', 'age', 'partnership'] as $axis) {
            $this->assertSame($expected, $this->stats($axis, ['status' => [$waiting]])['totals']['all'], $axis);
        }
        // Request year applies on every axis, including those that once skipped it.
        $year = (int) substr((string) DB::table('projects')->whereNotNull('request_date')->orderBy('id')->value('request_date'), 0, 4);
        $inYear = (int) DB::table('projects')->whereNull('deleted_at')->where('request_date', '>=', "$year-01-01")->where('request_date', '<', ($year + 1).'-01-01')->count();
        $this->assertSame($inYear, $this->stats('status', ['request_year' => [$year]])['totals']['all']);
        $this->assertLessThanOrEqual($inYear, $this->stats('donor', ['request_year' => [$year]])['totals']['all']);
    }

    /** The applications search's project counter for a filter set. */
    private function searched(array $filters): int
    {
        return app(SearchService::class)->page(auth()->user(), 'applications', $filters)['total'];
    }

    private function facets(string $key, array $filters = []): array
    {
        return app(StatisticsService::class)->facetCounts(auth()->user(), $key, $filters);
    }

    private function state(string $name): int
    {
        return (int) DB::table('project_states')->where('name_en', $name)->value('id');
    }

    /** The seeded loans have no rate; give some of them one, so the amount buckets and the USD filter have values. */
    private function priceSomeLoans(): void
    {
        foreach (DB::table('loans')->orderBy('id')->limit(40)->pluck('id') as $i => $id) {
            DB::table('loans')->where('id', $id)->update(['currency' => 'SYP', 'amount' => 15000 * (($i % 8) * 1000 + 500), 'exchange_rate' => 15000]);
        }
    }

    public function test_excluding_values_is_the_exact_complement_of_including_them(): void
    {
        $this->as('role.administrator');
        // Projects without a value must stay when a value is excluded.
        $some = DB::table('projects')->orderBy('id')->limit(7)->pluck('id');
        DB::table('projects')->whereIn('id', $some)->update(['fund_type_id' => null, 'request_date' => null]);
        $all = $this->direct();
        foreach (['status', 'fund_type', 'project_type', 'subtype', 'category', 'subcategory', 'career', 'donor', 'donor_group', 'parish', 'sex', 'marital', 'age', 'home_street', 'project_street', 'request_year', 'fund_year'] as $key) {
            $counts = array_filter($this->facets($key));
            if ($counts === []) {
                continue;
            }
            $values = array_slice(array_keys($counts), 0, 2);
            $in = $this->stats('status', [$key => $values])['totals']['all'];
            $out = $this->stats('status', [$key => $values, 'not' => [$key]])['totals']['all'];
            $this->assertGreaterThan(0, $in, $key);
            $this->assertSame($all, $in + $out, "$key: include and exclude cover every project exactly once");
        }
        $fund = (int) array_key_first($this->facets('fund_type'));
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->where(fn ($q) => $q->where('fund_type_id', '<>', $fund)->orWhereNull('fund_type_id'))->count(),
            $this->stats('status', ['fund_type' => [$fund], 'not' => ['fund_type']])['totals']['all']);
        // "Exclude" without a value, or for a key that cannot be excluded, is dropped.
        $this->assertSame([], ProjectReportFilters::clean(['not' => ['fund_type', 'q', 'partnership', ['x']]])['not']);
    }

    public function test_the_count_beside_a_value_is_what_ticking_it_gives_under_the_other_filters(): void
    {
        $this->as('role.administrator');
        $this->priceSomeLoans();
        $year = (int) substr((string) DB::table('projects')->orderBy('id')->value('request_date'), 0, 4);
        $base = ['sex' => ['female'], 'request_year' => [$year], 'usd_from' => ''];
        $checked = 0;
        foreach (['status', 'fund_type', 'project_type', 'category', 'career', 'donor', 'parish', 'marital', 'age', 'sex', 'request_year', 'fund_year'] as $key) {
            $counts = $this->facets($key, $base);
            foreach (array_slice($counts, 0, 3, true) as $value => $count) {
                $this->assertSame($count, $this->stats('status', [$key => [$value]] + $base)['totals']['all'], "$key = $value");
                $checked++;
            }
        }
        $this->assertGreaterThan(20, $checked);
        $partnership = $this->facets('partnership', $base);
        foreach (['individual', 'partnership'] as $value) {
            $this->assertSame($partnership[$value], $this->stats('status', ['partnership' => $value] + $base)['totals']['all'], $value);
        }
        // A one-city account counts its own city only, whatever the address asks for.
        $hms = (int) DB::table('cities')->where('code', 'HMS')->value('id');
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $this->custom('stats.facets', ['applications.view'], [$hms]);
        $this->assertSame($this->direct($hms), array_sum($this->facets('status', ['cities' => [$dam]])));
    }

    public function test_the_headline_numbers_and_every_cross_table_add_up(): void
    {
        $this->as('role.administrator');
        $this->priceSomeLoans();
        $summary = app(StatisticsService::class)->summary(auth()->user(), []);
        $this->assertSame($this->direct(), $summary['all']);
        $this->assertSame($this->direct(null, StatisticsService::FUNDED), $summary['funded']);
        $this->assertSame($this->direct(null, StatisticsService::ONGOING), $summary['ongoing']);
        $this->assertSame($this->direct(null, StatisticsService::CLOSED), $summary['closed']);

        $statistics = app(StatisticsService::class);
        $pairs = [['status', 'city'], ['category', 'sex'], ['project_type', 'fund_year'], ['age', 'sex'], ['sustainability', 'city'], ['fund_year', 'fund_type'], ['donor', 'status'],
            ['fund_amount', 'age'], ['sex', 'fund_amount'], ['parish', 'sustainability'], ['partnership', 'marital']];
        foreach ($pairs as [$axis, $by]) {
            $plain = $this->stats($axis);
            $crossed = $statistics->axis(auth()->user(), $axis, [], false, $by);
            $this->assertSame($plain['totals'], $crossed['totals'], "$axis x $by keeps the totals of the single axis");
            $this->assertSame(array_column($plain['rows'], 'counts'), array_column($crossed['rows'], 'counts'), "$axis x $by keeps every row");
            foreach ($crossed['rows'] as $row) {
                foreach ($crossed['series'] as $series) {
                    $this->assertSame($row['counts'][$series], array_sum(array_map(fn ($cell) => $cell[$series] ?? 0, $row['cells'])), "$axis x $by row {$row['key']} $series adds up");
                }
            }
            $shaped = $statistics->shape($crossed);
            $this->assertSame($shaped['total'], array_sum($shaped['column_totals']), "$axis x $by columns add up");
            $this->assertSame($shaped['total'], array_sum(array_column($shaped['rows'], 'value')));
        }
        // One cell against a direct query: the owners of a sex in a category.
        $cell = $statistics->shape($statistics->axis(auth()->user(), 'category', [], false, 'sex'));
        $row = collect($cell['rows'])->first(fn ($r) => ($r['values']['female'] ?? 0) > 0);
        $this->assertSame(DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->join('people as pe', 'pe.id', '=', 'a.person_id')
            ->where('a.role', 'مستفيد')->where('pe.sex', 'female')->where('p.project_category_id', (int) $row['key'])->whereNull('p.deleted_at')->count(), $row['values']['female']);
        // Projects without a loan have their own column when the second axis is a loan axis.
        $withLoan = DB::table('loans')->whereNull('deleted_at')->distinct()->count('project_id');
        $byYear = $statistics->shape($statistics->axis(auth()->user(), 'project_type', [], false, 'fund_year'));
        $this->assertSame($this->direct() - $withLoan, $byYear['column_totals']['na']);
        // An axis cannot be crossed with itself or with an unknown one.
        $this->assertNull($statistics->axis(auth()->user(), 'status', [], false, 'status')['by']);
        $this->assertNull($statistics->axis(auth()->user(), 'status', [], false, 'x" or 1')['by']);
    }

    public function test_order_largest_n_with_others_and_the_funded_view_never_change_the_numbers(): void
    {
        $this->as('role.administrator');
        $statistics = app(StatisticsService::class);
        $raw = $this->stats('category');
        $full = $statistics->shape($raw);
        $this->assertGreaterThan(5, count(array_filter($full['rows'], fn ($r) => $r['value'] > 0)), 'The seeded data has enough categories.');
        $top = $statistics->shape($raw, ['top' => 5, 'sort' => 'desc']);
        $this->assertLessThanOrEqual(6, count($top['rows']));
        $this->assertSame($full['total'], array_sum(array_column($top['rows'], 'value')), 'Top 5 plus the others is everything.');
        $last = end($top['rows']);
        $this->assertTrue($last['other']);
        $values = array_column(array_slice($top['rows'], 0, 5), 'value');
        $sorted = $values;
        rsort($sorted);
        $this->assertSame($sorted, $values);
        $this->assertSame($sorted, array_slice(collect($full['rows'])->pluck('value')->sortDesc()->values()->all(), 0, 5), 'They are the five largest.');
        foreach (array_keys($full['city_totals']) as $city) {
            $this->assertSame($full['city_totals'][$city], array_sum(array_map(fn ($r) => $r['per_city'][$city] ?? 0, $top['rows'])));
        }
        $funded = $statistics->shape($raw, ['show' => 'funded', 'nozero' => true]);
        $this->assertSame(['funded'], $funded['visible']);
        $this->assertSame($raw['totals']['funded'], array_sum(array_column($funded['rows'], 'value')));
        $this->assertNotContains(0, array_column($funded['rows'], 'value'));
        $asc = array_column($statistics->shape($raw, ['sort' => 'asc'])['rows'], 'value');
        $copy = $asc;
        sort($copy);
        $this->assertSame($copy, $asc);
        $this->assertCount(count($full['rows']), $statistics->shape($raw, ['top' => 7, 'sort' => 'evil'])['rows'], 'Unlisted view values are ignored.');
    }

    public function test_a_pressed_bar_filters_to_exactly_its_number_and_the_search_agrees(): void
    {
        $this->as('role.administrator');
        $this->priceSomeLoans();
        $checked = [];
        foreach (['status', 'fund_type', 'project_type', 'subtype', 'category', 'subcategory', 'parish', 'sex', 'marital', 'age', 'donor', 'fund_year', 'fund_amount'] as $axis) {
            $series = $this->stats($axis)['series'][0];
            foreach ($this->stats($axis)['rows'] as $row) {
                if ($row['counts'][$series] === 0 || ($narrowed = StatisticsService::narrow([], $axis, $row['key'])) === null) {
                    continue;
                }
                $this->assertSame($row['counts'][$series], $this->stats($axis, $narrowed)['totals'][$series], "$axis {$row['key']} filtered");
                $this->assertSame($row['counts'][$series], $this->searched($narrowed), "$axis {$row['key']} in the search");
                $checked[$axis] = ($checked[$axis] ?? 0) + 1;
                if ($checked[$axis] === 3) {
                    break;
                }
            }
        }
        $this->assertArrayHasKey('fund_amount', $checked);
        $this->assertArrayHasKey('fund_year', $checked);

        // A filter already set is narrowed, never widened; a bucket with no matching filter offers nothing.
        $this->assertSame(['usd_from' => '500', 'usd_to' => '1000'], StatisticsService::narrow(['usd_from' => '500'], 'fund_amount', 'a0'));
        $this->assertSame(['fund_type' => [3]], StatisticsService::narrow(['fund_type' => [3, 4], 'not' => ['fund_type']], 'fund_type', '3'));
        foreach ([['status', 'none'], ['fund_amount', 'norate'], ['sustainability', 'y0'], ['partnership', '1'], ['partnership', '2'], ['sex', 'robot'], ['status', '1 or 1']] as [$axis, $key]) {
            $this->assertNull(StatisticsService::narrow([], $axis, $key), "$axis $key");
        }
        // The funded numbers lead to the funded states only, inside a state filter already chosen.
        $statistics = app(StatisticsService::class);
        $funded = $statistics->narrowSeries([], 'funded');
        $this->assertSame($this->direct(null, StatisticsService::FUNDED), $this->searched($funded));
        $this->assertNull($statistics->narrowSeries(['status' => [$this->state('Waiting')]], 'funded'));
        $this->assertNotContains($this->state('Financed'), $statistics->narrowSeries(['status' => [$this->state('Financed')], 'not' => ['status']], 'funded')['status']);
    }
}
