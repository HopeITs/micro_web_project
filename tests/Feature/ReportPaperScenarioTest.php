<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\ReportsPage;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportItemWords;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Saved\ReportStore;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.4: the reports screen (a new report, saved ones, start from scratch, ready questions by subject) and one report as a paper: a
 * number opens the list it counts, each result says what it counts and carries the person's comment.
 */
class ReportPaperScenarioTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->signIn($this->admin);
    }

    private function signIn(WebAccount $account): void
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function table(array $data, array $item = []): array
    {
        return ['type' => 'table', 'title' => 'x', 'data' => ['source' => 'projects', 'measures' => [['type' => 'count']], ...$data], ...$item];
    }

    /** Opens the list behind every linked number of an item and compares the counts; answers how many links there were. */
    private function assertNumbersOpenTheirLists(array $item, array $params, string $about): int
    {
        $output = app(ReportOutput::class);
        $html = $output->screenHtml($this->admin, $output->preview($this->admin, $params, [['type' => 'page', 'title' => 'x', 'items' => [$item]]], 'ar', 'x'));
        preg_match_all('~<a class="rd-open" href="([^"]+)"><bdi[^>]*>([^<]+)</bdi></a>~', $html, $links, PREG_SET_ORDER);
        $seen = [];
        foreach ($links as [, $url, $text]) {
            $url = html_entity_decode($url);
            $number = (int) str_replace(',', '', $text);
            if (! isset($seen[$url])) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $this->assertSame($number, Livewire::withQueryParams($query)->test(ExplorePage::class)->viewData('rowsPage')->total(), $about.': '.urldecode($url));
                Livewire::withQueryParams([]);
            }
            $this->assertSame($seen[$url] ?? $number, $number, $about);
            $seen[$url] = $number;
        }

        return count($links);
    }

    public function test_every_linked_number_opens_a_list_of_the_same_count(): void
    {
        [$first, $second] = DB::table('cities')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $funded = [['field' => 'funded', 'op' => 'in', 'values' => ['funded']]];
        $state = array_key_first(DatasetRegistry::find('projects')->field('state')->options());
        $years = ['cities' => [$first, $second], 'year_from' => 2020, 'year_to' => 2024];
        $cases = [
            'state by city' => [$this->table(['rows' => ['field' => 'state'], 'columns' => ['field' => 'city']]), []],
            'some cities and years' => [$this->table(['rows' => ['field' => 'project_type'], 'columns' => ['field' => 'city'], 'filters' => $funded]), $years],
            'by year' => [$this->table(['rows' => ['field' => 'request_date', 'grain' => 'year']]), $years],
            'rows within rows, conditions' => [$this->table(['rows' => ['field' => 'city'], 'subrows' => [['field' => 'sex']],
                'where' => ['join' => 'and', 'groups' => [['join' => 'or', 'items' => [['field' => 'state', 'op' => 'in', 'values' => [(string) $state]], ['field' => 'sex', 'op' => 'in', 'values' => ['female']]]]]]]), []],
            'people in some cities' => [$this->table(['source' => 'people', 'rows' => ['field' => 'sex']]), ['cities' => [$first]]],
            'numbers' => [['type' => 'cards', 'data' => ['source' => 'projects', 'rows' => ['field' => 'city'], 'measures' => [['type' => 'count']]]], []],
        ];
        foreach ($cases as $about => [$item, $params]) {
            $this->assertGreaterThan(0, $this->assertNumbersOpenTheirLists($item, $params, $about), $about);
        }
        // The ready city report: whatever is linked is right.
        $links = 0;
        foreach (ReportTemplates::make('city_statistical', 'ar')['pages'] as $p => $page) {
            foreach ($page['items'] ?? [] as $j => $item) {
                if (in_array($item['type'], ['table', 'cards'], true) && isset($item['data']) && array_diff(array_column($item['data']['measures'], 'type'), ['count', 'share', 'filled', 'empty', 'persons', 'families', 'distinct']) === []) {
                    $links += $this->assertNumbersOpenTheirLists($item, ['cities' => [$first]], "city report {$p}.{$j}");
                }
            }
        }
        $this->assertGreaterThan(20, $links);
    }

    public function test_a_number_no_list_can_show_exactly_is_not_a_link_and_files_have_none(): void
    {
        $years = ['year_from' => 2023, 'year_to' => 2023];
        foreach ([
            'people counted once' => [$this->table(['rows' => ['field' => 'city'], 'measures' => [['type' => 'persons']]]), []],
            'years on people' => [$this->table(['source' => 'people', 'rows' => ['field' => 'sex']]), $years],
        ] as $about => [$item, $params]) {
            $this->assertSame(0, $this->assertNumbersOpenTheirLists($item, $params, $about), $about);
        }
        $report = app(ReportStore::class)->create($this->admin, 'تقرير', 'blank', [], [['type' => 'page', 'title' => 'x', 'items' => [$this->table(['rows' => ['field' => 'state']])]]]);
        $this->assertStringNotContainsString('rd-open', $this->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $report->id, 'format' => 'print']))->assertOk()->getContent());
    }

    public function test_the_start_shows_saved_reports_only_when_there_are_any_and_one_primary_button(): void
    {
        $page = Livewire::test(ReportsPage::class)->assertSee(__('reports_page.start.blank'))->assertDontSee(__('reports_page.saved_reports'))
            ->assertSee(__('reports_page.scratch'))->assertSee(__('reports_page.or_question'))->assertSee('data-ready-report', false)
            ->assertSee(route('ready-reports', ['locale' => 'ar', 'section' => 'finance']), false);
        $this->assertSame(1, substr_count($page->html(), 'hc-btn-primary'));
        $page->call('startTemplate', 'city_statistical');
        Livewire::test(ReportsPage::class)->assertSee(__('reports_page.saved_reports'))->assertSee(__('report_templates.city_statistical.name'));

        // Only the subjects the account reads.
        $this->signIn(WebAccount::where('username', 'role.guest')->firstOrFail());
        Livewire::test(ReportsPage::class)->assertDontSee('/ready/finance', false)->assertDontSee('/ready/visits', false)->assertSee('/ready/requests', false);
    }

    public function test_start_from_scratch_opens_the_list_or_the_statistics_or_adds_to_the_open_report(): void
    {
        $page = Livewire::test(ReportsPage::class)->set('scratchSource', 'people')->set('scratchBy', 'sex');
        $page->call('startScratch')->assertRedirect(route('analyze', ['locale' => 'ar', 'ds' => 'people', 'rows' => 'sex']));
        $page->set('scratchShow', 'list')->call('startScratch')->assertRedirect(route('explore.index', ['locale' => 'ar', 'ds' => 'people', 's' => 'people']));
        // A field of another source, or one that may not be used, is replaced by a proper one; an unknown source opens nothing.
        Livewire::test(ReportsPage::class)->set('scratchBy', 'national_number')->call('startScratch')->assertSet('scratchBy', fn ($by) => $by !== 'national_number');
        Livewire::test(ReportsPage::class)->set('scratchSource', 'nothing')->assertSet('scratchSource', 'projects');

        $open = Livewire::test(ReportsPage::class)->call('startTemplate', 'blank')->assertSee(__('reports_page.first_result'))
            ->set('scratchSource', 'projects')->set('scratchShow', 'numbers')->set('scratchBy', 'request_date')->call('startScratch')->assertNoRedirect()->assertSet('error', null);
        $item = collect(Report::query()->findOrFail($open->get('reportId'))->pages)->last()['items'][0];
        $this->assertSame(['source' => 'projects', 'rows' => ['field' => 'request_date', 'grain' => 'year'], 'measures' => [['type' => 'count']]], $item['data']);
    }

    public function test_a_result_moves_and_goes_with_its_comment_and_pages_are_dragged(): void
    {
        $a = $this->table(['rows' => ['field' => 'state']], ['title' => 'أ']);
        $b = $this->table(['rows' => ['field' => 'city']], ['title' => 'ب']);
        $report = app(ReportStore::class)->create($this->admin, 'تقرير', 'blank', [], [['type' => 'page', 'title' => 'ص', 'items' => [$a, $b]], ['type' => 'page', 'title' => 'ثانية', 'items' => []]]);
        $page = Livewire::withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class);
        Livewire::withQueryParams([]);
        $shapes = fn () => array_map(fn ($i) => $i['title'] ?? $i['text'], $report->fresh()->pages[0]['items']);
        $page->call('setComment', 0, 0, "سطر\nآخر")->assertSee('سطر آخر')->assertSet('dirty', false);
        $this->assertSame(['أ', 'سطر آخر', 'ب'], $shapes());
        $page->call('moveItem', 0, 1, 0);
        $this->assertSame(['ب', 'أ', 'سطر آخر'], $shapes());
        $page->call('moveItem', 0, 1, 0);
        $this->assertSame(['أ', 'سطر آخر', 'ب'], $shapes());
        $page->call('moveItem', 2, -1, 0);
        $this->assertSame(['ب', 'أ', 'سطر آخر'], $shapes());
        $page->call('removeItem', 1, 0);
        $this->assertSame(['ب'], $shapes());

        $page->call('reorder', [1, 0]);
        $this->assertSame(['ثانية', 'ص'], array_column($report->fresh()->pages, 'title'));
        $page->call('reorder', [0, 0])->call('reorder', [1, 0], 0); // not an order; an order of an earlier drawing
        $this->assertSame(['ثانية', 'ص'], array_column($report->fresh()->pages, 'title'));

        // A reader sees the comment and no tools.
        $page->call('setComment', 1, 0, 'ملاحظة');
        app(ReportStore::class)->share($this->admin, $report->id);
        $this->signIn(WebAccount::where('username', 'role.guest')->firstOrFail());
        Livewire::withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)->assertSee('ملاحظة')->assertDontSee('data-comment', false)
            ->call('setComment', 1, 0, 'تغيير')->call('reorder', [1, 0]);
        $this->assertSame(['ثانية', 'ص'], array_column($report->fresh()->pages, 'title'));
        $this->assertStringNotContainsString('تغيير', json_encode($report->fresh()->pages, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_sentence_says_what_is_counted_and_its_conditions(): void
    {
        $data = $this->table(['rows' => ['field' => 'city'], 'columns' => ['field' => 'state'], 'filters' => [['field' => 'sex', 'op' => 'in', 'values' => ['female']]]])['data'];
        app()->setLocale('en');
        $said = ReportItemWords::sentence($data);
        $this->assertStringContainsString('by City, then State', $said);
        $this->assertStringContainsString('Only: ', $said);
        $this->assertSame('', ReportItemWords::sentence(['source' => 'nothing']));
    }
}
