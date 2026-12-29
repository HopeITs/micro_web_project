<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ListTitle;
use App\Support\Datasets\ProjectsDataset;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.2.5, the statistics page: one sentence over one table of bars and numbers, largest first, and the promise under it: every number and
 * every bar opens a list holding exactly as many rows, or is not a link. The links are followed here as a browser does: this page's own
 * address with the cell, then the records list.
 */
class StatisticsScreenScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->signIn(WebAccount::where('username', 'role.administrator')->firstOrFail());
    }

    private function signIn(WebAccount $account): void
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function open(string $url)
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = Livewire::withQueryParams($query)->test(str_contains((string) parse_url($url, PHP_URL_PATH), '/analyze') ? PivotWorkbench::class : ExplorePage::class);
        Livewire::withQueryParams([]);

        return $page;
    }

    /** @return list<\DOMElement> the elements of a drawn page: xpath, where .name stands for "has the class name" */
    private function all(string $html, string $path): array
    {
        $page = new \DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $path = preg_replace('/\.([a-z][a-z-]+)/', '[contains(concat(" ", normalize-space(@class), " "), " $1 ")]', $path);

        return iterator_to_array((new \DOMXPath($page))->query($path), false);
    }

    private function words(\DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }

    /** The address of the list a link leads to (the link is this page's own address with the cell). */
    private function target(string $url): string
    {
        $to = (string) $this->get($url)->headers->get('Location');
        $this->assertStringContainsString('/explore?', $to, 'a number opens nothing: '.urldecode($url));

        return $to;
    }

    /** The rows of the list a link opens. */
    private function listed(string $url): int
    {
        return $this->open($this->target($url))->viewData('rowsPage')->total();
    }

    /**
     * Follows every link of the page and compares the number written on it with its list; answers how many links there were. A row's own
     * bar has no text: it must be the same link as the number beside it.
     */
    private function assertLinksHoldTheirNumbers($component, string $about): int
    {
        $links = [];
        foreach ($this->all($component->html(), '//table[@data-stat-table]//a[not(@aria-hidden)]') as $a) {
            $value = $a->getElementsByTagName('b')->item(0) ?? $a;
            $links[] = [$a->getAttribute('href'), $this->words($value)];
            $this->assertStringContainsString($this->words($value), $a->getAttribute('aria-label'));
        }
        foreach ($this->all($component->html(), '//table[@data-stat-table]//a[@aria-hidden]') as $a) {
            $this->assertContains($a->getAttribute('href'), array_column($links, 0), $about);
        }
        $seen = [];
        foreach ($links as [$url, $text]) {
            $number = (int) str_replace(',', '', $text);
            $this->assertSame($seen[$url] ?? $number, $number, $about);
            if (! isset($seen[$url])) {
                $this->assertSame($number, $this->listed($url), $about.': '.urldecode($url));
            }
            $seen[$url] = $number;
        }

        return count($links);
    }

    public function test_every_number_of_every_source_opens_a_list_with_the_same_count(): void
    {
        foreach (array_keys(DatasetRegistry::readableBy(auth()->user())) as $source) {
            $component = Livewire::test(PivotWorkbench::class, ['datasets' => [$source]]);
            $rows = $component->viewData('slices')[0]['rows'] ?? [];
            $links = $this->assertLinksHoldTheirNumbers($component, $source);
            if ($rows !== []) {
                $this->assertGreaterThan(count($rows), $links, $source.': every row and the total are links');
            }
        }
    }

    /** Coded fields read through an expression (CASE, COALESCE): their numbers must find the same rows in the list. */
    public function test_coded_fields_read_through_an_expression_open_their_rows(): void
    {
        DB::table('projects')->whereIn('id', DB::table('projects')->orderBy('id')->limit(4)->pluck('id'))->update(['partnership' => 3]);
        foreach ([['projects', 'partnership'], ['projects', 'owner_education'], ['projects', 'owner_education_type'], ['family_members', 'education_type']] as [$source, $group]) {
            $component = Livewire::test(PivotWorkbench::class, ['datasets' => [$source]])->call('setGroup', $group)->assertSet('error', null);
            $this->assertGreaterThan(1, $this->assertLinksHoldTheirNumbers($component, "{$source} {$group}"), "{$source} {$group}");
        }
    }

    public function test_comparisons_empty_values_and_dates_open_the_narrow_list(): void
    {
        DB::table('people')->whereIn('id', DB::table('people')->orderBy('id')->limit(3)->pluck('id'))->update(['sex' => null]);
        foreach ([['projects', 'state', 'sex'], ['projects', 'request_date:year', 'city'], ['projects', 'request_date:month', ''],
            ['people', 'sex', 'has_projects'], ['installments', 'status', 'currency']] as [$source, $group, $compare]) {
            $component = Livewire::test(PivotWorkbench::class, ['datasets' => [$source]])->call('setGroup', $group)->call('setCompare', $compare)->assertSet('error', null);
            $this->assertLinksHoldTheirNumbers($component, "{$source} {$group} {$compare}");
        }
        // The rows where nothing is recorded are a link too, and a bar of a comparison opens its row AND its compared value.
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['people']])->call('setGroup', 'sex')->call('setCompare', 'city');
        $empty = collect($component->viewData('slices')[0]['rows'])->firstWhere('key', '');
        $this->assertNotNull($empty);
        $city = collect($empty['cells'])->filter(fn ($cell) => ($cell['m1']['value'] ?? 0) > 0)->keys()->first();
        $bar = collect($this->all($component->html(), '//a.hc-sb-bar'))->first(fn (\DOMElement $a) => str_contains(urldecode($a->getAttribute('href')), 'r==&c=='.$city));
        $to = urldecode($this->target($bar->getAttribute('href')));
        $this->assertStringContainsString('f[sex][op]=empty', $to);
        $this->assertStringContainsString('f[city][values][0]='.$city, $to);
    }

    public function test_conditions_with_or_and_related_records_keep_every_number_a_link(): void
    {
        $states = DB::table('project_states')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])
            ->call('addConditionGroup', 'state')->call('toggleConditionValue', 0, 0, $states[0])->call('toggleConditionValue', 0, 0, $states[1])
            ->call('addConditionGroup', '@loan')->call('setConditionJoin', -1, 'or');
        $this->assertCount(2, $component->get('conditions')['groups']);
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($component, 'or, by city'));
        // The rows are the field a condition tests, inside a filter on it and a period: nothing is replaced, everything narrows.
        $component->call('setGroup', 'state')->call('setCompare', 'request_date:year')
            ->set('filters', ['state' => ['op' => 'not_in', 'values' => [$states[0]]], 'request_date' => ['op' => 'between', 'values' => ['2020-03-15', '']]]);
        $this->assertLinksHoldTheirNumbers($component, 'or, by state and year, filtered');

        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])->call('addConditionGroup', '@loan')->call('setConditionOp', 0, 0, 'has_not');
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($component, 'has no loan'));
    }

    public function test_ranges_groups_hidden_empties_and_recorded_counts_open_their_rows(): void
    {
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->call('addField', 'columns', 'amount')
            ->call('setBands', 'columns', 0, '500000, 1500000');
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($component, 'ranges'));

        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])->call('setGroup', 'state');
        $keys = array_values(array_filter(array_column($component->viewData('slices')[0]['rows'], 'key'), fn ($key) => $key !== ''));
        $component->call('addGroup', 'rows', 0, 'مجموعة', [(string) $keys[0], (string) $keys[1]])->call('toggleEmpty', 'rows', 0)
            ->call('addValue', 'filled', 'fund_date')->call('addValue', 'empty', 'fund_date')->call('addField', 'rows', 'city');
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($component, 'groups, two levels, recorded and not'));
    }

    public function test_amounts_stay_apart_by_currency_and_their_links_open_the_rows_added_up(): void
    {
        $loan = DB::table('loans')->whereNull('deleted_at')->first(['project_id', 'city_id']);
        DB::table('loans')->insert(['city_id' => $loan->city_id, 'project_id' => $loan->project_id, 'currency' => 'USD', 'amount' => 777,
            'returned_amount' => 777, 'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['search_loans']])->call('addValue', 'sum', 'amount');
        $this->assertSame(['SYP', 'USD'], array_column($component->viewData('slices'), 'currency'));
        $this->assertCount(2, $this->all($component->html(), '//*[@data-headline]'));
        $totals = $this->all($component->html(), '//table[@data-stat-table]/tfoot//a');
        $this->assertCount(4, $totals);
        foreach (array_chunk($totals, 2) as $i => [$count, $sum]) {
            $this->assertSame((int) str_replace(',', '', $this->words($count)), $this->listed($sum->getAttribute('href')));
            $this->assertStringContainsString('f[currency][values][0]='.['SYP', 'USD'][$i], urldecode($this->target($sum->getAttribute('href'))));
        }
    }

    public function test_a_number_no_list_can_show_exactly_is_not_a_link(): void
    {
        // Persons are fewer than the rows that name them.
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['family_members']])->call('setMeasure', 'families');
        $this->assertSame('families', $component->get('values')[0]['type']);
        $this->assertSame([], $this->all($component->html(), '//table[@data-stat-table]//a'));
        $this->assertNull($component->call('drill')->effects['redirect'] ?? null);
    }

    public function test_the_largest_comes_first_and_time_keeps_its_order(): void
    {
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])->call('setGroup', 'state');
        $rows = $component->viewData('slices')[0]['rows'];
        $values = array_map(fn ($row) => $row['total']['m1']['value'], $rows);
        $sorted = $values;
        rsort($sorted);
        $this->assertSame($sorted, $values);
        $html = $component->html();
        $total = (int) $component->viewData('slices')[0]['grand']['m1']['value'];
        $this->assertSame("الأعلى: {$rows[0]['label']}، ".(int) $values[0]." من أصل {$total}", $this->words($this->all($html, '//*[@data-headline]')[0]));
        $this->assertCount(1, $this->all($html, '//tr.is-most'));
        $this->assertStringContainsString($rows[0]['label'], $this->words($this->all($html, '//table[@data-stat-table]/tbody/tr')[0]));
        $this->assertStringContainsString('100.0%', $this->words($this->all($html, '//table[@data-stat-table]/tfoot')[0]));
        $component->assertSee('اضغط أي رقم أو عمود لترى مشاريعه');

        $component->call('setGroup', 'request_date:year');
        $years = array_values(array_filter(array_column($component->viewData('slices')[0]['rows'], 'key'), fn ($key) => $key !== ''));
        $this->assertGreaterThan(1, count($years));
        $inOrder = $years;
        sort($inOrder);
        $this->assertSame($inOrder, $years);
        $most = collect($component->viewData('slices')[0]['rows'])->sortByDesc(fn ($row) => $row['total']['m1']['value'])->first();
        $this->assertStringContainsString($most['label'], $this->words($this->all($component->html(), '//tr.is-most')[0]));
        // A person's own order still wins.
        $component->call('setSort', 'm1', 'asc');
        $values = array_map(fn ($row) => $row['total']['m1']['value'], $component->viewData('slices')[0]['rows']);
        $sorted = $values;
        sort($sorted);
        $this->assertSame($sorted, $values);
    }

    public function test_the_address_brings_the_same_page_back_and_the_switch_keeps_the_conditions(): void
    {
        $state = (string) DB::table('project_states')->orderBy('id')->value('id');
        $shown = fn ($c) => [$c->get('source'), $c->get('rowFields'), $c->get('columnField'), $c->get('values'), $c->get('conditions'), $c->get('filters'), $c->get('cities'),
            $c->get('sortBy'), $c->get('top'), $c->viewData('slices')];
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])->call('setGroup', 'request_date:month')->call('setCompare', 'sex')
            ->call('addConditionGroup', 'state')->call('toggleConditionValue', 0, 0, $state)->call('setConditionOp', 0, 0, 'not_in')
            ->set('filters', ['request_date' => ['op' => 'between', 'values' => ['2020-01-01', '']]])->call('toggleCity', $this->city('ALP'));
        $this->assertStringContainsString('rows=request_date', $component->get('address'));
        $this->assertStringContainsString('pc=sex', $component->get('address'));
        $this->assertEquals($shown($component), $shown($this->open($component->get('address'))));

        // More than the sentence says, and typed words: the words never reach the address.
        $component->call('addValue', 'filled', 'fund_date')->call('setTop', 5)->set('search', 'اسم مكتوب');
        $address = $component->get('address');
        $this->assertStringNotContainsString('مكتوب', urldecode($address));
        $again = $this->open($address);
        $this->assertSame('اسم مكتوب', $again->get('search'));
        $this->assertEquals($shown($component), $shown($again));

        $component->set('search', '')->call('toRecords');
        $list = $this->open($component->effects['redirect']);
        $this->assertSame($component->viewData('total'), $list->viewData('rowsPage')->total());
        $this->assertSame([$state], $list->get('conditions')['groups'][0]['items'][0]['values']);

        // A number's link whose words are gone from the session says so instead of opening a wider list.
        $component->set('search', 'اسم مكتوب');
        $address = $component->get('address');
        session()->forget(ExplorePage::HANDOFF_KEY);
        $this->get($address.'&go=m1')->assertOk()->assertSee(__('pivot.expired'));
    }

    public function test_a_saved_analysis_opens_as_it_was_with_its_links(): void
    {
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects']])->call('setGroup', 'state')->call('setCompare', 'city')
            ->call('setValuePercent', 0, 'row')->call('setChartType', 'line')->call('saveView', 'مشاريع حسب الحالة');
        $id = (int) DB::table('saved_views')->where('name', 'مشاريع حسب الحالة')->value('id');
        $again = $this->open(route('analyze', ['locale' => 'ar', 'view' => $id]));
        $this->assertSame('line', $again->get('chartType'));
        $this->assertSame('row', $again->get('values')[0]['percent']);
        $this->assertEquals($component->viewData('slices'), $again->viewData('slices'));
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($again, 'saved analysis'));
        // Every mark of the drawn chart opens its row and series.
        $drawn = $again->viewData('charts')[0];
        foreach ($drawn['datasets'] as $s => $set) {
            foreach (array_slice($set['data'], 0, 3, true) as $r => $value) {
                $value === null ? $this->assertNull($drawn['links'][$s][$r]) : $this->assertSame((int) $value, $this->listed($drawn['links'][$s][$r]));
            }
        }
    }

    public function test_an_account_of_one_city_without_money_counts_and_opens_only_its_own(): void
    {
        $account = app(AccountProvisioner::class)->createPlain('stat.entry', 'stat.entry@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:statistics');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account, $this->city('ALP'), 'data-entry', 'test:statistics');
        $this->signIn($account->fresh());
        $component = Livewire::test(PivotWorkbench::class, ['source' => 'projects']);
        $this->assertArrayNotHasKey('installments', $component->viewData('sources'));
        $component->call('setGroup', 'city');
        $this->assertSame([(string) $this->city('ALP')], array_column($component->viewData('slices')[0]['rows'], 'key'));
        $this->assertGreaterThan(0, $this->assertLinksHoldTheirNumbers($component, 'one city'));
        $this->assertNull(Livewire::withQueryParams(['ds' => 'installments', 'go' => 'm1'])->test(PivotWorkbench::class)->get('columnField'));
    }

    public function test_the_page_wears_the_frame_of_the_list_and_everything_of_the_old_head_is_in_reach(): void
    {
        $city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $component = Livewire::test(PivotWorkbench::class, ['datasets' => ['projects', 'search_loans']])->call('setGroup', 'state')
            ->set('filters', ['funded' => ['op' => 'in', 'values' => ['funded']]])->call('toggleCity', $city)->set('search', 'ا');
        $html = $component->html();
        $words = fn (string $path) => $this->words($this->all($html, $path)[0]);

        // The list's own sentence, then what it is grouped by; the count is the rows counted.
        $name = DB::table('cities')->where('id', $city)->value(app()->isLocale('en') ? 'name_en' : 'name_ar');
        $this->assertStringStartsWith(__('lists.funded.projects').' '.__('lists.in_city', ['city' => $name]), $component->viewData('title'));
        $this->assertStringEndsWith(__('pivot.title_by', ['list' => '', 'group' => $component->viewData('levels')[0]]), $component->viewData('title'));
        $this->assertSame(ListTitle::count(new ProjectsDataset, $component->viewData('total')), $words('//*[@data-list-count]'));
        $this->assertEquals($component->viewData('total'), $component->viewData('slices')[0]['grand']['m1']['value']);

        // The source, the cities, the filters, the AND / OR conditions; saved analyses, the downloads, the report, the kinds of chart.
        foreach (['data-want="panel"', 'data-sources', 'data-cities', 'data-conditions', 'data-open="filters"', 'data-open="filters-phone"', 'data-open="saved"', 'data-open="save"',
            'data-export="pivot"', 'data-export="pivot-csv"', 'data-add-report', 'data-ask="search"', 'data-mode="table"', 'data-mode="chart"', 'data-chart-type="pie"', 'data-funded-toggle'] as $part) {
            $component->assertSeeHtml($part);
        }

        // Every condition is a chip that can be taken off, the cities too, and "clear all" leaves none.
        $this->assertSame(['city', 'search', 'funded'], array_column($component->viewData('chips'), 'key'));
        $component->call('clearSearch')->call('fundedStateOnly', true);
        $this->assertSame(['city', 'funded', 'state'], array_column($component->viewData('chips'), 'key'));
        $component->call('addConditionGroup', 'state')->call('setConditionOp', 0, 0, 'not_empty');
        $this->assertContains('c0-0', array_column($component->viewData('chips'), 'key'));
        $component->call('clearFilters');
        $this->assertSame([], $component->viewData('chips'));
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), $component->viewData('total'));
    }
}
