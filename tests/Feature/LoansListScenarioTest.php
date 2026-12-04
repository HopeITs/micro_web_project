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
        $this->get('/en/loans')->assertOk()->assertSee('Loans and funding')->assertSee('Add loan and funding');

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

    public function test_an_account_without_finance_view_is_refused_and_does_not_see_the_item(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.guest')->firstOrFail());
        $this->get('/ar')->assertOk()->assertDontSee(route('finance.loans', ['locale' => 'ar']), false);
        $this->get('/ar/loans')->assertForbidden();
    }
}
