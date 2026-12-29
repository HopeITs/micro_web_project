<?php

namespace Tests\Feature;

use App\Livewire\AgendaPage;
use App\Livewire\AttachmentsIndex;
use App\Livewire\ChecklistList;
use App\Livewire\ExecutiveFilesList;
use App\Livewire\ExplorePage;
use App\Livewire\FamiliesIndex;
use App\Livewire\FundingPage;
use App\Livewire\LoansList;
use App\Livewire\PaperLibraryList;
use App\Livewire\PaymentSchedule;
use App\Livewire\PurchasesList;
use App\Livewire\QueuePage;
use App\Livewire\RestoredItemsList;
use App\Livewire\StrengthList;
use App\Models\WebAccount;
use App\Support\CityContext;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\QuerySpec;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.3.6: a value in a cell is a condition, an empty list names the condition that emptied it, ready periods beside every date, and the last
 * conditions of a list are offered on return. Every count is compared with the list itself.
 */
class ListHelpersScenarioTest extends TestCase
{
    use RefreshDatabase;

    /** Lists over a dataset, each with what opens it at its widest. */
    private const DATASET_LISTS = [
        LoansList::class => [], PurchasesList::class => [], ChecklistList::class => [], RestoredItemsList::class => [], PaymentSchedule::class => ['view' => 'all'],
    ];

