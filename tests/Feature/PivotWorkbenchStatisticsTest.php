<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\Reports\ReportQuery;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\LoansSearchDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** W1 «تحليل»: every statistic (median, recorded / not recorded), ranges and value groups, AND / OR conditions, chart kinds and saved views. */
class PivotWorkbenchStatisticsTest extends TestCase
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

    private function admin(): WebAccount
    {
        $account = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** @return array<string, list<float>> currency => the loan amounts the loans source reads (every city, or one) */
    private function amounts(?int $city = null): array
    {
        $dataset = new LoansSearchDataset;
        $query = $dataset->query()->withoutGlobalScopes()->whereNull('loans.deleted_at')->whereNotNull('loans.amount');
        if ($city !== null) {
            $query->where('loans.city_id', $city);
        }
        $out = [];
        foreach ($query->toBase()->reorder()->select(DB::raw($dataset->field('currency')->sql.' as cur'), 'loans.amount')->get() as $row) {
            $out[(string) $row->cur][] = (float) $row->amount;
        }

        return $out;
    }

    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    private function usdLoans(string $city, array $amounts): void
    {
        $project = DB::table('loans')->where('city_id', $this->city($city))->whereNull('deleted_at')->value('project_id');
        foreach ($amounts as $amount) {
            DB::table('loans')->insert(['city_id' => $this->city($city), 'project_id' => $project, 'currency' => 'USD', 'amount' => $amount,
                'returned_amount' => $amount, 'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_the_median_is_exact_per_currency_and_city_scoped(): void
    {
        $this->usdLoans('DAM', [100, 300, 1000, 50]);
        $admin = $this->admin();
        $table = app(ReportQuery::class)->table($admin, new LoansSearchDataset, ReportSpec::fromArray([
            'rows' => ['field' => 'city'],
            'measures' => [['key' => 'm1', 'type' => 'median', 'field' => 'amount'], ['key' => 'm2', 'type' => 'filled', 'field' => 'amount'],
                ['key' => 'm3', 'type' => 'empty', 'field' => 'note'], ['key' => 'm4', 'type' => 'count']],
        ]));
        $amounts = $this->amounts();
        $this->assertSame(['SYP', 'USD'], array_column($table->slices, 'currency'));
        foreach (array_keys($table->slices) as $i) {
            $pivot = $table->pivot($i);
            $currency = $pivot['currency'];
            $this->assertEqualsWithDelta(self::median($amounts[$currency]), $pivot['grand']['m1']['value'], 0.001, $currency);
            $this->assertEqualsWithDelta(count($amounts[$currency]), $pivot['grand']['m2']['value'], 0.001);
            $this->assertLessThanOrEqual($pivot['grand']['m4']['value'], $pivot['grand']['m3']['value']);
        }
        $this->assertEqualsWithDelta(200.0, $table->pivot(1)['grand']['m1']['value'], 0.001); // 50, 100, 300, 1000

        // Per row too: each city's own median.
        $dam = (string) $this->city('DAM');
        $syp = $table->pivot(0);
        $row = collect($syp['rows'])->firstWhere('key', $dam);
        $this->assertEqualsWithDelta(self::median($this->amounts($this->city('DAM'))['SYP']), $row['total']['m1']['value'], 0.001);

        // An account of one city: the median reads that city alone.
        $account = app(AccountProvisioner::class)->createPlain('w1.dam', null, Hash::make('password'), 'test:w1');
        foreach (['projects.view', 'applications.view', 'finance.view'] as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city('DAM'), $capability, 'test:w1');
        }
        $own = app(ReportQuery::class)->table($account->fresh(), new LoansSearchDataset, ReportSpec::fromArray([
            'rows' => ['field' => 'state'], 'measures' => [['key' => 'm1', 'type' => 'median', 'field' => 'amount']],
        ]));
        $this->assertSame([$this->city('DAM')], $own->cities);
        $this->assertEqualsWithDelta(self::median($this->amounts($this->city('DAM'))['SYP']), $own->pivot(0)['grand']['m1']['value'], 0.001);
    }

    public function test_statistics_are_refused_on_sensitive_fields_and_offered_per_field(): void
    {
        $this->admin();
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']]);
        $component->call('addValue', '', 'amount');
        $this->assertSame(['type' => 'sum', 'field' => 'amount', 'percent' => null], $component->get('values')[1]); // X17: the first look holds the count only
        $component->call('setValueType', 1, 'median')->call('addValue', '', 'note');
        $this->assertSame(['median', 'filled'], array_column(array_slice($component->get('values'), 1), 'type'));
        $this->assertSame(__('report_builder.measure_median').': '.__('hc.loan_amount'), $component->viewData('table')->measureHeads()[1]['label']);
        // A text field takes only the counts; a contact or name field nothing at all.
        $component->call('setValueType', 2, 'sum');
        $this->assertSame('filled', $component->get('values')[2]['type']);
        foreach (['mobile', 'beneficiary'] as $key) {
            $component->call('addValue', 'filled', $key)->assertSet('error', __('pivot.field_refused'));
        }
        $this->assertCount(3, $component->get('values'));

        // The engine refuses them too, and a median of a field that is not a number.
        foreach ([['filled', 'mobile'], ['empty', 'beneficiary'], ['median', 'note'], ['median', null]] as [$type, $field]) {
            $this->assertThrows(fn () => ReportSpec::fromArray(['rows' => ['field' => 'state'], 'measures' => [['key' => 'm1', 'type' => $type, 'field' => $field]]])
                ->validate(new LoansSearchDataset), InvalidQuerySpec::class);
        }
    }

    public function test_numbers_and_money_group_as_ranges_and_options_as_named_groups(): void
    {
        $this->usdLoans('DAM', [100, 300, 1000]);
        $this->admin();
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])
            ->call('addField', 'rows', 'amount');
        $amountRow = $component->get('rowFields')[1];
        $this->assertSame('amount', $amountRow['field']);
        $this->assertNotEmpty($amountRow['bands']);

        // The person types the limits; amounts are split by currency, so a range never adds two currencies.
        $component->call('setBands', 'rows', 1, '٢٠٠, 500')->call('removeField', 'rows', 0);
        $this->assertSame([['from' => null, 'to' => 200], ['from' => 200, 'to' => 500], ['from' => 500, 'to' => null]], $component->get('rowFields')[0]['bands']);
        $usd = collect($component->viewData('slices'))->firstWhere('currency', 'USD');
        $counts = array_column(array_map(fn ($r) => ['k' => $r['key'], 'n' => $r['total']['m1']['value']], $usd['rows']), 'n', 'k');
        $this->assertEquals(['#b:0' => 1, '#b:1' => 1, '#b:2' => 1], $counts);
        $component->assertSeeHtml('r=%3D%23b%3A0'); // X17: a range opens its list too
        $component->call('setBands', 'rows', 0, 'abc')->assertSet('error', __('pivot.bands_invalid'));

        // A named group of states: the group's rows are counted together, the rest stay as they are.
        $component->call('addField', 'rows', 'state')->call('removeField', 'rows', 0);
        $states = array_values(array_filter(array_column($component->viewData('slices')[0]['rows'], 'key'), fn ($k) => $k !== ''));
        $this->assertGreaterThanOrEqual(2, count($states));
        $component->call('addGroup', 'rows', 0, 'مجموعة أولى', [(string) $states[0], (string) $states[1]]);
        $this->assertSame([['label' => 'مجموعة أولى', 'values' => [(string) $states[0], (string) $states[1]]]], $component->get('rowFields')[0]['groups']);
        $rows = $component->viewData('slices')[0]['rows'];
        $this->assertSame('مجموعة أولى', $rows[0]['label']);
        $component->call('addGroup', 'rows', 0, '0999123456', [(string) $states[0]])->assertSet('error', __('pivot.group_label_invalid'));

        // "Not set" can be left out.
        $component->call('toggleEmpty', 'rows', 0);
        $this->assertSame('exclude', $component->get('rowFields')[0]['empty']);
        $this->assertNotContains('', array_column($component->viewData('slices')[0]['rows'], 'key'));
    }

    public function test_and_or_conditions_narrow_the_numbers_and_never_take_a_sensitive_field(): void
    {
        $admin = $this->admin();
        $dataset = new LoansSearchDataset;
        $states = array_keys($dataset->field('state')->options());
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])
            ->call('addConditionGroup', 'state');
        // Waiting for its value: shown, not applied.
        $this->assertCount(1, $component->get('conditions')['groups']);
        $all = $component->viewData('table')->pivot(0)['grand']['m1']['value'];
        $component->call('toggleConditionValue', 0, 0, (string) $states[0])
            ->call('addConditionGroup', 'amount')->call('setConditionOp', 1, 0, 'gt')->call('setConditionRange', 1, 0, '1000')
            ->call('setConditionJoin', -1, 'or');
        $expected = app(ReportQuery::class)->table($admin, $dataset, ReportSpec::fromArray([
            'rows' => ['field' => 'city'], 'measures' => [['key' => 'm1', 'type' => 'count']],
            'where' => ['join' => 'or', 'groups' => [
                ['join' => 'and', 'items' => [['field' => 'state', 'op' => 'in', 'values' => [(string) $states[0]]]]],
                ['join' => 'and', 'items' => [['field' => 'amount', 'op' => 'gt', 'values' => ['1000']]]],
            ]],
        ]));
        $grand = fn ($c) => array_sum(array_map(fn ($p) => $p['grand']['m1']['value'], $c));
        $this->assertEqualsWithDelta($grand(array_map(fn ($i) => $expected->pivot($i), array_keys($expected->slices))), $grand($component->viewData('slices')), 0.001);
        $this->assertLessThanOrEqual($all, $grand($component->viewData('slices')));
        $component->assertSeeHtml('&amp;go=m1'); // X17: numbers under AND / OR conditions open their list too

        // A contact number, a name, free text or a tampered relation are never conditions.
        foreach (['mobile', 'beneficiary', 'note', '@no_such'] as $subject) {
            $component->call('addCondition', 0, $subject);
        }
        $component->set('conditions.groups.0.items.1', ['subject' => 'mobile', 'op' => 'in', 'values' => ['0999'], 'from' => '', 'to' => '']);
        $this->assertSame(['state'], array_column($component->get('conditions')['groups'][0]['items'], 'subject'));
    }

    public function test_chart_kinds_and_a_saved_analysis_keep_every_choice(): void
    {
        $this->admin();
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])
            ->call('setChartType', 'hbar')->assertSet('showChart', true)->assertSeeHtml('hc-sb-bar')->assertDontSeeHtml('data-chart=') // X17: the bars lie in the table's rows
            ->call('setChartType', 'pie')->assertSeeHtml('&quot;type&quot;:&quot;pie&quot;')
            ->call('setChartType', 'line')->assertSeeHtml('&quot;type&quot;:&quot;line&quot;')
            ->call('addField', 'columns', 'exchange_rate')->call('setBands', 'columns', 0, '1, 10')
            ->call('addValue', 'median', 'amount')
            ->call('addConditionGroup', 'state')->call('setConditionOp', 0, 0, 'not_empty')
            ->call('saveView', 'تحليل الوسيط');
        $saved = [$component->get('rowFields'), $component->get('columnField'), $component->get('values'), $component->get('conditions')];
        $id = (int) DB::table('saved_views')->where('name', 'تحليل الوسيط')->value('id');
        $this->assertGreaterThan(0, $id);

        $component->call('resetAnalysis')->assertSet('chartType', 'bar')->assertSet('columnField', null)
            ->call('applyView', $id)->assertSet('chartType', 'line')->assertSet('showChart', true);
        $this->assertEquals($saved, [$component->get('rowFields'), $component->get('columnField'), $component->get('values'), $component->get('conditions')]);
        $this->assertSame([['from' => null, 'to' => 1], ['from' => 1, 'to' => 10], ['from' => 10, 'to' => null]], $component->get('columnField')['bands']);

        // "Add to a report" takes the ranges, the median and the conditions as they are (checked by the report definition).
        $component->call('addToReport')->assertSet('error', null);
        $this->assertStringContainsString('/reports', (string) ($component->effects['redirect'] ?? ''));
        $item = collect(session(ExplorePage::DOCUMENT_KEY))->last()['item'];
        $this->assertSame('median', $item['data']['measures'][1]['type']);
        $this->assertSame('not_empty', $item['data']['where']['groups'][0]['items'][0]['op']);
        $this->assertCount(3, $item['data']['columns']['bands']);
    }
}
