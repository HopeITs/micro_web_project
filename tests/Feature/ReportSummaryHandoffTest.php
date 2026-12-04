<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\ReportSummary;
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

        $followed = Livewire::withQueryParams($query)->test(str_contains($url, '/reports/summary') ? ReportSummary::class : ExplorePage::class);
        Livewire::withQueryParams([]); // the testing manager keeps them for the next component otherwise

        return $followed;
    }

    public function test_the_data_page_offers_no_summary_tools_only_the_handoff_button(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->get(route('explore.index', ['locale' => $locale]))->assertOk()
                ->assertSee(__('data.to_report'))->assertSee('data-handoff="summary"', false)
                ->assertDontSee(__('data.axes_title'))->assertDontSee(__('explore.questions'))->assertDontSee('id="ex-rows"', false)
                ->assertDontSee('data-ready', false)->getContent();
            $this->assertStringNotContainsString("setShow('pivot')", $html);
            $this->assertStringNotContainsString("setShow('chart')", $html);
            $this->assertStringNotContainsString('openQuestion(', $html);
            $this->assertStringNotContainsString('exportReport(', $html);

            $this->get(route('reports.summary', ['locale' => $locale]))->assertOk()->assertSeeLivewire(ReportSummary::class)
                ->assertSee(__('data.axes_title'))->assertSee(__('explore.questions'))->assertSee('id="ex-rows"', false)
                ->assertSee(__('data.edit_filters'))->assertSee(__('data.add_to_report'))->assertSee('data-add-report', false)->assertSee('data-download="summary"', false);
        }
    }

    public function test_the_handoff_opens_the_summary_on_exactly_the_same_rows(): void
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

            $summary = $this->follow($page->call('toSummary'));
            $summary->assertSet('source', 'projects')->assertSet('show', 'pivot')
                ->assertSet('filters', $page->get('filters'))->assertSet('textFilters', $page->get('textFilters'));
            $this->assertSame($rows, (int) $summary->viewData('kpis')['count'], $locale);
            $this->assertSame($rows, (int) $summary->viewData('pivots')[0]['grand'], $locale);
            $this->assertSame(array_column($page->viewData('filterBar')['chips'], 'summary'), array_column($summary->viewData('filterBar')['chips'], 'summary'));

            // "Edit filters" goes back with the same state, and the same rows.
            $back = $this->follow($summary->call('toData'));
            $this->assertSame($rows, $back->viewData('rowsPage')->total(), $locale);
        }
    }

    public function test_personal_words_never_reach_the_address_of_the_handoff(): void
    {
        $page = Livewire::test(ExplorePage::class)->set('search', '12345678901')->call('setFilterText', 'beneficiary', 'سامر');
        $url = (string) $page->call('toSummary')->effects['redirect'];
        $this->assertStringContainsString('/reports/summary', $url);
        $this->assertStringNotContainsString('12345678901', urldecode($url));
        $this->assertStringNotContainsString('سامر', urldecode($url));
        $this->assertMatchesRegularExpression('/[?&]h=[A-Za-z0-9]{16}(&|$)/', $url);
        $summary = $this->follow($page)->assertSet('search', '12345678901')->assertSet('handoff', '');
        $this->assertArrayHasKey('beneficiary', $summary->get('textFilters'));

        // A filter of ids only travels without a token; a token of another source puts nothing back.
        $plain = (string) Livewire::test(ExplorePage::class)->call('toggleFilterValue', 'stage', 'full')->call('toSummary')->effects['redirect'];
        $this->assertStringNotContainsString('h=', $plain);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Livewire::withQueryParams(['ds' => 'people', 'h' => $query['h']])->test(ReportSummary::class)->assertSet('search', '')->assertSet('textFilters', []);
        Livewire::withQueryParams([]);
    }

    public function test_old_pivot_addresses_and_saved_summaries_open_the_summary_with_their_state(): void
    {
        $alp = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $old = ['ds' => 'projects', 'v' => 'chart', 'rows' => 'city', 'chart' => 'pie', 'f' => ['city' => ['op' => 'in', 'values' => [(string) $alp]]]];
        foreach (['ar', 'en'] as $locale) {
            $response = $this->get(route('explore.index', ['locale' => $locale, ...$old]));
            $response->assertRedirect(route('reports.summary', ['locale' => $locale, ...$old]));
        }
        $this->get(route('explore.index', ['locale' => 'ar', 'v' => 'list']))->assertOk();
        // The component itself does the same for an address that reaches it, and the summary opens that address as it was.
        Livewire::withQueryParams($old)->test(ExplorePage::class)->assertRedirect();
        Livewire::withQueryParams($old)->test(ReportSummary::class)
            ->assertSet('show', 'chart')->assertSet('rows', 'city')->assertSet('chart', 'pie')->assertSet('filters', $old['f']);
        Livewire::withQueryParams([]);

        // A saved summary on the home page opens the summary; applied on the data page it hands over too.
        $me = auth()->user();
        $view = SavedView::create(['account_id' => $me->id, 'dataset' => 'projects', 'kind' => 'report', 'name' => 'حسب المدينة', 'is_shared' => false, 'is_default' => false,
            'spec' => ['filters' => [['field' => 'city', 'op' => 'in', 'values' => [(string) $alp]]], 'sort' => [], 'rows' => 'city', 'measure' => 'count', 'explore_view' => 'chart']]);
        $card = collect(app(DeskSummary::class)->savedCards($me))->firstWhere('id', $view->id);
        $this->assertStringContainsString('/reports/summary?', $card['href']);
        $this->assertStringContainsString('v=chart', $card['href']);
        $opened = $this->follow(Livewire::test(ExplorePage::class)->call('applyView', $view->id));
        $opened->assertSet('show', 'chart')->assertSet('rows', 'city')->assertSet('filters', ['city' => ['op' => 'in', 'values' => [(string) $alp]]]);

        // As the default view, it only gives its filters to the data page (opening the data page never jumps away).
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
            $this->assertSame(['summary', 'reports'], array_column(DataHub::tabs($account), 'key'), $role);
            $this->get(route('explore.index', ['locale' => 'ar']))->assertOk();
            $this->get(route('reports.summary', ['locale' => 'ar']))->assertOk();
        }

        // A one-city account sees only its city on the summary too; one that reads no data has neither page.
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $provisioner = app(AccountProvisioner::class);
        $one = $provisioner->createPlain('one.city.summary', 'one.city.summary@hcsyria.org', Hash::make('a-long-test-password'), 'test:x64');
        foreach (['projects.view', 'people.view', 'applications.view'] as $capability) {
            $provisioner->grant($one->fresh(), $dam, $capability, 'test:x64');
        }
        $this->actingAs($one->fresh());
        $summary = Livewire::test(ReportSummary::class)->set('rows', 'city');
        $this->assertSame([(string) $dam], array_column($summary->viewData('pivots')[0]['rows'], 'key'));
        $this->assertSame(['home', 'data', 'reports'], array_column(Navigation::bottomBar(Navigation::for($one->fresh())), 'key'));

        $none = $provisioner->createPlain('no.data', 'no.data@hcsyria.org', Hash::make('a-long-test-password'), 'test:x64');
        $provisioner->grant($none->fresh(), $dam, 'tasks.view', 'test:x64');
        $this->actingAs($none->fresh());
        $this->assertFalse(DataHub::allows($none->fresh(), 'summary'));
        Livewire::test(ReportSummary::class)->assertForbidden();
        Livewire::test(ExplorePage::class)->assertForbidden();
        $keys = collect(Navigation::for($none->fresh()))->flatten(1)->pluck('key')->all();
        $this->assertNotContains('data', $keys);
        $this->assertNotContains('reports', $keys);
    }
}