    private const NOWHERE = 'zzqq-nothing-has-this-name';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->as('role.administrator');
    }

    private function as(string $username): void
    {
        $this->actingAs(WebAccount::where('username', $username)->firstOrFail());
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function open(string $list, array $query = [], array $params = []): Testable
    {
        $page = Livewire::withQueryParams($query)->test($list, $params);
        Livewire::withQueryParams([]);

        return $page->assertOk();
    }

    /** The number of rows the list itself says it has. */
    private function total(Testable $page): int
    {
        $this->assertSame(1, preg_match('/data-total="(\d+)"/', $page->html(), $m), 'the list says its total');

        return (int) $m[1];
    }

    /** @return list<array{field: string, value: string, name: string, hide: bool}> the pressable values of the page, once each */
    private function values(Testable $page): array
    {
        preg_match_all('/<span class="hc-l-val" data-field="([^"]*)" data-value="([^"]*)" data-name="([^"]*)"([^>]*)>/', $page->html(), $m, PREG_SET_ORDER);

        return collect($m)->map(fn ($v) => ['field' => $v[1], 'value' => html_entity_decode($v[2]), 'name' => html_entity_decode($v[3]), 'hide' => str_contains($v[4], 'data-hide')])
            ->unique(fn ($v) => $v['field'].'|'.$v['value'])->values()->all();
    }

    /** @return list<array{count: int, click: string}> what an empty list offers */
    private function offers(Testable $page): array
    {
        preg_match_all('/wire:click="([^"]*)"[^>]*data-without="(\d+)"/', $page->html(), $m, PREG_SET_ORDER);

        return array_map(fn ($o) => ['count' => (int) $o[2], 'click' => html_entity_decode($o[1], ENT_QUOTES)], $m);
    }

    private function press(Testable $page, string $click): Testable
    {
        $this->assertSame(1, preg_match('/\A(\w+)(?:\((.*)\))?\z/', $click, $m), $click);

        return $page->call($m[1], ...($m[2] ?? '') === '' ? [] : json_decode('['.str_replace("'", '"', $m[2]).']'));
    }

    // ---------------------------------------------------------------- 1. a value in a cell

    public function test_only_this_value_and_all_but_this_value_make_the_whole_list(): void
    {
        $open = [fn () => $this->open(ExplorePage::class, ['ds' => 'projects'])];
        foreach (self::DATASET_LISTS as $list => $query) {
            $open[] = fn () => $this->open($list, $query);
        }
        $lists = 0;
        foreach ($open as $make) {
            $whole = $this->total($page = $make());
            $values = array_filter($this->values($page), fn ($v) => $v['hide']);
            $lists += $values === [] ? 0 : 1;
            foreach (collect($values)->unique('field')->take(4) as $v) {
                $only = $this->total($make()->call('pickCellValue', $v['field'], $v['value']));
                $page = $make()->call('pickCellValue', $v['field'], $v['value'], 'not');
                $this->assertGreaterThan(0, $only, $v['field']);
                $this->assertSame($whole, $only + $this->total($page), get_class($page->instance()).' '.$v['field']);
                $this->assertNotContains($v['value'], array_column(array_filter($this->values($page), fn ($x) => $x['field'] === $v['field']), 'value'));
                $this->assertSame($whole, $this->total($page->call('pickCellValue', $v['field'], $v['value'], 'all')));
            }
        }
        $this->assertGreaterThanOrEqual(4, $lists, 'the synthetic data fills most of these lists');
    }

    public function test_hiding_adds_to_what_is_hidden_and_leaves_what_is_chosen(): void
    {
        $page = $this->open(ExplorePage::class, ['ds' => 'projects']);
        $states = array_slice(array_column(array_filter($this->values($page), fn ($v) => $v['field'] === 'state'), 'value'), 0, 2);
        $this->assertCount(2, $states);
        $page->call('pickCellValue', 'state', $states[0], 'not')->call('pickCellValue', 'state', $states[1], 'not');
        $this->assertSame(['op' => 'not_in', 'values' => $states], $page->get('filters')['state']);

        $page = $this->open(ExplorePage::class, ['ds' => 'projects', 'f' => ['state' => ['op' => 'in', 'values' => $states]]]);
        $page->call('pickCellValue', 'state', $states[0], 'not');
        $this->assertSame([$states[1]], $page->get('filters')['state']['values']);
        $page->call('pickCellValue', 'state', $states[1], 'not'); // the last one cannot be hidden: the list would turn into its opposite
        $this->assertSame([$states[1]], $page->get('filters')['state']['values']);
        $this->assertFalse(collect($this->values($page))->firstWhere('field', 'state')['hide']);
    }

    public function test_the_value_that_opens_the_record_and_free_words_are_not_pressed(): void
    {
        $page = $this->open(ExplorePage::class, ['ds' => 'projects']);
        $dataset = new ProjectsDataset;
        foreach ($this->values($page) as $v) {
            $this->assertTrue($dataset->field($v['field'])->hasOptions(), $v['field']);
        }
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*>\s*<span class="hc-l-val"/', $page->html());
        $this->assertStringContainsString('data-value-menu', $page->html());
    }

    public function test_a_plain_list_offers_only_this_value(): void
    {
        $projects = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(3)->get(['id', 'city_id']);
        foreach ($projects as $i => $p) {
            DB::table('project_strength_assessments')->insert(['city_id' => $p->city_id, 'project_id' => $p->id, 'lock_version' => 1, 'rules_version' => (string) config('strength.rules_version'),
                'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => $i === 0 ? 'SYP' : 'USD', 'annual_rent' => '1200', 'setup_cost' => '3000',
                'monthly_operating' => '200', 'monthly_salaries' => '100', 'monthly_revenue' => '1000', 'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple',
                'license' => 'have_or_no_need', 'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([AttachmentsIndex::class, StrengthList::class] as $list) {
            $page = $this->open($list);
            $whole = $this->total($page);
            $values = $this->values($page);
            $this->assertNotEmpty($values, $list);
            foreach (collect($values)->groupBy('field') as $field => $group) {
                $sum = 0;
                foreach ($group as $v) {
                    $this->assertFalse($v['hide'], 'these lists have no "not"');
                    $page = $this->open($list)->call('pickCellValue', $field, $v['value']);
                    $sum += $only = $this->total($page);
                    $this->assertGreaterThan(0, $only, $list.' '.$field);
                    $this->assertSame([$v['value']], array_values(array_unique(array_column(array_filter($this->values($page), fn ($x) => $x['field'] === $field), 'value'))));
                }
                $sum === $whole || $this->assertGreaterThan(count($group), $whole, 'other pages hold other values');
                $this->assertSame($whole, $this->total($page->call('pickCellValue', $field, $v['value'], 'all')));
            }
        }
    }

    public function test_a_role_without_the_rights_is_never_offered_those_columns(): void
    {
        $hidden = ['paid', 'remaining', 'paid_installments', 'overdue_installments', 'months_late', 'unpaid_installments', 'national_number', 'mobile', 'mobile2'];
        foreach (['role.legal', 'role.national_viewer'] as $role) {
            foreach (['projects', 'search_loans', 'search_applications'] as $source) {
                $this->as($role);
                $page = $this->open(ExplorePage::class, ['ds' => $source, 'cols' => [...$hidden, 'state']]);
                $this->assertSame([], array_values(array_intersect($hidden, array_column($this->values($page), 'field'))), $role.' '.$source);
                $before = $this->total($page);
                foreach ($hidden as $field) {
                    foreach (['only', 'not'] as $how) {
                        $page->call('pickCellValue', $field, '1', $how);
                    }
                }
                $this->assertSame([[], [], $before], [$page->get('filters'), $page->get('textFilters'), $this->total($page)]);
            }
        }
        $state = $this->open(ExplorePage::class, ['ds' => 'projects'])->call('pickCellValue', 'state', '999999')->call('pickCellValue', 'state', '999999', 'not');
        $this->assertSame([], $state->get('filters'), 'a value that is no choice of the column is no condition');
    }

    // ---------------------------------------------------------------- 2. an empty list

    public function test_an_empty_list_offers_itself_without_one_condition_with_the_true_count(): void
    {
        $state = collect($this->values($this->open(ExplorePage::class, ['ds' => 'projects'])))->firstWhere('field', 'state')['value'];
        $page = $this->open(ExplorePage::class, ['ds' => 'projects', 'f' => ['state' => ['op' => 'in', 'values' => [$state]]]]);
        $this->assertSame([], $this->offers($page), 'a list with rows offers nothing');
        $page->set('search', self::NOWHERE);
        $this->assertSame(0, $this->total($page));
        $offers = $this->offers($page);
        $this->assertSame(['clearSearch'], array_column($offers, 'click'), 'without the state the search still finds nothing');
        $this->assertSame($state, $page->get('filters')['state']['values'][0], 'counting changed nothing');
        $this->assertSame(self::NOWHERE, $page->get('search'));
        $this->assertSame($offers[0]['count'], $this->total($this->press($page, $offers[0]['click'])));
    }

    public function test_the_offers_are_the_most_rows_first_and_each_is_true_with_conditions_and_filters(): void
    {
        $city = (string) DB::table('projects')->whereNull('deleted_at')->value('city_id');
        $query = ['ds' => 'projects', 'f' => ['city' => ['op' => 'in', 'values' => [$city]], 'request_date' => ['op' => 'between', 'values' => ['1950-01-01', '1950-01-02']]]];
        $make = fn () => $this->open(ExplorePage::class, $query);
        $offers = $this->offers($make());
        $this->assertCount(1, $offers);
        foreach ($offers as $o) {
            $this->assertSame($o['count'], $this->total($this->press($make(), $o['click'])));
        }

        // Two conditions that exclude each other: each of them alone has rows, and the bigger count stands first.
        $states = array_column(array_filter($this->values($this->open(ExplorePage::class, ['ds' => 'projects'])), fn ($v) => $v['field'] === 'state'), 'value');
        $tree = ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['subject' => 'state', 'op' => 'in', 'values' => [$states[0]], 'from' => '', 'to' => '']]]]];
        $make = fn () => $this->open(ExplorePage::class, ['ds' => 'projects', 'f' => ['state' => ['op' => 'in', 'values' => [$states[1]]]]])->set('conditions', $tree);
        $offers = $this->offers($make());
        $this->assertCount(2, $offers);
        $this->assertGreaterThanOrEqual($offers[1]['count'], $offers[0]['count']);
        foreach ($offers as $o) {
            $this->assertSame($o['count'], $this->total($this->press($make(), $o['click'])), $o['click']);
        }
    }

    public function test_every_list_counts_itself_without_the_search(): void
    {
        $lists = [...array_map(fn ($l) => [$l, []], array_keys(self::DATASET_LISTS)), [AttachmentsIndex::class, []], [StrengthList::class, []], [ExecutiveFilesList::class, []],
            [PaperLibraryList::class, []], [FamiliesIndex::class, []], [AgendaPage::class, []], [FundingPage::class, []], [QueuePage::class, ['queue' => 'legal']], [QueuePage::class, ['queue' => 'logistics']]];
        $offered = 0;
        foreach ($lists as [$list, $params]) {
            $search = property_exists($list, 'search') ? 'search' : 'q';
            $whole = $this->total($this->open($list, [], $params));
            $page = $this->open($list, [], $params)->set($search, self::NOWHERE);
            $this->assertSame(0, $this->total($page), $list);
            $clear = array_values(array_filter($this->offers($page), fn ($o) => ! str_starts_with($o['click'], 'selectTab')));
            $this->assertSame($whole === 0 ? [] : [$whole], array_column($clear, 'count'), $list);
            $offered += count($clear);
        }
        $this->assertGreaterThanOrEqual(6, $offered, 'the synthetic data fills most of these lists');
    }

    public function test_an_empty_tab_offers_all_rows(): void
    {
        DB::table('loan_installments')->update(['is_paid' => true, 'received_on' => now()->toDateString()]);
        $page = $this->open(PaymentSchedule::class, ['view' => 'overdue']);
        $this->assertSame(0, $this->total($page));
        $all = collect($this->offers($page))->firstWhere('click', "selectTab('all')");
        $this->assertSame($this->total($this->open(PaymentSchedule::class, ['view' => 'all'])), $all['count']);
        $this->assertSame($all['count'], $this->total($page->call('selectTab', 'all')));
    }

    // ---------------------------------------------------------------- 3. ready periods

    public function test_the_periods_stand_beside_every_date_condition(): void
    {
        Carbon::setTestNow('2026-03-31 10:00:00');
        $this->assertSame(['2026-03-02', '2026-03-31'], QuerySpec::presetRange('last_30_days'));
        $this->assertSame(['2025-01-01', '2025-12-31'], QuerySpec::presetRange('last_year'));
        $page = $this->open(ExplorePage::class, ['ds' => 'projects', 'cols' => ['project_number', 'request_date']]);
        foreach (QuerySpec::DATE_PRESETS as $period) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('hc.filter_preset_'.$period, $locale), $period);
            }
            $page->call('setColumnFilter', 'request_date', $period);
            $this->assertSame([$period], $page->get('filters')['request_date']['values']);
            [$from, $to] = QuerySpec::presetRange($period);
            $written = $this->open(ExplorePage::class, ['ds' => 'projects', 'f' => ['request_date' => ['op' => 'between', 'values' => [$from, $to]]]]);
            $this->assertSame($this->total($written), $this->total($page), $period);
        }

        $page->call('clearFilters')->set('conditions', ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['subject' => 'request_date', 'op' => 'between', 'values' => [], 'from' => '', 'to' => '']]]]]);
        foreach (QuerySpec::DATE_PRESETS as $period) {
            $this->assertStringContainsString('data-period="'.$period.'"', $page->html());
        }
        $page->call('setConditionRange', 0, 0, '2025-01-01', '2025-12-31');
        $this->assertMatchesRegularExpression('/aria-pressed="true" data-period="last_year"/', $page->html());
    }

    // ---------------------------------------------------------------- 4. the last conditions

    public function test_the_last_conditions_are_offered_and_never_applied_by_themselves(): void
    {
        $first = $this->open(ExplorePage::class, ['ds' => 'projects']);
        $first->assertDontSeeHtml('data-last');
        $whole = $this->total($first);
        $state = collect($this->values($first))->firstWhere('field', 'state');
        $total = $this->total($first->call('pickCellValue', 'state', $state['value']));
        $first->assertDontSeeHtml('data-last');

        $again = $this->open(ExplorePage::class, ['ds' => 'projects']);
        $this->assertSame([$whole, []], [$this->total($again), $again->get('filters')]);
        $again->assertSeeHtml('data-last')->assertSee($state['name']);
        $this->assertSame($total, $this->total($again->call('restoreLast')));
        $again->assertDontSeeHtml('data-last');

        $this->open(ExplorePage::class, ['ds' => 'projects'])->set('conditions', ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['subject' => 'request_date', 'op' => 'between', 'values' => [], 'from' => '', 'to' => '']]]]]);
        $this->open(ExplorePage::class, ['ds' => 'projects'])->assertSee($state['name'])->assertSeeHtml('data-last'); // an unfinished condition takes nothing's place

        $this->open(ExplorePage::class, ['ds' => 'search_loans'])->assertDontSeeHtml('data-last'); // every source has its own
        $this->open(ExplorePage::class, ['ds' => 'projects', 'q' => self::NOWHERE]);
        $this->open(ExplorePage::class, ['ds' => 'projects', 'f' => ['state' => ['op' => 'in', 'values' => [$state['value']]]]])->assertDontSeeHtml('data-last');
    }

    public function test_they_stay_in_the_session_of_the_same_account_and_go_with_it(): void
    {
        $page = $this->open(LoansList::class)->set('search', self::NOWHERE);
        $this->assertStringNotContainsString(self::NOWHERE, json_encode($page->effects['url'] ?? []));
        $this->open(LoansList::class)->assertSeeHtml('data-last')->assertSee(self::NOWHERE);
        $this->as('role.financial');
        $this->open(LoansList::class)->assertDontSeeHtml('data-last')->assertDontSee(self::NOWHERE);
        $this->as('role.administrator');
        $this->open(LoansList::class)->assertSeeHtml('data-last');
        $this->post(route('auth.logout', ['locale' => 'ar']));
        $this->as('role.administrator');
        $this->open(LoansList::class)->assertDontSeeHtml('data-last');
    }

    public function test_they_are_checked_again_against_the_rights(): void
    {
        $account = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $cities = DB::table('loans')->whereNull('deleted_at')->distinct()->orderBy('city_id')->pluck('city_id');
        $this->open(LoansList::class, ['f' => ['paid' => ['op' => 'gt', 'values' => [1]]]])->call('toggleCity', (int) $cities[0])->call('toggleCity', (int) $cities[1]);
        $this->open(LoansList::class)->assertSeeHtml('data-last')->assertSee(__('search.columns.paid').':');

        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'finance.manage')->delete();
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $cities[1])->delete();
        $this->as('role.administrator');
        $page = $this->open(LoansList::class)->assertSeeHtml('data-last')->assertDontSee(__('search.columns.paid').':');
        $page->call('restoreLast');
        $this->assertSame([[], [(int) $cities[0]]], [$page->get('filters'), array_map('intval', $page->get('cities'))]);
    }

    public function test_every_plain_list_offers_its_own(): void
    {
        foreach ([[AttachmentsIndex::class, []], [StrengthList::class, []], [ExecutiveFilesList::class, []], [PaperLibraryList::class, []], [FamiliesIndex::class, []], [AgendaPage::class, []],
            [FundingPage::class, []], [QueuePage::class, ['queue' => 'legal']], [QueuePage::class, ['queue' => 'logistics']]] as [$list, $params]) {
            $search = property_exists($list, 'search') ? 'search' : 'q';
            $this->open($list, [], $params)->assertDontSeeHtml('data-last')->set($search, self::NOWHERE);
            $page = $this->open($list, [], $params)->assertSeeHtml('data-last')->assertSee(self::NOWHERE);
            $this->assertSame('', $page->get($search), $list);
            $page->call('restoreLast')->assertSet($search, self::NOWHERE)->assertDontSeeHtml('data-last');
        }
    }
}
