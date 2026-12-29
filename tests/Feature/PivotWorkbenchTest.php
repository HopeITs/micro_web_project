<?php

namespace Tests\Feature;

use App\Livewire\PivotWorkbench;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\Reports\ReportExport;
use App\Services\Reports\ReportQuery;
use App\Support\Datasets\LoansSearchDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** M1 «تحليل»: the pivot workbench reads ReportQuery::table()'s numbers and keeps the city, money, field and export rules. */
class PivotWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function role(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** An account holding exactly these capabilities in one city. */
    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:pivot');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:pivot');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    /** A USD loan on a live project of the city, so the loans have two currencies. */
    private function usdLoan(string $city, float $amount): void
    {
        $project = DB::table('loans')->where('city_id', $this->city($city))->whereNull('deleted_at')->value('project_id');
        DB::table('loans')->insert(['city_id' => $this->city($city), 'project_id' => $project, 'currency' => 'USD', 'amount' => $amount,
            'returned_amount' => $amount, 'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, float> currency => sum of the loans the loans source reads (every city, or one), straight from its query */
    private function loanSums(?int $city = null): array
    {
        $dataset = new LoansSearchDataset;
        $query = $dataset->query()->withoutGlobalScopes();
        if ($city !== null) {
            $query->where('loans.city_id', $city);
        }

        return $query->whereNull('loans.deleted_at')->toBase()->reorder()->select(DB::raw($dataset->field('currency')->sql.' as cur'))
            ->selectRaw('SUM(loans.amount) as total')->groupBy('cur')->orderBy('cur')->pluck('total', 'cur')->map(fn ($v) => (float) $v)->all();
    }

    /** @return array<string, float> currency => grand total of the measure m2 shown by the workbench */
    private function grandByCurrency($component): array
    {
        $out = [];
        foreach ($component->viewData('slices') as $pivot) {
            $out[(string) $pivot['currency']] = (float) $pivot['grand']['m2']['value'];
        }

        return $out;
    }

    public function test_a_table_without_a_column_field_still_shows_its_numbers(): void
    {
        $this->role('role.administrator');
        // X17: rows and values only: every value and the total are links (this page's address with the cell; go = the value, k = the currency)
        Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->call('addValue', 'sum', 'amount')
            ->assertSet('columnField', null)
            ->assertSeeHtml('data-stat-table')->assertSeeHtml('&amp;go=m1&amp;k=%3DSYP');
    }

    public function test_a_number_opens_the_loans_or_instalments_list_of_its_own_section(): void
    {
        $this->role('role.administrator');
        $city = (string) DB::table('cities')->where('code', 'ALP')->value('id');
        foreach (['search_loans', 'installments'] as $source) {
            $component = Livewire::test(PivotWorkbench::class, ['datasets' => [$source]]);
            $component->call('drill', $city, null, 'SYP');
            $url = urldecode((string) ($component->effects['redirect'] ?? ''));
            // X17: the records list of the source, in the finance section (it can hold every condition, so the count is the number's)
            $this->assertStringContainsString(route('explore.index', ['locale' => app()->getLocale(), 'ds' => $source, 's' => 'finance']), $url);
            $this->assertStringContainsString('f[city][values][0]='.$city, $url);
            $this->assertStringContainsString('f[currency][values][0]=SYP', $url);
            $this->get($url)->assertOk();
        }
    }

    public function test_the_numbers_are_the_engines_and_amounts_are_never_added_across_currencies(): void
    {
        $this->usdLoan('DAM', 777);
        $admin = $this->role('role.administrator');
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans', 'installments']])
            ->assertSet('source', 'search_loans')
            ->call('addValue', 'sum', 'amount')
            ->call('addField', 'columns', 'state')
            ->call('addField', 'rows', 'loan_date');
        // By city, the count and the amount; then the state as columns and the loan year under the city.
        $this->assertSame(['city', 'loan_date'], array_column($component->get('rowFields'), 'field'));
        $this->assertSame([['type' => 'count', 'field' => null, 'percent' => null], ['type' => 'sum', 'field' => 'amount', 'percent' => null]], $component->get('values'));

        $engine = app(ReportQuery::class)->table($admin, new LoansSearchDataset, ReportSpec::fromArray([
            'rows' => ['field' => 'city'], 'subrows' => [['field' => 'loan_date', 'grain' => 'year']], 'columns' => ['field' => 'state'],
            'measures' => [['key' => 'm1', 'type' => 'count'], ['key' => 'm2', 'type' => 'sum', 'field' => 'amount']],
        ]));
        $shown = $component->viewData('slices');
        $this->assertCount(count($engine->slices), $shown);
        $engine = $engine->sorted('m1', 'desc', 0, [2]); // X17: largest first, the years in their order
        foreach (array_keys($engine->slices) as $i) {
            $expected = $engine->pivot($i);
            $this->assertSame($expected['grand'], $shown[$i]['grand']);
            $this->assertSame($expected['rows'], $shown[$i]['rows']);
            $this->assertSame($expected['colTotals'], $shown[$i]['colTotals']);
        }

        // One table per currency; each sum is that currency's alone.
        $sums = $this->loanSums();
        $this->assertSame(['SYP', 'USD'], array_keys($this->grandByCurrency($component)));
        $this->assertEqualsWithDelta(777.0, $this->grandByCurrency($component)['USD'], 0.001);
        foreach ($this->grandByCurrency($component) as $currency => $total) {
            $this->assertEqualsWithDelta($sums[$currency], $total, 0.001);
        }

        // Order by the amount, largest first, and only the largest 5 cities: the grand total still covers everything.
        $component->call('setSort', 'm2', 'desc')->call('setTop', 5);
        $syp = collect($component->viewData('slices'))->firstWhere('currency', 'SYP');
        $outer = array_values(array_filter($syp['rows'], fn ($r) => $r['level'] === 1));
        $totals = array_map(fn ($r) => $r['total']['m2']['value'], $outer);
        $sorted = $totals;
        rsort($sorted);
        $this->assertSame($sorted, $totals);
        $this->assertEqualsWithDelta($sums['SYP'], $syp['grand']['m2']['value'], 0.001);

        $this->get('/ar/analyze')->assertOk()->assertSee(__('pivot.title'))->assertSee(__('pivot.rows'));
        $this->get('/en/analyze')->assertOk()->assertSee('More options');
    }

    public function test_a_city_without_permission_is_never_included_even_when_asked_for(): void
    {
        $this->accountWith('pivot.dam', 'DAM', ['projects.view', 'applications.view', 'finance.view']);
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->call('addValue', 'sum', 'amount')
            ->set('cities', [$this->city('ALP'), $this->city('DAM')]);
        $this->assertSame([$this->city('DAM')], $component->get('cities'));
        $this->assertSame([$this->city('DAM')], $component->viewData('table')->cities);
        $this->assertEqualsWithDelta($this->loanSums($this->city('DAM')), $this->grandByCurrency($component), 0.001);
        $this->assertNotEquals($this->loanSums($this->city('DAM')), $this->loanSums());

        // Only another city chosen: nothing of it is read; the numbers stay the account's own city.
        $component->set('cities', [$this->city('ALP')]);
        $this->assertSame([], $component->get('cities'));
        $this->assertSame([$this->city('DAM')], $component->viewData('table')->cities);
    }

    public function test_a_role_without_finance_cannot_read_loan_data(): void
    {
        $this->role('role.data-entry');
        Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans', 'installments']])->assertForbidden();

        // The central page offers only what the role reads; a loans source sent by the browser is not taken.
        $component = Livewire::test(PivotWorkbench::class)->call('setSource', 'search_loans');
        $this->assertNotSame('search_loans', $component->get('source'));
        $this->assertArrayNotHasKey('search_loans', $component->viewData('sources'));
        $this->assertArrayNotHasKey('installments', $component->viewData('sources'));
        $component->set('source', 'installments');
        $this->assertNotSame('installments', $component->get('source'));
    }

    public function test_a_tampered_field_key_is_refused(): void
    {
        $this->role('role.administrator');
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']]);
        $before = $component->get('rowFields');

        // A contact number, a name and an unknown key are never grouping fields; nor is a text field a value.
        foreach (['mobile', 'beneficiary', 'no_such_field'] as $key) {
            $component->call('addField', 'rows', $key)->assertSet('error', __('pivot.field_refused'))->assertSet('rowFields', $before);
        }
        $component->call('addValue', 'sum', 'beneficiary')->assertSet('error', __('pivot.field_refused'));
        $this->assertCount(1, $component->get('values'));

        // State sent straight from the browser is checked again before any query.
        $component->set('rowFields', [['field' => 'mobile', 'grain' => null], ['field' => 'city', 'grain' => 'month']])
            ->set('columnField', ['field' => 'beneficiary', 'grain' => null])
            ->set('values', [['type' => 'sum', 'field' => 'mobile', 'percent' => null], ['type' => 'drop table', 'field' => null, 'percent' => null]]);
        $this->assertSame([['field' => 'city', 'grain' => null]], $component->get('rowFields'));
        $this->assertNull($component->get('columnField'));
        $this->assertNotContains('mobile', array_column($component->get('values'), 'field'));
        $this->assertNotContains('drop table', array_column($component->get('values'), 'type'));
        $this->assertSame(__('pivot.field_refused'), $component->get('error'));
    }

    public function test_the_export_follows_the_export_capability_and_shows_each_currency_apart(): void
    {
        $this->usdLoan('DAM', 777);
        $admin = $this->role('role.administrator');
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->call('addValue', 'sum', 'amount')->call('exportPivot', 'csv');
        $url = $component->effects['redirect'] ?? null;
        $this->assertIsString($url);
        $this->assertMatchesRegularExpression('#/reports/export/[A-Za-z0-9]{40}$#', $url);

        $response = $this->get($url)->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('USD', $csv);
        $this->assertStringContainsString('777', $csv);
        $this->assertStringContainsString('SYP', $csv);
        $this->assertTrue(DB::table('account_audit_events')->where('actor_account_id', $admin->id)->where('event_type', 'reports.exported')
            ->where('decision_locator', 'like', '%ds:search_loans%')->exists());
        // The token is single use.
        $this->get($url)->assertNotFound();

        // Legal reads finance but may not export it.
        $legal = $this->role('role.legal');
        $this->assertFalse(app(ReportExport::class)->allowed($legal, 'search_loans'));
        Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->assertSet('source', 'search_loans')
            ->call('exportPivot', 'xlsx')->assertForbidden();
    }
}
