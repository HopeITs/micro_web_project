<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Support\CityContext;
use App\Support\DataHub;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X4 W2 "Data & reports": the analytics pages are tabs of one page behind ONE menu item; the Downloads tab gives full extracts
 * (all application forms, all families with their members, all projects, people and instalments) only for the cities where the
 * account may read AND export, audited before the first byte; the workspace explains its numbers and offers family members.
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

    public function test_one_menu_item_opens_the_hub_and_every_tab_carries_the_same_header(): void
    {
        $admin = $this->as('administrator');
        $keys = collect(Navigation::for($admin))->flatten(1)->pluck('key')->all();
        $this->assertContains('data', $keys);
        foreach (['explore', 'search', 'statistics', 'reports'] as $old) {
            $this->assertNotContains($old, $keys, "the {$old} page is a tab of Data & reports, not a menu item");
        }
        // X4 W2b: statistics is no longer a tab (its axes are workspace questions); its page stays reachable with a notice.
        // X4 W2b part 2: search and the report builder are workspace sources and views too; their pages stay reachable with a notice.
        $this->assertSame(['explore', 'downloads'], array_column(DataHub::tabs($admin), 'key'));
        $this->get(route('statistics.index', ['locale' => 'ar']))->assertOk()->assertSee(__('data.statistics_moved'));
        $this->get(route('search.index', ['locale' => 'ar']))->assertOk()->assertSee(__('data.search_moved'));
        $this->get(route('reports.index', ['locale' => 'ar']))->assertOk()->assertSee(__('data.reports_moved'));

        foreach (['explore.index', 'statistics.index', 'search.index', 'reports.index', 'data.downloads'] as $route) {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                $this->get(route($route, ['locale' => $locale]))->assertOk()
                    ->assertSee(__('data.title'))->assertSee('hc-hub-tabs', false)->assertSee(__('data.tab.downloads'));
            }
        }
    }

    public function test_full_extracts_hold_every_row_of_the_permitted_cities_and_are_audited(): void
    {
        $this->as('administrator');
        $this->get(route('data.downloads', ['locale' => 'ar']))->assertOk()
            ->assertSee(__('data.extract.applications'))->assertSee(__('data.extract.families'))->assertSee(__('data.extract.payments'));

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
        $this->assertNotContains('downloads', array_column(DataHub::tabs(WebAccount::where('username', 'role.guest')->first()), 'key'));
    }

    public function test_the_workspace_explains_its_numbers_and_offers_family_members(): void
    {
        $this->as('administrator');
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id')); // what the request middleware does

        Livewire::test(ExplorePage::class)
            ->set('source', 'projects')
            ->assertViewHas('reach', fn ($reach) => $reach['beneficiaries'] > $reach['projects'])
            ->assertSee(__('data.how_calc'))->assertSee(__('data.calc_no_filters'))
            ->call('openQuestion', 'beneficiaries_by_city')
            ->assertSet('show', 'pivot')->assertSet('measureField', 'beneficiaries')
            ->assertSee(__('data.beneficiaries_sum_note'))
            ->set('source', 'family_members')
            ->call('setShow', 'list')
            ->assertViewHas('reach', null)
            ->assertSee(__('families.member'))
            ->assertSee(__('data.family_members_export_hint'));

        $page = Livewire::test(ExplorePage::class)->set('source', 'family_members');
        $this->assertFalse($page->instance()->canExportTable(), 'family members are downloaded whole from Downloads');
    }
}
