<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Livewire\ReportSummary;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ListTitle;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X5.4 (owner, 30 November 2026): the projects list lives inside the one search page. The sidebar has no item of its own for it, the
 * old address opens the search page with the same filters, and the search box, the city chips, the application path and the saved
 * views of the old list work there.
 */
class UnifiedSearchScenarioTest extends TestCase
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

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function state(string $name): int
    {
        return (int) DB::table('project_states')->where('name_en', $name)->value('id');
    }

    private function projects(): Builder
    {
        return DB::table('projects as p')->whereNull('p.deleted_at');
    }

    public function test_the_menu_has_no_projects_item_and_the_requests_list_stands_for_it(): void
    {
        $account = $this->as('role.administrator');
        $menu = Navigation::for($account);
        $keys = array_column(array_merge(...array_values($menu)), 'key');
        $this->assertNotContains('projects', $keys);
        $this->assertContains('data', $keys);

        $project = (int) $this->projects()->value('p.id');
        $this->get(route('projects.show', ['locale' => 'ar', 'project' => $project]))->assertOk();
        $current = collect(array_merge(...array_values(Navigation::for($account))))->where('current', true)->pluck('key')->all();
        $this->assertSame(['requests'], $current, 'a project page belongs to the requests list (owner, 21 Dec 2026)');
    }

    public function test_the_old_address_opens_the_search_page_with_the_same_filters(): void
    {
        $dam = (string) $this->city('DAM');
        $financed = (string) $this->state('Financed');

        $response = $this->get('/ar/projects?city[0]='.$dam.'&path=followup&f[stage][op]=in&f[stage][values][0]=full&cols=number,name&sort=-number&per=50');
        $response->assertRedirect();
        $address = (string) $response->headers->get('Location');
        $this->assertSame('/ar/explore', parse_url($address, PHP_URL_PATH));
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $this->assertSame(['projects', 'number,name', '-number', '50'], [$query['ds'], $query['cols'], $query['sort'], $query['per']]);
        $this->assertSame([$dam], $query['f']['city']['values']);
        $this->assertSame([$financed], $query['f']['state']['values']);
        $this->assertSame(['full'], $query['f']['stage']['values']);

        $page = Livewire::withQueryParams($query)->test(ExplorePage::class);
        $expected = $this->projects()->where('p.city_id', $dam)->where('p.application_stage', 'full')
            ->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->where('h.project_state_id', $financed)->count();
        $this->assertSame($expected, $page->viewData('rowsPage')->total());

        // Words, a name or a number, are never carried along.
        $this->assertStringNotContainsString('q=', (string) $this->get('/ar/projects?q=secret')->headers->get('Location'));
    }

    public function test_an_account_without_projects_is_refused_at_the_old_address(): void
    {
        $account = $this->as('role.guest');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'projects.view')->update(['revoked_at' => now('UTC')]);
        $this->get('/ar/projects')->assertForbidden();
    }

    public function test_city_chips_the_search_box_and_the_path_narrow_the_list_the_pivot_and_the_counts_together(): void
    {
        $alp = $this->city('ALP');
        $page = Livewire::test(ExplorePage::class)->assertSet('source', 'projects');
        $this->assertSame(DB::table('cities')->count(), count($page->viewData('cityChips')));

        $page->call('toggleCity', $alp)->assertSet('filters', ['city' => ['op' => 'in', 'values' => [(string) $alp]]]);
        $inCity = $this->projects()->where('p.city_id', $alp)->count();
        $this->assertSame($inCity, $page->viewData('rowsPage')->total());
        $this->assertSame($inCity, array_sum(array_column($page->viewData('stageTiles'), 'count')));

        $number = (int) $this->projects()->where('p.city_id', $alp)->min('p.project_number');
        $page->set('search', 'ALP-'.$number);
        $this->assertSame(1, $page->viewData('rowsPage')->total());
        $this->assertSame(1, (int) $page->viewData('kpis')['count']);
        $this->assertSame(1, array_sum(array_column($page->viewData('stageTiles'), 'count')));
        // The summary (X6.4: under Reports) counts exactly the rows of the list; the search words reach it through the session only.
        $page->call('toSummary');
        $this->assertStringNotContainsString('ALP-', (string) $page->effects['redirect']);
        $summary = $this->follow($page)->assertSet('search', 'ALP-'.$number);
        $this->assertSame(1, (int) $summary->viewData('slices')[0]['grand']['m1']['value']);
        $this->assertSame(1, $summary->viewData('total'));
        // The page tells the number beside its title.
        $this->assertSame(1, preg_match('/data-list-count[^>]*>([^<]*)</', $summary->html(), $shown));
        $this->assertSame(ListTitle::count(DatasetRegistry::find('projects'), 1), trim(html_entity_decode($shown[1])));

        $page->call('clearAll')->assertSet('search', '')->assertSet('filters', []);
        $this->assertSame($this->projects()->count(), $page->viewData('rowsPage')->total());
    }

    /** Follows a redirect between the data page and the summary, as the browser would (same session). */
    private function follow($component)
    {
        $url = (string) $component->effects['redirect'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $followed = Livewire::withQueryParams($query)->test(str_contains($url, '/analyze') ? PivotWorkbench::class : ExplorePage::class);
        Livewire::withQueryParams([]); // the testing manager keeps them for the next component otherwise

        return $followed;
    }

    public function test_the_search_box_works_on_the_other_sources_too_and_does_not_follow_to_the_next(): void
    {
        $person = DB::table('people')->whereNull('deleted_at')->whereNotNull('national_number')->first();
        $page = Livewire::test(ExplorePage::class)->set('source', 'people')->set('search', (string) $person->national_number);
        $this->assertGreaterThanOrEqual(1, $page->viewData('rowsPage')->total());
        $this->assertLessThan(DB::table('people')->whereNull('deleted_at')->count(), $page->viewData('rowsPage')->total());
        $this->assertSame([], $page->viewData('stageTiles'));

        $page->set('source', 'projects')->assertSet('search', '');
    }

    public function test_the_exports_hold_what_the_search_shows(): void
    {
        $number = (int) $this->projects()->where('p.city_id', $this->city('DAM'))->min('p.project_number');
        $page = Livewire::test(ExplorePage::class)->set('search', 'DAM-'.$number)->call('setColumns', ['number', 'name']);
        $redirect = $page->call('exportTable', 'csv')->effects['redirect'];
        $this->assertStringContainsString('/ar/projects/export/', $redirect);
        $this->assertStringNotContainsString('DAM-', $redirect);
        $lines = array_values(array_filter(explode("\n", trim($this->get($redirect)->assertOk()->streamedContent()))));
        $this->assertCount(2, $lines, 'the heading and the one project found');
        $this->get($redirect)->assertNotFound(); // one use

        // The summary's file too.
        $page = Livewire::test(ReportSummary::class)->set('search', 'DAM-'.$number)->set('rows', 'state');
        $redirect = $page->call('exportReport', 'csv')->effects['redirect'];
        $body = $this->get($redirect)->assertOk()->streamedContent();
        $this->assertStringContainsString(__('report_builder.total', [], 'ar').',1', str_replace('"', '', $body));
    }

    public function test_the_views_of_the_old_list_and_the_pivots_are_one_list_of_views(): void
    {
        $me = auth()->user();
        $old = SavedView::create(['account_id' => $me->id, 'dataset' => 'projects', 'kind' => 'view', 'name' => 'قائمتي القديمة', 'is_shared' => false, 'is_default' => false,
            'spec' => ['filters' => [['field' => 'stage', 'op' => 'in', 'values' => ['full']]], 'sort' => []]]);

        // X6.4: a summary is saved under Reports; the data page lists both kinds, the summary only the summaries.
        $summary = Livewire::test(ReportSummary::class)->set('rows', 'city')->call('saveView', 'حسب المدينة')->assertSet('viewError', null);
        $this->assertSame(['report', 'view'], SavedView::where('account_id', $me->id)->orderBy('kind')->pluck('kind')->all());
        $this->assertSame(['حسب المدينة'], array_column($summary->viewData('filterBar')['views']['list'], 'name'));
        $page = Livewire::test(ExplorePage::class);
        $this->assertEqualsCanonicalizing(['قائمتي القديمة', 'حسب المدينة'], array_column($page->viewData('filterBar')['views']['list'], 'name'));

        // The old view opens the list; the saved summary opens the summary with its grouping and filters.
        $page->call('applyView', $old->id)->assertSet('show', 'list')->assertSet('viewNotice', null)->assertSet('error', null)
            ->assertSet('filters', ['stage' => ['op' => 'in', 'values' => ['full']]])->assertNoRedirect();
        $pivot = SavedView::where('kind', 'report')->sole();
        $this->assertSame('city', $this->follow($page->call('applyView', $pivot->id))->assertSet('activeViewId', $pivot->id)->get('rowFields')[0]['field']);

        // One default across both kinds, applied when the page opens without anything in the address.
        $page->call('toggleDefaultView', $pivot->id)->call('toggleDefaultView', $old->id);
        $this->assertSame([false, true], [$pivot->fresh()->is_default, $old->fresh()->is_default]);
        Livewire::test(ExplorePage::class)->assertSet('activeViewId', $old->id)->assertSet('show', 'list');
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }
}
