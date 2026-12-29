<?php

namespace Tests\Feature;

use App\Livewire\CommandPalette;
use App\Livewire\ExplorePage;
use App\Livewire\ReportSummary;
use App\Models\WebAccount;
use App\Services\Reports\WorkspaceListExport;
use App\Support\CityContext;
use App\Support\DataHub;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X4 W2 "Data & reports": one page behind ONE menu item; it explains its numbers and offers family members. X5.5: its downloads
 * are on the search page itself (as shown, a whole source, all application forms), only for the cities where the account may read
 * AND export, audited before the first byte.
 */
class DataWorkspaceScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function onlyCity(WebAccount $account, int $city): WebAccount
    {
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $city)->update(['revoked_at' => now()]);
        $this->actingAs($account->fresh());

        return $account->fresh();
    }

    /** @return list<array<int, string>> */
    private function csvRows(string $body): array
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', $body), fn ($l) => $l !== ''));

        return array_map('str_getcsv', $lines);
    }

    public function test_one_menu_item_opens_the_hub_and_every_page_carries_the_same_header(): void
    {
        $admin = $this->as('administrator');
        $keys = collect(Navigation::for($admin))->flatten(1)->pluck('key')->all();
        // X6.4: two menu items, "Data" (search, filter, download) and "Reports" (quick summary, report documents).
        $this->assertContains('data', $keys);
        $this->assertContains('reports', $keys);
        foreach (['explore', 'search', 'statistics', 'summary'] as $old) {
            $this->assertNotContains($old, $keys, "the {$old} page is not a menu item of its own");
        }
        // X4 W3c: the old Statistics, Search and Report builder pages are gone; their addresses redirect for every signed-in account
        // (X6.4: statistics and the report builder were summaries, so they open the quick summary).
        foreach (['ar', 'en'] as $locale) {
            $this->get('/'.$locale.'/statistics')->assertRedirect(route('analyze', ['locale' => $locale]))->assertStatus(301);
            $this->get('/'.$locale.'/search')->assertRedirect(route('explore.index', ['locale' => $locale]))->assertStatus(301);
            $this->get('/'.$locale.'/reports')->assertRedirect(route('reports.documents', ['locale' => $locale]))->assertStatus(301);
        }
        // W4: the Reports area keeps the documents; the quick summary is «البحث الذكي» (its address redirects there).
        $this->assertSame(['analysis', 'reports'], array_column(DataHub::tabs($admin), 'key'));
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->get(route('reports.documents', ['locale' => $locale]))->assertOk()->assertSee(__('data.reports_title'));
            $this->get(route('reports.summary', ['locale' => $locale]))->assertRedirect(route('analyze', ['locale' => $locale]));
            $this->get(route('explore.index', ['locale' => $locale]))->assertOk()->assertSee('<title>'.__('data.tab.explore'), false)->assertDontSee('data-hub-tab', false);
            // The search box reads the screens when it is opened, so its names are not in the page: the screen is found by its name there.
            Livewire::test(CommandPalette::class)->set('term', __('smart.title'))->assertSee(route('explore.index', ['locale' => $locale]), false);
        }
    }

    public function test_full_extracts_hold_every_row_of_the_permitted_cities_and_are_audited(): void
    {
        $this->as('administrator');
        // The old address of the Downloads tab opens the search page, where each source offers its whole file.
        $this->get(route('data.downloads', ['locale' => 'ar']))->assertRedirect(route('explore.index', ['locale' => 'ar']));
        foreach (['projects' => ['projects', 'applications'], 'people' => ['people'], 'installments' => ['payments'], 'family_members' => ['families']] as $source => $extracts) {
            $page = $this->get(route('explore.index', ['locale' => 'ar', 'ds' => $source]))->assertOk()->assertSee('data-download="all"', false);
            foreach ($extracts as $extract) {
                $page->assertSee('action="'.route('data.download', ['locale' => 'ar', 'extract' => $extract]).'"', false);
            }
            $source === 'projects' ? $page->assertSee(__('data.extract.applications')) : $page->assertDontSee(__('data.extract.applications'));
        }

        $families = $this->post(route('data.download', ['locale' => 'ar', 'extract' => 'families']), ['format' => 'csv']);
        $families->assertOk();
        $rows = $this->csvRows($families->streamedContent());
        $members = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')->count();
        $this->assertCount($members + 1, $rows, 'a heading and one row per family member');
        $this->assertContains(__('people.family_number'), $rows[0]);
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'family_members.exported')->where('decision_locator', 'like', '%extract:full%')->count());

        $projects = $this->csvRows($this->post(route('data.download', ['locale' => 'ar', 'extract' => 'projects']), ['format' => 'csv'])->streamedContent());
        $this->assertCount(DB::table('projects')->whereNull('deleted_at')->count() + 1, $projects);

        $forms = $this->post(route('data.download', ['locale' => 'en', 'extract' => 'applications']), ['format' => 'xlsx']);
        $forms->assertOk();
        $this->assertStringStartsWith('PK', $forms->streamedContent(), 'an Excel workbook (zip)');
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'reports.exported')->where('decision_locator', 'like', '%applications-details%')->count());
    }

    public function test_a_one_city_account_gets_its_city_only_and_an_account_without_export_is_refused(): void
    {
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $this->onlyCity($this->as('data-entry'), $damascus);
        $rows = $this->csvRows($this->post(route('data.download', ['locale' => 'ar', 'extract' => 'families']), ['format' => 'csv'])->streamedContent());
        $expected = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')->where('m.city_id', $damascus)->count();
        $this->assertCount($expected + 1, $rows);
        // data entry holds no finance export: the instalments extract is not offered and is refused
        $this->post(route('data.download', ['locale' => 'ar', 'extract' => 'payments']), ['format' => 'csv'])->assertForbidden();

        $this->as('guest');
        $this->get(route('data.downloads', ['locale' => 'ar']))->assertForbidden();
        $this->post(route('data.download', ['locale' => 'ar', 'extract' => 'projects']), ['format' => 'csv'])->assertForbidden();
        // An account that may read but not export sees no download at all on the search page.
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
        foreach (['projects', 'people', 'family_members'] as $source) {
            Livewire::test(ExplorePage::class)->set('source', $source)->assertDontSeeHtml('hc-downbar');
        }
        // And a search type it may read refuses the whole file too.
        $type = collect(DatasetRegistry::readableBy(auth()->user()))->filter(fn ($d) => $d->group() !== '')->keys()->first();
        $this->assertNotNull($type, 'the guest reads a search type');
        Livewire::test(ExplorePage::class)->set('source', $type)->call('exportAll', 'csv')->assertForbidden();
    }

    public function test_the_search_page_downloads_what_is_seen_or_the_whole_source(): void
    {
        $this->as('administrator');
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
        $all = DB::table('projects')->whereNull('deleted_at')->count();
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $inCity = DB::table('projects')->whereNull('deleted_at')->where('city_id', $damascus)->count();

        $page = Livewire::test(ExplorePage::class)->call('toggleCity', $damascus);
        $downloads = $page->viewData('downloads');
        $this->assertSame(['list', $inCity, 'projects', $all, true],
            [$downloads['seen'], $downloads['seen_rows'], $downloads['all']['extract'], $downloads['all']['rows'], $downloads['forms']]);
        $page->assertSeeHtml("exportTable('xlsx')")->assertDontSeeHtml("exportReport('xlsx')");
        // X6.4: a pivot is downloaded from the quick summary under Reports.
        Livewire::test(ReportSummary::class)->call('toggleCity', $damascus)->assertSeeHtml("exportReport('xlsx')")->assertDontSeeHtml("exportTable('xlsx')")
            ->assertViewHas('downloads', null);
        // The whole file of a main source is its extract, never this action.
        Livewire::test(ExplorePage::class)->call('exportAll', 'csv')->assertStatus(404);
    }

    public function test_a_search_type_downloads_every_row_and_column_whatever_the_screen_narrows(): void
    {
        $this->as('administrator');
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
        $key = collect(DatasetRegistry::readableBy(auth()->user()))->filter(fn ($d) => $d->group() !== '')->keys()
            ->first(fn ($k) => app(WorkspaceListExport::class)->size(auth()->user(), DatasetRegistry::find($k)) > 1);
        $this->assertNotNull($key, 'a search type with rows');
        $dataset = DatasetRegistry::find($key);
        $size = app(WorkspaceListExport::class)->size(auth()->user(), $dataset);

        $page = Livewire::test(ExplorePage::class)->set('source', $key)->set('search', 'no-such-record-anywhere');
        $this->assertSame(0, $page->viewData('downloads')['seen_rows']);
        $this->assertSame([null, $size], [$page->viewData('downloads')['all']['extract'], $page->viewData('downloads')['all']['rows']]);
        $redirect = $page->call('exportAll', 'csv')->effects['redirect'];
        $rows = $this->csvRows($this->get($redirect)->assertOk()->streamedContent());
        $this->assertCount($size + 1, $rows);
        $this->assertCount(count($dataset->columns()), $rows[0]);
    }

    public function test_family_members_are_downloaded_as_seen_without_numbers_for_those_who_may_not_see_them(): void
    {
        $person = (int) DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')
            ->whereNull('p.deleted_at')->whereNotNull('p.national_number')->value('p.id');
        DB::table('people')->where('id', $person)->update(['national_number' => '99887766554', 'mobile' => '0999111222']);
        foreach (['data-entry' => true, 'financial' => false] as $role => $sees) {
            $this->as($role);
            app()->forgetInstance(CityContext::class);
            app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
            $page = Livewire::test(ExplorePage::class)->set('source', 'family_members')->call('setColumns', ['member', 'national_number', 'mobile']);
            $shown = $page->viewData('rowsPage')->total();
            $redirect = $page->call('exportTable', 'csv')->effects['redirect'];
            $body = $this->get($redirect)->assertOk()->streamedContent();
            $this->assertCount($shown + 1, $this->csvRows($body), $role);
            $this->assertSame($sees, str_contains($body, '99887766554'), "{$role}: the national number");
            $this->assertSame($sees, str_contains($body, '0999111222'), "{$role}: the mobile");
        }
        $this->assertSame(2, DB::table('account_audit_events')->where('event_type', 'family_members.exported')->where('decision_locator', 'like', '%workspace:family_members%')->count());
    }

    public function test_the_workspace_explains_its_numbers_and_offers_family_members(): void
    {
        $this->as('administrator');
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id')); // what the request middleware does

        Livewire::test(ExplorePage::class)
            ->set('source', 'projects')
            ->assertViewHas('reach', fn ($reach) => $reach['beneficiaries'] > $reach['projects'])
            ->assertSee(__('data.how_calc'))->assertSee(__('data.calc_no_filters'))
            ->set('source', 'family_members')
            ->assertViewHas('reach', null)
            ->assertSee(__('families.member'))
            ->assertSee(__('data.family_members_export_hint'));
        Livewire::test(ReportSummary::class)
            ->assertSee(__('data.how_calc'))
            ->call('openQuestion', 'beneficiaries_by_city')
            ->assertSet('show', 'pivot')->assertSet('measureField', 'beneficiaries')
            ->assertSee(__('data.beneficiaries_sum_note'));

        $page = Livewire::test(ExplorePage::class)->set('source', 'family_members');
        $this->assertTrue($page->instance()->canExportTable(), 'X5.5: family members are downloaded as shown too');
    }
}
