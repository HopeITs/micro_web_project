<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\ReportsPage;
use App\Livewire\ReportSummary;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Saved\ReportStore;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X8.5c: "Add to a report" on the data page. A new report starts with the result as its first page; one of the person's own reports
 * gets it as a page at its end; another person's report is refused; an account that may not open the report documents sees no button;
 * the filters and the city scope travel as the report's data definition and parameters, and no personal word reaches the report.
 */
class DataPageAddToReportTest extends TestCase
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
        $this->actingAs($this->admin);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function land($component, array $extra = [])
    {
        $url = (string) $component->effects['redirect'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = Livewire::withQueryParams([...$query, ...$extra])->test(ReportsPage::class);
        Livewire::withQueryParams([]);

        return $page;
    }

    private function make(WebAccount $account, string $name): Report
    {
        return app(ReportStore::class)->create($account, $name, null, [], [['type' => 'page', 'title' => 'p', 'items' => []]]);
    }

    public function test_a_new_report_starts_with_the_result_and_carries_filters_and_cities(): void
    {
        $alp = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $page = Livewire::test(ExplorePage::class)->call('toggleCity', $alp);
        $stage = collect($page->viewData('stageTiles'))->firstWhere(fn ($t) => $t['count'] > 0);
        $page->call('toggleStage', $stage['key'])->set('search', '12345678901')->call('setFilterText', 'beneficiary', 'سامر')->call('addToReport', null);

        $url = (string) $page->effects['redirect'];
        $this->assertStringContainsString('/ar/reports/documents?add=', $url);
        $this->assertStringNotContainsString('r=', $url);
        $landed = $this->land($page);
        $report = Report::query()->where('account_id', $this->admin->id)->sole();
        $this->assertSame($report->id, $landed->get('reportId'));
        $this->assertSame([$alp], $report->params['cities']);

        $pages = array_values(array_filter($report->pages, fn ($p) => $p['type'] === 'page'));
        $this->assertCount(1, $pages);
        [$item, $note] = $pages[0]['items'];
        $this->assertSame('table', $item['type']);
        $this->assertSame('projects', $item['data']['source']);
        $this->assertSame('city', $item['data']['rows']['field']); // several cities: grouped by city
        $this->assertSame('count', $item['data']['measures'][0]['type']);
        $this->assertSame('state', $item['data']['filters'][0]['field']);
        $this->assertSame('note', $note['type']);
        $this->assertStringContainsString(__('reports_page.came_from_data'), $note['text']);
        $this->assertStringStartsWith((string) DatasetRegistry::find('projects')->label(), $pages[0]['title']);
        $this->assertStringNotContainsString('سامر', json_encode($report->pages, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('12345678901', json_encode($report->pages));
        $this->assertStringContainsString(__('reports_page.incoming_added', ['n' => count($report->pages)]), (string) $landed->get('message'));
        $landed->assertDispatched('report-scroll');
    }

    public function test_an_own_report_gets_the_result_as_a_new_last_page_and_it_is_saved(): void
    {
        $mine = $this->make($this->admin, 'تقريري');
        $lock = (int) $mine->lock_version;
        $page = Livewire::test(ExplorePage::class)->call('addToReport', $mine->id);
        $this->assertStringContainsString('r='.$mine->id, (string) $page->effects['redirect']);
        $landed = $this->land($page);
        $fresh = $mine->fresh();
        $this->assertSame(1, Report::query()->count());
        $this->assertGreaterThan($lock, (int) $fresh->lock_version);
        $this->assertSame('table', $fresh->pages[count($fresh->pages) - 1]['items'][0]['type']);
        $this->assertSame($mine->id, $landed->get('reportId'));

        // A second result is a second page after the first.
        $pages = count($fresh->pages);
        $this->land(Livewire::test(ExplorePage::class)->call('addToReport', $mine->id));
        $this->assertCount($pages + 1, $mine->fresh()->pages);
    }

    public function test_someone_elses_report_is_refused_on_the_data_page_and_on_landing(): void
    {
        $other = app(AccountProvisioner::class)->createPlain('other.owner', 'other.owner@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:x');
        app(AccessRoles::class)->assign($other, (int) DB::table('cities')->orderBy('id')->value('id'), 'administrator', 'test:x');
        $theirs = $this->make($other, 'تقريره');
        DB::table('reports')->where('id', $theirs->id)->update(['is_shared' => true]);
        $before = $theirs->fresh()->pages;

        Livewire::test(ExplorePage::class)->call('addToReport', $theirs->id)->assertForbidden();

        // Even a hand-made token that names it does not add anything to it, nor to a new report.
        $mine = $this->make($this->admin, 'تقريري');
        $token = 'abcdefghijklmnop';
        session([ExplorePage::DOCUMENT_KEY => [$token => ['item' => ['type' => 'note', 'text' => 'x'], 'notes' => [], 'report' => $theirs->id]]]);
        Livewire::withQueryParams(['add' => $token, 'r' => (string) $theirs->id])->test(ReportsPage::class)->assertSet('error', __('reports_page.incoming_refused'));
        Livewire::withQueryParams([]);
        $this->assertSame($before, $theirs->fresh()->pages);
        $this->assertSame(1, Report::query()->where('account_id', $this->admin->id)->count());
        $this->assertSame(['p'], [$mine->fresh()->pages[0]['title']]);
    }

    public function test_an_account_without_the_reports_permission_sees_no_button_and_cannot_add(): void
    {
        $this->get(route('explore.index', ['locale' => 'ar']))->assertOk()->assertSee('data-add-report', false)->assertSee(__('data.add_to_report'));
        $this->get(route('reports.summary', ['locale' => 'ar']))->assertOk()->assertSee('data-add-report', false);

        // The account's cities for the report documents are gone (the class is final): a stand-in that refuses.
        $this->app->instance(ReportStore::class, new class
        {
            public function allowed(): bool
            {
                return false;
            }
        });
        $this->get(route('explore.index', ['locale' => 'ar']))->assertOk()->assertDontSee('data-add-report', false)->assertDontSee(__('data.add_to_report'));
        $this->get(route('reports.summary', ['locale' => 'ar']))->assertOk()->assertDontSee('data-add-report', false);
        Livewire::test(ExplorePage::class)->call('addToReport', null)->assertForbidden();
        $this->assertSame(0, Report::query()->count());
    }

    public function test_the_menu_lists_the_newest_own_reports_at_most_eight_and_the_builder_target_first(): void
    {
        $other = app(AccountProvisioner::class)->createPlain('other.owner', 'other.owner@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:x');
        app(AccessRoles::class)->assign($other, (int) DB::table('cities')->orderBy('id')->value('id'), 'administrator', 'test:x');
        $this->make($other, 'ليس لي');
        $ids = [];
        foreach (range(1, 10) as $i) {
            $ids[] = $this->make($this->admin, 'تقرير '.$i)->id;
            DB::table('reports')->where('id', end($ids))->update(['updated_at' => now()->subMinutes(100 - $i)]);
        }
        $menu = Livewire::test(ExplorePage::class)->viewData('reportMenu');
        $this->assertCount(8, $menu['reports']);
        $this->assertTrue($menu['more']);
        $this->assertSame(array_reverse(array_slice($ids, 2)), array_column($menu['reports'], 'id'));
        $this->assertNull($menu['target']);

        // "A result from the data page" in the builder remembers the report.
        $builder = Livewire::test(ReportsPage::class, [])->call('openReport', $ids[0])->call('chooseFromData');
        $this->assertStringContainsString('/ar/explore', (string) $builder->effects['redirect']);
        $page = Livewire::test(ExplorePage::class);
        $this->assertSame($ids[0], $page->viewData('reportMenu')['target']['id']);
        $page->assertSee(__('data.add_to_target', ['name' => 'تقرير 1']));
    }

    public function test_the_summary_still_adds_itself_and_nothing_personal_is_stored(): void
    {
        $summary = Livewire::test(ReportSummary::class)->set('source', 'people')->set('rows', 'sex')->call('addToReport', null);
        $this->land($summary);
        $report = Report::query()->sole();
        $json = json_encode($report->pages);
        $this->assertStringNotContainsString('national', $json);
        $this->assertStringNotContainsString('mobile', $json);
    }
}
