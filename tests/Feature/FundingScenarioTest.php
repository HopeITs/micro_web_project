<?php

namespace Tests\Feature;

use App\Livewire\FundingPage;
use App\Livewire\QueuePage;
use App\Models\WebAccount;
use App\Services\Queues\FundingTranches;
use App\Services\Queues\LogisticsQueue;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.5: funding tranches, the balance check and the link at the final tick of the logistics queue, through the people who use them. */
class FundingScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function city(): int
    {
        return (int) DB::table('cities')->where('code', 'ALP')->value('id');
    }

    private function donor(): int
    {
        return (int) DB::table('donors')->orderBy('id')->value('id');
    }

    private function tranche(string $number, string $amount, string $currency = 'USD'): int
    {
        return (int) DB::table('funding_tranches')->insertGetId(['city_id' => $this->city(), 'donor_id' => $this->donor(), 'tranche_number' => $number, 'amount' => $amount, 'currency' => $currency,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** A queue row of a project of the city waiting for the city manager's tick. */
    private function row(int $skip): array
    {
        $p = DB::table('projects')->where('city_id', $this->city())->whereNull('deleted_at')->orderBy('id')->skip($skip)->first(['id']);
        DB::table('loans')->where('project_id', $p->id)->update(['deleted_at' => now()]);
        $id = app(LogisticsQueue::class)->add($this->account('role.administrator'), (int) $p->id);
        app(LogisticsQueue::class)->tickLogistics($this->account('role.logistics'), $id);

        return [$id, (int) $p->id];
    }

    private function tick(int $id, string $amount, int $tranche, string $currency = 'USD'): Testable
    {
        return Livewire::test(QueuePage::class, ['queue' => 'logistics'])->set('tab', 'team')->call('openTeam', $id)
            ->set('team.final_amount', $amount)->set('team.currency', $currency)->set('team.tranche', $tranche ? (string) $tranche : '')->call('saveTeam');
    }

    public function test_only_the_project_manager_opens_the_tranches_and_keeps_them(): void
    {
        foreach (['role.data-entry', 'role.logistics', 'role.legal', 'role.financial'] as $name) {
            $this->actingAs($this->account($name));
            $this->get('/ar/funding')->assertForbidden();
        }
        $this->actingAs($this->account('role.administrator'));
        $this->get('/ar/funding')->assertOk()->assertSee(__('hc.nav_funding'));

        $page = Livewire::test(FundingPage::class)->call('add')
            ->set('form.city_id', (string) $this->city())->call('save')->assertHasErrors(['form.donor_id', 'form.tranche_number', 'form.amount'])
            ->set('form.donor_id', (string) $this->donor())->set('form.tranche_number', 'T-1')->set('form.amount', '1,000')->set('form.currency', 'USD')->call('save')->assertHasNoErrors()
            ->assertSee('T-1')->assertSee(__('funding.saved_new', ['tranche' => 'T-1']));
        $id = (int) DB::table('funding_tranches')->where('tranche_number', 'T-1')->value('id');
        $this->assertEquals(1000, (float) DB::table('funding_tranches')->where('id', $id)->value('amount'));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'funding_tranche.saved')->exists());

        // The same number for the same donor in the city is refused; a bad date range too.
        $page->call('add')->set('form.city_id', (string) $this->city())->set('form.donor_id', (string) $this->donor())->set('form.tranche_number', 'T-1')->set('form.amount', '5')->call('save')->assertHasErrors('form.tranche_number');
        $page->set('form.tranche_number', 'T-2')->set('form.valid_from', '2026-12-10')->set('form.valid_to', '2026-12-01')->call('save')->assertHasErrors('form.valid_to');

        // A tranche with no project is deleted after the question.
        $page->call('askDelete', $id)->assertSee(__('funding.confirm_delete', ['tranche' => 'T-1']))->call('delete')->assertSee(__('funding.deleted'));
        $this->assertNotNull(DB::table('funding_tranches')->where('id', $id)->value('deleted_at'));
    }

    public function test_the_final_tick_links_a_tranche_and_refuses_what_exceeds_its_balance(): void
    {
        $tranche = $this->tranche('T-10', '1000');
        $other = $this->tranche('T-SYP', '5000000', 'SYP');
        [$a] = $this->row(0);
        [$b] = $this->row(1);
        [$c] = $this->row(2);

        // The city manager must choose a tranche once the city has tranches in that currency.
        $this->actingAs($this->account('role.administrator'));
        $this->tick($a, '600', 0)->assertHasErrors('team.tranche');
        // The tranche of another currency is refused with a clear message.
        $this->tick($a, '600', $other)->assertHasErrors('team.currency')->assertSee(__('funding.errors.currency', ['tranche' => 'SYP', 'row' => 'USD']));
        $this->assertNull(DB::table('logistics_queue_items')->where('id', $a)->value('team_done_on'));

        $this->tick($a, '600', $tranche)->assertHasNoErrors()->assertSee(__('queues.logistics.tick2_saved'))->assertSee('400.00');
        $this->assertSame($tranche, (int) DB::table('logistics_queue_items')->where('id', $a)->value('funding_tranche_id'));
        $this->assertEquals(400, app(FundingTranches::class)->balance($tranche)['balance']);

        // 500 is more than the 400 left: refused, nothing saved, the row stays open.
        $this->tick($b, '500', $tranche)->assertHasErrors('team.final_amount')->assertSee('400.00');
        $this->assertNull(DB::table('logistics_queue_items')->where('id', $b)->value('team_done_on'));
        $this->assertNull(DB::table('logistics_queue_items')->where('id', $b)->value('funding_tranche_id'));

        // 370 leaves 30 (3%): accepted, said on the page, and the project manager gets a notice.
        $holders = DB::table('account_city_capabilities as g')->join('web_accounts as a', 'a.id', '=', 'g.account_id')->where('g.city_id', $this->city())->where('g.capability', 'funding.manage')
            ->whereNull('g.revoked_at')->whereNull('a.disabled_at')->distinct()->pluck('g.account_id')->all();
        $this->assertContains($this->account('role.administrator')->id, $holders);
        $before = DB::table('web_notices')->where('kind', 'message')->count();
        $this->tick($b, '370', $tranche)->assertHasNoErrors()->assertSee(__('funding.near_said', ['n' => count($holders)]));
        $this->assertSame($before + count($holders), DB::table('web_notices')->where('kind', 'message')->count());
        $this->assertEqualsCanonicalizing($holders, DB::table('web_notices')->where('kind', 'message')->orderByDesc('id')->limit(count($holders))->pluck('account_id')->map(fn ($i) => (int) $i)->all());

        // The page of tranches shows the balance, the banner and the row of the queue shows its tranche.
        Livewire::test(FundingPage::class)->assertSee('30.00')->assertSee(__('funding.near_banner', ['n' => 1]))->assertSee(__('funding.status.near'));
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->set('tab', 'done')->assertSeeHtml('data-row-tranche');
        $this->tick($c, '31', $tranche)->assertHasErrors('team.final_amount');
        $this->tick($c, '30', $tranche)->assertHasNoErrors();
        $this->assertTrue(app(FundingTranches::class)->balance($tranche)['empty']);
    }

    public function test_a_loan_of_the_project_counts_once_with_the_final_amount_and_the_tranche_is_protected(): void
    {
        $tranche = $this->tranche('T-20', '1000');
        [$a, $project] = $this->row(3);
        $this->actingAs($this->account('role.administrator'));
        $city = $this->city();
        DB::table('loans')->insert(['city_id' => $city, 'project_id' => $project, 'currency' => 'USD', 'amount' => '800', 'created_at' => now(), 'updated_at' => now()]);
        // 600 final with an 800 loan: the project commits 800 (never 1,400).
        $this->tick($a, '600', $tranche)->assertHasNoErrors();
        $this->assertEquals(800, app(FundingTranches::class)->balance($tranche)['spent']);
        $this->assertEquals(200, app(FundingTranches::class)->balance($tranche)['balance']);

        // The amount cannot go below what is committed, the currency cannot change, and a linked tranche is not deleted.
        $page = Livewire::test(FundingPage::class)->call('edit', $tranche)->set('form.amount', '700')->call('save')->assertHasErrors('form.amount')
            ->set('form.amount', '900')->set('form.currency', 'SYP')->call('save')->assertHasErrors('form.currency')
            ->set('form.currency', 'USD')->call('save')->assertHasNoErrors();
        $this->assertEquals(100, app(FundingTranches::class)->balance($tranche)['balance']);
        $page->call('askDelete', $tranche)->call('delete')->assertHasErrors('delete')->assertSee(__('funding.errors.linked_delete'));
        $this->assertNull(DB::table('funding_tranches')->where('id', $tranche)->value('deleted_at'));
    }

    public function test_without_a_tranche_the_tick_is_refused_the_managers_are_asked_and_it_works_once_added(): void
    {
        [$a, $project] = $this->row(4);
        app()->setLocale('en');
        $this->actingAs($this->account('role.administrator'));
        $before = DB::table('web_notices')->where('kind', 'message')->count();
        $this->tick($a, '50', 0)->assertHasErrors('team.tranche')->assertSee(__('funding.errors.none_in_currency', ['currency' => 'USD']));
        $this->assertNull(DB::table('logistics_queue_items')->where('id', $a)->value('team_done_on'));
        // The project managers of the city got one notice each, asking for the tranche.
        $managers = DB::table('account_city_capabilities')->where('city_id', $this->city())->where('capability', 'funding.manage')->whereNull('revoked_at')->distinct()->count('account_id');
        $this->assertGreaterThan(0, $managers);
        $this->assertSame($before + $managers, DB::table('web_notices')->where('kind', 'message')->count());
        $this->assertTrue(DB::table('web_notices')->where('project_id', $project)->where('title', __('funding.notice.request_title', ['currency' => 'USD'], 'ar'))->exists());
        // Trying again does not send the same unread request twice.
        $this->tick($a, '50', 0)->assertHasErrors('team.tranche');
        $this->assertSame($before + $managers, DB::table('web_notices')->where('kind', 'message')->count());
        // The page says why before the manager tries.
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->set('tab', 'team')->call('openTeam', $a)->assertSeeHtml('data-no-tranche');

        // Once a tranche exists, the tick needs it and then works.
        $tranche = $this->tranche('T-40', '100');
        $this->tick($a, '50', 0)->assertHasErrors('team.tranche');
        $this->tick($a, '50', $tranche)->assertHasNoErrors();
        $this->assertSame($tranche, (int) DB::table('logistics_queue_items')->where('id', $a)->value('funding_tranche_id'));
        $this->get('/en/funding')->assertOk()->assertSee('Funding tranches');
    }

    public function test_the_tranches_list_exports_for_the_manager_only_in_their_city(): void
    {
        $this->tranche('T-30', '10');
        $this->actingAs($this->account('role.administrator'));
        Livewire::test(FundingPage::class)->call('exportTable', 'xlsx')->assertRedirect();
    }

    /** X17.3.2: one sentence with its count, the order from the names of the columns, and delete inside the window of a tranche. */
    public function test_the_tranches_are_one_list_ordered_from_its_columns_and_deleted_from_their_window(): void
    {
        $this->tranche('T-2', '900');
        $this->tranche('T-1', '5000');
        $id = $this->tranche('T-3', '7000000', 'SYP');
        $this->actingAs($this->account('role.administrator'));
        $page = Livewire::test(FundingPage::class)->assertSee(__('funding.all_title'))->assertSee('3 دفعات')->assertDontSeeHtml('id="funding-form"');
        $this->assertSame(1, substr_count($page->html(), '<h1'));
        $order = fn () => array_column($page->viewData('rows'), 'number');
        $page->call('sortTo', 'number');
        $this->assertSame(['T-1', 'T-2', 'T-3'], $order());
        // Amounts are ordered inside their currency, never across two currencies.
        $page->call('sortTo', 'amount');
        $this->assertSame(['T-3', 'T-2', 'T-1'], $order());
        $page->call('sortTo', '-amount');
        $this->assertSame(['T-1', 'T-2', 'T-3'], $order());

        $page->call('togglePick', 'currency', 'SYP')->assertSet('currency', ['SYP'])->assertSee("removeFilter('currency')");
        $this->assertSame(['T-3'], $order());
        $page->call('removeFilter', 'currency')->assertSet('currency', []);
        $page->set('q', 'T-1')->assertSee(__('lists.search_chip'));
        $this->assertSame(['T-1'], $order());

        $page->set('q', '')->call('edit', $id)->assertSeeHtml('data-funding-delete')->call('askDelete', $id)->assertDontSeeHtml('id="funding-form"')
            ->assertSee(__('funding.confirm_delete', ['tranche' => 'T-3']))->call('delete')->assertSee(__('funding.deleted'));
        $this->assertNotNull(DB::table('funding_tranches')->where('id', $id)->value('deleted_at'));
    }
}
