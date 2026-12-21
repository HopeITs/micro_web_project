<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\Desk\DeskSummary;
use App\Support\CityContext;
use App\Support\DataHub;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X6.4 (owner, 3 Dec 2026: "move the reports to a place separate from search and filtering"): the data page only searches, filters
 * and downloads; the quick summary under Reports holds the pivot, the chart, the statistics axes and the ready questions. One button
 * hands the result over with the same rows; personal words never travel in an address; old addresses and saved views still land on
 * the right page; every role keeps exactly the access it had.
 * W4: the quick summary became «البحث الذكي»: the records and the workbench share one head and hand over the same state both ways.
 */
class ReportSummaryHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->as('role.administrator');
    }

    private function as(string $name): WebAccount
    {
        $account = WebAccount::where('username', $name)->firstOrFail();
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $account;
    }

    private function follow($component)
    {
        $url = (string) $component->effects['redirect'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $followed = Livewire::withQueryParams($query)->test(str_contains($url, '/analyze') ? PivotWorkbench::class : ExplorePage::class);
        Livewire::withQueryParams([]); // the testing manager keeps them for the next component otherwise

        return $followed;
    }

    /** @return float the grand total of the first value of the workbench's first slice */
    private function grand($pivot): float
    {
        return (float) $pivot->viewData('slices')[0]['grand']['m1']['value'];
    }

    public function test_the_records_offer_the_view_switch_and_no_second_set_of_summary_tools(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->get(route('explore.index', ['locale' => $locale]))->assertOk()
                ->assertSee('data-mode="table"', false)->assertSee('data-mode="chart"', false)
                ->assertDontSee('id="ex-rows"', false)->assertDontSee('data-ready', false)->getContent();
            $this->assertStringNotContainsString('openQuestion(', $html);
            $this->assertStringNotContainsString('exportReport(', $html);
            $this->assertStringNotContainsString('data-handoff="summary"', $html);

            $this->get(route('analyze', ['locale' => $locale]))->assertOk()->assertSeeLivewire(PivotWorkbench::class)
                ->assertSee(__('data.add_to_report'))->assertSee('data-add-report', false)->assertSee('data-export="pivot"', false);
        }
    }

    public function test_the_switch_opens_the_table_on_exactly_the_same_rows_and_back(): void
    {
        $alp = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(ExplorePage::class)->call('toggleCity', $alp);
            $stage = collect($page->viewData('stageTiles'))->firstWhere(fn ($tile) => $tile['count'] > 0);
            $this->assertNotNull($stage, 'the seed holds projects in some stage of ALP');
            $page->call('toggleStage', $stage['key'])->call('setFilterText', 'beneficiary', 'ا');
            $rows = $page->viewData('rowsPage')->total();
            $this->assertGreaterThan(0, $rows, $locale);

            $pivot = $this->follow($page->call('setMode', 'table'));
            $pivot->assertSet('source', 'projects')->assertSet('showChart', false)->assertSet('cities', [$alp])
                ->assertSet('filters', array_diff_key($page->get('filters'), ['city' => 1]))->assertSet('textFilters', $page->get('textFilters'));
            $this->assertSame($rows, $pivot->viewData('head')['total'], $locale);
            $this->assertSame((float) $rows, $this->grand($pivot), $locale);

            // «سجلات» goes back with the same state, and the same rows.
            $back = $this->follow($pivot->call('setMode', 'records'));
            $this->assertSame($rows, $back->viewData('rowsPage')->total(), $locale);
        }
    }

    public function test_personal_words_never_reach_the_address_of_the_switch(): void
    {
        $page = Livewire::test(ExplorePage::class)->set('search', '12345678901')->call('setFilterText', 'beneficiary', 'سامر');
        $url = (string) $page->call('toSummary')->effects['redirect'];
        $this->assertStringContainsString('/analyze', $url);
        $this->assertStringNotContainsString('12345678901', urldecode($url));
        $this->assertStringNotContainsString('سامر', urldecode($url));
        $this->assertMatchesRegularExpression('/[?&]h=[A-Za-z0-9]{16}(&|$)/', $url);
        $pivot = $this->follow($page)->assertSet('search', '12345678901');
        $this->assertArrayHasKey('beneficiary', $pivot->get('textFilters'));

        // A filter of ids only travels without a token; a token of another source puts nothing back.
        $plain = (string) Livewire::test(ExplorePage::class)->call('toggleFilterValue', 'stage', 'full')->call('toSummary')->effects['redirect'];
        $this->assertStringNotContainsString('h=', $plain);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Livewire::withQueryParams(['ds' => 'people', 'h' => $query['h']])->test(PivotWorkbench::class)->assertSet('search', '')->assertSet('textFilters', []);
        Livewire::withQueryParams([]);
    }

    public function test_old_pivot_addresses_and_saved_summaries_open_smart_search_with_their_state(): void
    {
        $alp = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $old = ['ds' => 'projects', 'v' => 'chart', 'rows' => 'city', 'chart' => 'pie', 'f' => ['city' => ['op' => 'in', 'values' => [(string) $alp]]]];
        foreach (['ar', 'en'] as $locale) {
            $this->get(route('explore.index', ['locale' => $locale, ...$old]))->assertRedirect(route('analyze', ['locale' => $locale, ...$old]));
            $this->get(route('reports.summary', ['locale' => $locale, ...$old]))->assertRedirect(route('analyze', ['locale' => $locale, ...$old]));
        }
        $this->get(route('explore.index', ['locale' => 'ar', 'v' => 'list']))->assertOk();
        Livewire::withQueryParams($old)->test(ExplorePage::class)->assertRedirect();
        $pivot = Livewire::withQueryParams($old)->test(PivotWorkbench::class)
            ->assertSet('showChart', true)->assertSet('chartType', 'pie')->assertSet('cities', [$alp]);
        $this->assertSame('city', $pivot->get('rowFields')[0]['field']);
        Livewire::withQueryParams([]);

        // A saved summary on the home page opens Smart search; applied on the records it hands over too.
        $me = auth()->user();
        $view = SavedView::create(['account_id' => $me->id, 'dataset' => 'projects', 'kind' => 'report', 'name' => 'حسب المدينة', 'is_shared' => false, 'is_default' => false,
            'spec' => ['filters' => [['field' => 'city', 'op' => 'in', 'values' => [(string) $alp]]], 'sort' => [], 'rows' => 'city', 'measure' => 'count', 'explore_view' => 'chart']]);
        $card = collect(app(DeskSummary::class)->savedCards($me))->firstWhere('id', $view->id);
        $this->assertStringContainsString('/analyze?', $card['href']);
        $this->assertStringContainsString('v=chart', $card['href']);
        $opened = $this->follow(Livewire::test(ExplorePage::class)->call('applyView', $view->id));
        $opened->assertSet('showChart', true)->assertSet('cities', [$alp]);
        $this->assertSame('city', $opened->get('rowFields')[0]['field']);
        // From «المحفوظة» (by its id) too.
        $byId = Livewire::withQueryParams(['view' => $view->id])->test(PivotWorkbench::class)->assertSet('activeViewId', $view->id)->assertSet('showChart', true);
        Livewire::withQueryParams([]);
        $this->assertSame('city', $byId->get('rowFields')[0]['field']);

        // As the default view, it only gives its filters to the records (opening the records never jumps away).
        $view->update(['is_default' => true]);
        Livewire::test(ExplorePage::class)->assertSet('show', 'list')->assertSet('activeViewId', $view->id)->assertNoRedirect();
    }

    public function test_every_role_keeps_its_access_and_sees_both_menu_items(): void
    {
        foreach (['role.administrator', 'role.data-entry', 'role.guest'] as $role) {
            $account = $this->as($role);
            $keys = collect(Navigation::for($account))->flatten(1)->pluck('key')->all();
            $this->assertContains('data', $keys, $role);
            $this->assertContains('reports', $keys, $role);
            $this->assertSame(['reports'], array_column(DataHub::tabs($account), 'key'), $role);
            $this->get(route('explore.index', ['locale' => 'ar']))->assertOk();
            $this->get(route('analyze', ['locale' => 'ar']))->assertOk();
        }

        // A one-city account sees only its city in the table too; one that reads no data has neither page.
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $provisioner = app(AccountProvisioner::class);
        $one = $provisioner->createPlain('one.city.summary', 'one.city.summary@hcsyria.org', Hash::make('a-long-test-password'), 'test:x64');
        foreach (['projects.view', 'people.view', 'applications.view'] as $capability) {
            $provisioner->grant($one->fresh(), $dam, $capability, 'test:x64');
        }
        $this->actingAs($one->fresh());
        $pivot = Livewire::test(PivotWorkbench::class, ['source' => 'projects'])->call('addField', 'rows', 'city')->call('removeField', 'rows', 0);
        $this->assertSame([(string) $dam], array_map('strval', array_column($pivot->viewData('slices')[0]['rows'], 'key')));
        $this->assertSame(['home', 'data', 'reports'], array_column(Navigation::bottomBar(Navigation::for($one->fresh())), 'key'));

        $none = $provisioner->createPlain('no.data', 'no.data@hcsyria.org', Hash::make('a-long-test-password'), 'test:x64');
        $provisioner->grant($none->fresh(), $dam, 'tasks.view', 'test:x64');
        $this->actingAs($none->fresh());
        $this->assertFalse(DataHub::allows($none->fresh(), 'data'));
        Livewire::test(PivotWorkbench::class)->assertForbidden();
        Livewire::test(ExplorePage::class)->assertForbidden();
        $keys = collect(Navigation::for($none->fresh()))->flatten(1)->pluck('key')->all();
        $this->assertNotContains('data', $keys);
        $this->assertNotContains('reports', $keys);
    }
}
