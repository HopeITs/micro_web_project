<?php

namespace Tests\Feature;

use App\Livewire\ProjectPicker;
use App\Livewire\PurchasesList;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\ProjectNumberAllocator;
use App\Support\CityContext;
use App\Support\Datasets\PurchasesListDataset;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X7 T12a (owner request): the Purchasing list in the Finance section with the add (+) button, like the loans list. */
class PurchasesListScenarioTest extends TestCase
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

    private function project(int $city): object
    {
        return DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->where('p.city_id', $city)->whereNull('p.deleted_at')->orderBy('p.id')->first(['p.id', 'p.city_id', 'p.project_number']);
    }

    private function category(string $name): int
    {
        return (int) DB::table('purchasing_categories')->insertGetId(['name_ar' => $name, 'name_en' => $name, 'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function purchase(object $project, string $item, ?int $category = null, string $currency = 'USD', int $qty = 2, string $price = '10.50'): void
    {
        DB::table('purchases')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'item_name' => $item, 'purchasing_category_id' => $category,
            'quantity' => $qty, 'price' => $price, 'currency' => $currency, 'trader_name' => 'Trader '.$item, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function number(object $project): string
    {
        return ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $project->city_id)->value('code'), (int) $project->project_number);
    }

    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:purchases-list');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:purchases-list');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    /** @return array{0: object, 1: object} a project in DAM and one in another city */
    private function twoCities(): array
    {
        $dam = $this->project($this->city('DAM'));
        $other = DB::table('cities')->where('id', '!=', $dam->city_id)->pluck('id')->map(fn ($id) => $this->project((int) $id))->filter()->first();
        $this->assertNotNull($other);

        return [$dam, $other];
    }

    public function test_legal_sees_the_list_the_add_button_and_reaches_the_purchasing_page_both_languages(): void
    {
        $dam = $this->project($this->city('DAM'));
        $this->purchase($dam, 'Sewing machine');
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $this->get('/ar/purchases')->assertOk()->assertSee(__('purchases_list.title', [], 'ar'))->assertSee(__('purchases_list.add', [], 'ar'))
            ->assertSee($this->number($dam))->assertSee('Sewing machine')->assertSee(route('purchasing.show', ['locale' => 'ar', 'project' => $dam->id]), false)
            ->assertSee(__('hc.search_multi_hint', [], 'ar'));
        $this->get('/en/purchases')->assertOk()->assertSee('Purchasing')->assertSee('Add purchase');

        Livewire::test(ProjectPicker::class, ['target' => 'purchasing.show', 'capability' => 'purchasing.manage', 'label' => __('purchases_list.add')])
            ->set('term', $this->number($dam))->assertSee(route('purchasing.show', ['locale' => app()->getLocale(), 'project' => $dam->id]), false);

        $list = Livewire::test(PurchasesList::class);
        $keys = array_column($list->viewData('table')['columns'], 'key');
        $this->assertContains('item', $keys);
        foreach (['mobile', 'national_number'] as $private) {
            $this->assertNotContains($private, $keys);
            $this->assertNull((new PurchasesListDataset)->field($private));
        }
    }

    public function test_accounts_without_purchasing_view_get_403_and_a_view_only_account_has_no_add_button(): void
    {
        foreach (['role.guest', 'role.financial'] as $name) {
            $this->actingAs(WebAccount::where('username', $name)->firstOrFail());
            $this->get('/ar/purchases')->assertForbidden();
        }
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'access.denied', 'outcome' => 'denied']);

        [$dam] = $this->twoCities();
        $this->purchase($dam, 'Drill');
        $this->accountWith('qa.purchases.view', 'DAM', ['projects.view', 'applications.view', 'purchasing.view']);
        app(CityContext::class)->restrictTo([$dam->city_id]);
        $this->get('/ar/purchases')->assertOk()->assertSee('Drill')->assertDontSee(__('purchases_list.add', [], 'ar'));
    }

    public function test_only_the_accounts_cities_appear(): void
    {
        [$dam, $other] = $this->twoCities();
        $this->purchase($dam, 'Item in DAM');
        $this->purchase($other, 'Item elsewhere');
        $this->accountWith('qa.purchases.city', 'DAM', ['projects.view', 'applications.view', 'purchasing.view']);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $this->get('/ar/purchases')->assertOk()->assertSee('Item in DAM')->assertDontSee('Item elsewhere');
        $rows = Livewire::test(PurchasesList::class)->viewData('rows');
        $this->assertSame([(int) $dam->city_id], collect($rows->items())->map(fn ($r) => (int) DB::table('purchases')->where('id', $r->id)->value('city_id'))->unique()->values()->all());
    }

    public function test_tabs_search_cities_and_filters_narrow_the_list(): void
    {
        [$dam, $other] = $this->twoCities();
        $tools = $this->category('Tools');
        $cloth = $this->category('Cloth');
        $this->purchase($dam, 'Hammer', $tools);
        $this->purchase($dam, 'Saw', $tools, 'SYP');
        $this->purchase($other, 'Fabric', $cloth);
        $this->purchase($other, 'Loose item');
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $list = Livewire::test(PurchasesList::class);
        $bar = $list->viewData('listBar');
        $this->assertSame('all', $bar['tabs'][0]['key']);
        $this->assertSame(4, $bar['tabs'][0]['count']);
        $this->assertSame(['all', (string) $tools, (string) $cloth], array_column($bar['tabs'], 'key'));
        $this->assertSame([2, 1], [$bar['tabs'][1]['count'], $bar['tabs'][2]['count']]);

        $list->call('selectTab', (string) $tools);
        $this->assertSame(2, $list->viewData('rows')->total());
        $this->assertSame(4, $list->viewData('listBar')['tabs'][0]['count'], 'tab counts leave their own filter out');
        $list->call('selectTab', 'all');
        $this->assertSame(4, $list->viewData('rows')->total());

        $list->call('toggleFilterValue', 'currency', 'SYP');
        $this->assertSame(1, $list->viewData('rows')->total());
        $this->assertSame(['currency'], array_column($list->viewData('listBar')['chips'], 'key'));
        $list->call('clearFilters')->assertSet('filters', []);

        $list->call('toggleCity', (int) $other->city_id);
        $this->assertSame(2, $list->viewData('rows')->total());
        $list->call('clearFilters')->set('search', $this->number($dam));
        $names = collect($list->viewData('rows')->items())->pluck('id')->map(fn ($id) => DB::table('purchases')->where('id', $id)->value('item_name'))->all();
        $this->assertContains('Hammer', $names);
        $this->assertGreaterThanOrEqual(1, count($names));
    }

    public function test_the_export_holds_exactly_the_filtered_rows_and_needs_reports_export(): void
    {
        [$dam, $other] = $this->twoCities();
        $this->purchase($dam, 'Hammer');
        $this->purchase($dam, 'Saw', null, 'SYP');
        $this->purchase($other, 'Fabric');
        $this->accountWith('qa.purchases.export', 'DAM', ['projects.view', 'applications.view', 'purchasing.view', 'reports.export']);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $page = Livewire::test(PurchasesList::class)->call('toggleFilterValue', 'currency', 'USD')->call('exportTable', 'csv');
        $url = $page->effects['redirect'];
        $this->assertStringNotContainsString('search', $url);
        $body = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Hammer', $body);
        $this->assertStringNotContainsString('Saw', $body, 'the currency filter applies');
        $this->assertStringNotContainsString('Fabric', $body, 'another city never leaves');
        $this->get($url)->assertNotFound(); // single use

        // Legal reads purchasing but holds no reports.export: no export.
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        Livewire::test(PurchasesList::class)->call('exportTable', 'csv')->assertForbidden();
    }

    /** X17.2.4: the title says the category, totals stay apart per currency, an unknown currency is said and never guessed. */
    public function test_the_list_screen_title_totals_and_picked_export(): void
    {
        [$dam] = $this->twoCities();
        $tools = $this->category('Tools');
        $this->purchase($dam, 'Hammer', $tools, 'USD', 2, '10.50');
        $this->purchase($dam, 'Saw', $tools, 'SYP', 1, '3000');
        $this->purchase($dam, 'Old lamp', null, 'USD', 1, '7');
        DB::table('purchases')->where('item_name', 'Old lamp')->update(['currency' => null]);
        $this->accountWith('qa.purchases.screen', 'DAM', ['projects.view', 'applications.view', 'purchasing.view', 'reports.export']);
        app(CityContext::class)->restrictTo([$dam->city_id]);

        $this->assertSame(1, preg_match_all('/<h1\b/', (string) $this->get('/ar/purchases')->assertOk()->getContent()));
        $list = Livewire::test(PurchasesList::class);
        $this->assertSame(__('lists.all.purchases_list'), $list->viewData('screen')['title']);
        $values = array_column($list->viewData('screen')['figures'], 'value');
        $this->assertSame(['3', '7 '.__('lists.no_currency'), '3,000 '.__('lists.syp'), '21 USD'], $values);
        $list->call('setColumns', ['item', 'price'])->assertSee(__('lists.no_currency'));

        $list->call('selectTab', (string) $tools);
        $this->assertStringContainsString('Tools', $list->viewData('screen')['title']);
        $id = (string) DB::table('purchases')->where('item_name', 'Saw')->value('id');
        $list->set('picked', [$id])->call('exportTable', 'csv');
        $body = $this->get($list->effects['redirect'])->assertOk()->streamedContent();
        $this->assertStringContainsString('Saw', $body);
        $this->assertStringNotContainsString('Hammer', $body);
    }
}
