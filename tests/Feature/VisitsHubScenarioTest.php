<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Support\Navigation;
use App\Support\VisitsHub;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** X4 W3b and X17.1: the Kobo forms, the visit schedule, results and visitor statistics are tabs of ONE "Visits" menu item; each tab keeps its own rule. */
class VisitsHubScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role, array $revoke = []): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        if ($revoke !== []) {
            DB::table('account_city_capabilities')->where('account_id', $account->id)->whereIn('capability', $revoke)->update(['revoked_at' => now()]);
            $account = $account->fresh();
        }
        $this->actingAs($account);

        return $account;
    }

    /** @return list<string> */
    private function keys(WebAccount $account): array
    {
        return collect(Navigation::for($account))->flatten(1)->pluck('key')->all();
    }

    public function test_administrator_sees_one_item_and_four_tabs(): void
    {
        $admin = $this->as('administrator');
        $keys = $this->keys($admin);
        $this->assertSame(1, count(array_keys($keys, 'visits')));
        $this->assertNotContains('visit_results', $keys);
        $this->assertNotContains('visitor_statistics', $keys);
        $this->assertSame(['kobo', 'schedule', 'results', 'statistics'], array_column(VisitsHub::tabs($admin), 'key'));
        foreach (['ar', 'en'] as $locale) {
            foreach (['kobo', 'visits/schedule', 'visits/results', 'visits/statistics'] as $page) {
                $html = $this->get("/{$locale}/{$page}")->assertOk()->getContent();
                $this->assertSame(8, substr_count($html, 'data-section-tab='), "{$locale} {$page}"); // the four pages, the three data tabs and the ready reports tab (X16 M4)
            }
        }
    }

    public function test_me_visits_view_alone_is_not_offered_a_page_that_would_refuse_it(): void
    {
        // The results page needs applications.view + visits.view + me_visits.view together (VisitResultsService::cities).
        $account = $this->as('monitoring', ['visits.view', 'visits.statistics', 'visits.manage']);
        $this->assertSame([], VisitsHub::tabs($account));
        $this->assertNotContains('visits', $this->keys($account));
        $this->get('/ar/kobo')->assertForbidden();
        foreach (['schedule', 'results', 'statistics'] as $page) {
            $this->get("/ar/visits/{$page}")->assertForbidden();
        }
    }

    /** X17.1: the two rules stay apart; an account with only one of them still has the item, and it opens the page it may read. */
    public function test_the_forms_and_the_schedule_keep_their_own_rules_under_one_item(): void
    {
        $forms = $this->as('monitoring', ['visits.view', 'visits.statistics']);
        $this->assertSame(['kobo'], array_column(VisitsHub::tabs($forms), 'key'));
        $this->assertSame(route('kobo.index', ['locale' => 'ar']), collect(Navigation::for($forms))->flatten(1)->firstWhere('key', 'visits')['url']);
        $this->get('/ar/kobo')->assertOk();
        $this->get('/ar/visits/schedule')->assertForbidden();

        $viewer = $this->as('national_viewer');
        $this->assertSame('schedule', VisitsHub::tabs($viewer)[0]['key']);
        $this->get('/ar/kobo')->assertForbidden();
        $this->get('/ar/visits/schedule')->assertOk()->assertDontSee('data-section-tab="kobo"', false);
    }

    public function test_the_old_section_address_of_the_forms_opens_the_visits_section(): void
    {
        $admin = $this->as('administrator');
        $html = $this->get('/ar/explore?s=kobo&ds=search_kobo')->assertOk()->assertSee('data-section-tab="search_visit_dates"', false)->getContent();
        $this->assertMatchesRegularExpression('~data-section-tab="search_kobo"\s+aria-current="page"~', $html);
        $this->assertSame(['visits'], collect(Navigation::for($admin))->flatten(1)->where('current', true)->pluck('key')->all());
    }

    public function test_every_offered_tab_opens_for_every_role_and_the_item_opens_the_first(): void
    {
        foreach (WebAccount::where('username', 'like', 'role.%')->get() as $account) {
            $this->actingAs($account);
            $tabs = VisitsHub::tabs($account);
            $item = collect(Navigation::for($account))->flatten(1)->firstWhere('key', 'visits');
            $this->assertSame($tabs[0]['url'] ?? null, $item['url'] ?? null, $account->username);
            foreach ($tabs as $tab) {
                $this->get($tab['url'])->assertOk();
            }
        }
    }

    public function test_an_account_with_none_sees_no_item_and_every_tab_is_forbidden(): void
    {
        $guest = $this->as('guest');
        $keys = $this->keys($guest);
        foreach (['visits', 'visit_results', 'visitor_statistics'] as $key) {
            $this->assertNotContains($key, $keys);
        }
        foreach (['schedule', 'results', 'statistics'] as $page) {
            $this->get("/ar/visits/{$page}")->assertForbidden();
        }
    }

    public function test_statistics_stays_forbidden_without_its_capability_while_other_tabs_open(): void
    {
        $this->as('administrator', ['visits.statistics']);
        $this->get('/ar/visits/statistics')->assertForbidden();
        $this->get('/ar/visits/schedule')->assertOk();
    }
}
