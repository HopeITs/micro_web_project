<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\StatisticsService;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X4 W2b: the statistics page's 15 axes live in the workspace as fields of the projects source. For every axis, every bucket's count of
 * all projects and of funded projects in the workspace equals StatisticsService::axis() (the desktop's Statistics_Form), so the
 * Statistics tab can be retired without a single number changing. The invented data gets loans in two currencies, owners with a
 * parish, a marital status and a birth date, partnerships and closed projects, so every bucket kind is exercised.
 */
class StatisticsInWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->varyTheData();
    }

    /** Spread values over every axis kind: partnership counts, owner parishes, loans in USD and SYP with or without a rate, closed projects. */
    private function varyTheData(): void
    {
        $parishes = DB::table('parishes')->pluck('id')->all();
        $closed = DB::table('project_states')->where('name_en', 'Closed')->value('id');
        foreach (DB::table('projects')->orderBy('id')->get(['id']) as $i => $p) {
            DB::table('projects')->where('id', $p->id)->update(['partnership' => $i % 4 === 0 ? 2 : ($i % 9 === 0 ? 0 : 1)]);
            $owner = DB::table('project_applicants')->where('project_id', $p->id)->orderBy('id')->value('person_id');
            if ($owner !== null && $parishes !== []) {
                DB::table('people')->where('id', $owner)->update(['parish_id' => $i % 5 === 0 ? null : $parishes[$i % count($parishes)]]);
            }
        }
        foreach (DB::table('loans')->orderBy('id')->get(['id', 'project_id']) as $i => $loan) {
            DB::table('loans')->where('id', $loan->id)->update(match ($i % 4) {
                0 => ['currency' => 'USD', 'amount' => 500 + 1500 * ($i % 5)],
                1 => ['currency' => 'SYP', 'amount' => 30000000, 'exchange_rate' => 13000],
                2 => ['currency' => 'SYP', 'amount' => 9000000, 'exchange_rate' => null],
                default => ['currency' => 'SYP', 'amount' => 90000000, 'exchange_rate' => 12500],
            });
            if ($i % 6 === 0 && $closed !== null) {
                DB::table('project_state_history')->where('project_id', $loan->project_id)->where('is_current', true)
                    ->update(['project_state_id' => $closed, 'changed_on' => now()->subMonths(5)->toDateString()]);
            }
        }
    }

    /** @return array<string, array{all: int, funded: int}> bucket => counts in the workspace ('' = not set, the statistics page's "none") */
    private function workspace(WebAccount $admin, string $field, string $grain): array
    {
        $dataset = DatasetRegistry::find('projects');
        $spec = new ReportSpec($field, $grain === '' ? null : $grain, 'funded', null, 'count', null, new QuerySpec);
        $result = app(ReportQuery::class)->run($admin, $dataset, $spec);
        $out = [];
        foreach ($result->slices[0]['cells'] ?? [] as $row => $cells) {
            $all = array_sum(array_map(fn ($c) => $c['n'], $cells));
            $out[(string) $row] = ['all' => $all, 'funded' => (int) ($cells['funded']['n'] ?? 0)];
        }

        return $out;
    }

    public function test_every_axis_gives_the_statistics_page_numbers(): void
    {
        $admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($admin);
        $this->assertCount(15, ExplorePresets::AXIS_FIELDS);
        $this->assertSame(array_keys(StatisticsService::AXES), array_keys(ExplorePresets::AXIS_FIELDS));

        foreach (ExplorePresets::AXIS_FIELDS as $axis => [$field, $grain]) {
            $stats = app(StatisticsService::class)->axis($admin, $axis, []);
            $mine = $this->workspace($admin, $field, $grain);
            $checked = 0;
            foreach ($stats['rows'] as $row) {
                $key = $row['key'] === 'none' ? '' : $row['key'];
                $total = array_sum($row['counts']);
                if ($total === 0) {
                    continue;
                }
                $checked++;
                if ($axis === 'sustainability') {
                    // ongoing + closed: every project on the axis (the others have no value there)
                    $this->assertSame($row['counts']['ongoing'] + $row['counts']['closed'], $mine[$key]['all'] ?? 0, "{$axis}/{$key}");
                } else {
                    $this->assertSame($row['counts']['all'], $mine[$key]['all'] ?? 0, "{$axis}/{$key} all");
                    if (isset($row['counts']['funded'])) {
                        $this->assertSame($row['counts']['funded'], $mine[$key]['funded'] ?? 0, "{$axis}/{$key} funded");
                    }
                }
            }
            $this->assertGreaterThan(0, $checked, "{$axis} has data");
            // Nothing in the workspace that the statistics page does not count (apart from the "not set" row of the loan axes).
            $statsKeys = array_map(fn ($r) => $r['key'] === 'none' ? '' : $r['key'], array_filter($stats['rows'], fn ($r) => array_sum($r['counts']) > 0));
            foreach (array_keys($mine) as $key) {
                if ($key === '' && in_array($axis, ['fund_year', 'fund_amount', 'sustainability'], true)) {
                    continue;
                }
                $this->assertContains((string) $key, array_map('strval', $statsKeys), "{$axis}: workspace bucket {$key}");
            }
        }
    }

    public function test_largest_first_and_top_n_keep_every_total(): void
    {
        $admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($admin);
        $spec = new ReportSpec('category', null, 'city', null, 'count', null, new QuerySpec);
        $plain = app(ReportQuery::class)->run($admin, DatasetRegistry::find('projects'), $spec);
        $sorted = $plain->ordered('desc', 0)->pivot();
        $totals = array_map(fn ($r) => $r['total'], $sorted['rows']);
        $copy = $totals;
        rsort($copy);
        $this->assertSame($copy, $totals, 'largest first');

        $top = $plain->ordered('default', 5)->pivot();
        $this->assertCount(min(6, count($plain->pivot()['rows'])), $top['rows']);
        $this->assertSame(ReportResult::OTHERS, end($top['rows'])['key']);
        $this->assertEquals($plain->pivot()['grand'], $top['grand'], 'the others row keeps the grand total');
        $this->assertEquals($plain->pivot()['colTotals'], $top['colTotals']);
        $this->assertEquals(array_sum(array_column($plain->pivot()['rows'], 'total')), array_sum(array_column($top['rows'], 'total')));
    }

    public function test_the_axes_are_one_click_questions_on_projects(): void
    {
        $this->assertCount(15, ExplorePresets::axes('projects'));
        $this->assertSame([], ExplorePresets::axes('people'));
        $dataset = DatasetRegistry::find('projects');
        foreach (ExplorePresets::axes('projects') as $preset) {
            $this->assertNotNull(ExplorePresets::find('projects', $preset['key']));
            $spec = new ReportSpec($preset['rows'], $preset['rowGrain'] ?: null, $preset['columns'] ?: null, null, 'count', null, new QuerySpec);
            $this->assertSame([], $spec->errors($dataset), $preset['key']);
            $this->assertNotSame('statistics.axes.'.$preset['axis'], __('statistics.axes.'.$preset['axis']));
        }
    }
}
