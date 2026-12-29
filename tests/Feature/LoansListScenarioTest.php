<?php

namespace Tests\Feature;

use App\Livewire\LoansList;
use App\Livewire\ProjectPicker;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\ProjectNumberAllocator;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X7 T7c (owner request): the Loans and funding list in the Finance section with the add (+) button, like the special cases page. */
class LoansListScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    /** A project with a state in force in the city (the loans list only shows those). */
    private function project(int $city): object
    {
        return DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->where('p.city_id', $city)->whereNull('p.deleted_at')->orderBy('p.id')->first(['p.id', 'p.city_id', 'p.project_number']);
    }

    private function loan(object $project, int $amount): void
    {
        DB::table('loans')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => $amount, 'returned_amount' => $amount,
            'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function number(object $project): string
    {
        return ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $project->city_id)->value('code'), (int) $project->project_number);
    }

    /** An account holding exactly these capabilities in one city (already past the first sign-in). */
    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:loans-list');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:loans-list');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    public function test_finance_manager_sees_the_item_the_list_the_add_button_and_reaches_the_finance_page(): void
    {
        $dam = $this->project($this->city('DAM'));
        $this->loan($dam, 1234);
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());

        $url = route('finance.loans', ['locale' => 'ar']);
        $this->get('/ar')->assertOk()->assertSee($url, false);
        $page = $this->get('/ar/loans')->assertOk()->assertSee(__('finance.loans.title', [], 'ar'))->assertSee(__('hc.nav_add_loan', [], 'ar'))
            ->assertSee($this->number($dam))->assertSee(route('finance.show', ['locale' => 'ar', 'project' => $dam->id]), false);
        $page->assertSee(__('hc.search_multi_hint', [], 'ar'));
        $this->get('/en/loans')->assertOk()->assertSee('Loans and instalments')->assertSee('Add loan and funding');

        // The picker of the add button finds a project by its number and opens its finance page.
        Livewire::test(ProjectPicker::class, ['target' => 'finance.show', 'capability' => 'finance.manage', 'label' => __('hc.nav_add_loan')])
            ->set('term', $this->number($dam))->assertSee(route('finance.show', ['locale' => app()->getLocale(), 'project' => $dam->id]), false);

        // One row per loan, search by project number, no national number or mobile column by default.
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
        $list = Livewire::test(LoansList::class);
        $this->assertContains((int) $dam->id, collect($list->viewData('rows')->items())->pluck('id')->map(fn ($id) => (int) DB::table('loans')->where('id', $id)->value('project_id'))->all());
        $list->set('search', $this->number($dam))->assertSee($this->number($dam));
        $this->assertNotContains('mobile', array_column($list->viewData('table')['columns'], 'key'));
    }

    public function test_a_view_only_account_sees_its_city_loans_without_the_add_button_and_other_cities_stay_out(): void
    {
        $dam = $this->project($this->city('DAM'));
        $other = DB::table('cities')->where('id', '!=', $dam->city_id)->pluck('id')->map(fn ($id) => $this->project((int) $id))->filter()->first();
        $this->assertNotNull($other, 'the sample data has a second city with a project');
        $this->loan($dam, 111);
        $this->loan($other, 222);
        $this->accountWith('qa.loans', 'DAM', ['projects.view', 'applications.view', 'finance.view']);
        app(CityContext::class)->restrictTo([$dam->city_id]);

        $this->get('/ar')->assertOk()->assertSee(route('finance.loans', ['locale' => 'ar']), false);
        $this->get('/ar/loans')->assertOk()->assertSee($this->number($dam))->assertDontSee($this->number($other))->assertDontSee(__('hc.nav_add_loan', [], 'ar'));
        $rows = Livewire::test(LoansList::class)->viewData('rows');
        $this->assertSame([(int) $dam->city_id], collect($rows->items())->map(fn ($r) => (int) DB::table('loans')->where('id', $r->id)->value('city_id'))->unique()->values()->all());
    }

    /** X7 T8a, X17.2.4 look: tabs with counts, search and ask, cities, the conditions panel, chips, columns. */
    public function test_the_list_bar_tabs_cities_ask_and_drawer_filter_the_loans(): void
    {
        foreach (DB::table('cities')->pluck('id') as $city) {
            if ($p = $this->project((int) $city)) {
                $this->loan($p, 500);
            }
        }
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $html = $this->get('/ar/loans')->assertOk()->getContent();
        foreach (['data-list-screen', 'hc-l-tabs', 'data-tab="all"', 'data-ask="search"', 'data-open="filters"', 'data-conditions-panel', 'data-cities', 'column-picker-panel'] as $part) {
            $this->assertStringContainsString($part, $html, $part);
        }
        $this->get('/en/loans')->assertOk()->assertSee(__('lists.add_condition_label', [], 'en'))->assertSee(__('lists.search_hint', [], 'en'));

        // Tabs: "all" counts every loan shown; each stage counts its loans and, clicked, narrows the list to exactly that many.
        $list = Livewire::test(LoansList::class);
        $bar = $list->viewData('listBar');
        $total = $list->viewData('rows')->total();
        $this->assertSame('all', $bar['tabs'][0]['key']);
        $this->assertTrue($bar['tabs'][0]['active']);
        $this->assertSame($total, $bar['tabs'][0]['count']);
        $this->assertGreaterThan(0, $total);
        $stage = collect($bar['tabs'])->first(fn ($t) => $t['key'] !== 'all' && $t['count'] > 0);
        $this->assertNotNull($stage);
        $this->assertLessThanOrEqual($total, collect($bar['tabs'])->where('key', '!=', 'all')->sum('count'));
        $list->call('selectTab', $stage['key']);
        $this->assertSame($stage['count'], $list->viewData('rows')->total());
        $this->assertTrue(collect($list->viewData('listBar')['tabs'])->firstWhere('key', $stage['key'])['active']);
        $this->assertSame($total, $list->viewData('listBar')['tabs'][0]['count'], 'the tab counts leave their own filter out');
        $list->call('selectTab', 'all');
        $this->assertArrayNotHasKey('state', $list->get('filters'));

        // Cities menu: the account's cities, one ticked narrows the list and the tab counts.
        $cities = $list->viewData('listBar')['cities'];
        $this->assertGreaterThan(1, count($cities));
        $dam = $this->city('DAM');
        $list->call('toggleCity', $dam);
        $this->assertSame([(string) $dam], $list->viewData('listBar')['chosen_cities']);
        $rows = $list->viewData('rows');
        $this->assertSame([$dam], collect($rows->items())->map(fn ($r) => (int) DB::table('loans')->where('id', $r->id)->value('city_id'))->unique()->values()->all());
        $this->assertSame($rows->total(), $list->viewData('listBar')['tabs'][0]['count']);

        // Drawer: a filter set there becomes a chip with its remove button, and Clear removes everything.
        $list->call('toggleFilterValue', 'currency', 'USD');
        $this->assertSame(['currency'], array_column($list->viewData('listBar')['chips'], 'key'));
        $list->assertSee(__('hc.filter_remove', ['field' => __('search.columns.currency')]));
        $list->call('clearFilters')->assertSet('cities', [])->assertSet('filters', []);

        // Ask: the question becomes filters (the city it names goes to the city menu); unknown words are named.
        $alp = $this->city('ALP');
        $list->set('search', 'المشاريع الممولة في حلب')->call('askSearch')->assertSet('search', '')->assertSet('askNote', '');
        $this->assertArrayHasKey('state', $list->get('filters'));
        $this->assertArrayNotHasKey('city', $list->get('filters'));
        $this->assertSame([$alp], array_map('intval', $list->get('cities')));
        $list->set('search', 'zzzxq qqqzz')->call('askSearch')->assertSet('askNote', __('ask.nothing_understood'));
        $list->set('search', 'zzzxq')->assertSet('askNote', '');
    }

    public function test_an_account_without_finance_view_is_refused_and_does_not_see_the_item(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.guest')->firstOrFail());
        $this->get('/ar')->assertOk()->assertDontSee(route('finance.loans', ['locale' => 'ar']), false);
        $this->get('/ar/loans')->assertForbidden();
    }

    /** X17.2.4: one heading that says the conditions, chips that take them out, totals per currency, and Excel of the picked rows only. */
    public function test_the_list_screen_says_its_conditions_adds_up_and_exports_the_picked_rows(): void
    {
        $dam = $this->project($this->city('DAM'));
        $other = $this->project($this->city('ALP'));
        $this->loan($dam, 1000);
        $this->loan($dam, 300);
        $this->loan($other, 70);
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $html = $this->get('/ar/loans')->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<h1\b/', $html));
        $this->assertStringContainsString(__('lists.all.search_loans', [], 'ar'), $html);

        $list = Livewire::withQueryParams(['cities' => [$dam->city_id], 'f' => ['currency' => ['op' => 'in', 'values' => ['USD']]]])->test(LoansList::class);
        $screen = $list->viewData('screen');
        $city = DB::table('cities')->where('id', $dam->city_id)->value(app()->isLocale('en') ? 'name_en' : 'name_ar');
        $this->assertStringContainsString($city, $screen['title']);
        $this->assertStringContainsString('USD', $screen['title']);
        $this->assertSame(['city', 'currency'], array_column($screen['chips'], 'key'));
        $sum = (float) DB::table('loans')->where('city_id', $dam->city_id)->where('currency', 'USD')->whereNull('deleted_at')->sum('amount');
        $this->assertContains(number_format($sum).' USD', array_column($screen['figures'], 'value'));

        // The ticks stay while the page turns or the order changes, and go when the conditions change.
        $ids = DB::table('loans')->where('project_id', $dam->id)->orderByDesc('id')->limit(2)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $list->call('setColumnFilter', 'city', '')->assertSet('cities', [])->set('picked', $ids)->call('sortTo', '-amount')->assertSet('picked', $ids);
        $list->call('exportTable', 'csv')->assertSet('error', null);
        $body = $this->get($list->effects['redirect'])->assertOk()->streamedContent();
        $this->assertCount(3, preg_split('/\r\n/', trim($body)), 'a heading and the two picked rows');
        $list->call('toggleColumnValue', 'currency', 'USD')->assertSet('picked', []);

        // Every row but one.
        $total = $list->viewData('rows')->total();
        $list->set('pickedAll', true)->set('picked', [$ids[0]])->call('exportTable', 'csv');
        $this->assertCount($total, preg_split('/\r\n/', trim($this->get($list->effects['redirect'])->streamedContent())));
    }

    public function test_who_only_reads_finance_gets_no_paid_or_left_total_and_no_tick_boxes(): void
    {
        $dam = $this->project($this->city('DAM'));
        $this->loan($dam, 111);
        $this->accountWith('qa.loans.read', 'DAM', ['projects.view', 'applications.view', 'finance.view']);
        app(CityContext::class)->restrictTo([$dam->city_id]);
        $list = Livewire::test(LoansList::class)->assertDontSeeHtml('data-pick-shown')->assertDontSeeHtml('data-analyze');
        $labels = array_column($list->viewData('screen')['figures'], 'label');
        $this->assertContains(__('hc.loan_amount'), $labels);
        $this->assertNotContains(__('search.columns.paid'), $labels);
        $this->assertNotContains(__('search.columns.remaining'), $labels);
        $list->assertDontSee(__('search.columns.paid'))->assertDontSee(__('search.columns.remaining'));
    }
}
