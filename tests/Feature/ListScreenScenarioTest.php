<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Livewire\ReportsPage;
use App\Models\Report;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.2 (Stitch 4, 9, 11): the list screen. The title says the conditions, the conditions are chips over a closed panel, every column has
 * its menu, everything is in the address, and picked rows are what Excel, totals, reports and statistics work on.
 */
class ListScreenScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->as('role.administrator', DB::table('cities')->pluck('id')->all());
    }

    private function as(string $username, array $cities): void
    {
        $this->actingAs(WebAccount::where('username', $username)->firstOrFail());
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(collect($cities));
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function open(array $query = ['ds' => 'projects']): Testable
    {
        $page = Livewire::withQueryParams($query)->test(ExplorePage::class);
        Livewire::withQueryParams([]);

        return $page;
    }

    /** Follows the redirect of the last call as the browser would. */
    private function follow(Testable $page, string $class): Testable
    {
        parse_str((string) parse_url((string) $page->effects['redirect'], PHP_URL_QUERY), $query);
        $next = Livewire::withQueryParams($query)->test($class);
        Livewire::withQueryParams([]);

        return $next;
    }

    /** @return list<string> */
    private function ids(Testable $page): array
    {
        return array_map(fn ($row) => (string) $row->id, $page->viewData('rowsPage')->items());
    }

    private function total(Testable $page): int
    {
        return $page->viewData('rowsPage')->total();
    }

    private function figure(Testable $page): string
    {
        $page->call('pickedFigures');

        return (string) ($page->effects['returns'][0][0]['value'] ?? '');
    }

    /** @return list<list<string>> the data rows of the csv the page streams */
    private function csv(Testable $page): array
    {
        $page->call('exportTable', 'csv');
        $body = $this->get((string) $page->effects['redirect'])->assertOk()->streamedContent();
        $lines = array_values(array_filter(preg_split('/\r?\n/', trim($body)), fn ($l) => $l !== ''));

        return array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_slice($lines, 1));
    }

    public function test_the_title_is_a_sentence_of_the_conditions_in_both_languages(): void
    {
        $dam = (string) $this->city('DAM');
        $query = ['ds' => 'projects', 'f' => ['funded' => ['op' => 'in', 'values' => ['funded']], 'city' => ['op' => 'in', 'values' => [$dam]], 'fund_date' => ['op' => 'between', 'values' => ['2024-01-01', '2024-12-31']]]];
        foreach (['ar' => 'name_ar', 'en' => 'name_en'] as $locale => $column) {
            app()->setLocale($locale);
            $city = DB::table('cities')->where('id', $dam)->value($column);
            $title = $this->open($query)->viewData('list')['title'];
            $this->assertSame($locale === 'ar' ? "المشاريع الممولة في {$city} سنة 2024" : "Funded projects in {$city} in 2024", $title);
            $this->assertSame(__('lists.all.projects'), $this->open()->viewData('list')['title']);
        }
        // Too many conditions for a sentence: the name and their number; the chips say the rest.
        $many = $this->open(['ds' => 'projects', 'f' => ['requested_amount' => ['op' => 'gt', 'values' => ['1']], 'request_date' => ['op' => 'gt', 'values' => ['2020-01-01']], 'stage' => ['op' => 'in', 'values' => ['full']]]]);
        $this->assertStringContainsString('3', $many->viewData('list')['title']);
        $html = $this->get('/ar/explore?s=requests&ds=projects')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'), 'one heading');
    }

    public function test_the_conditions_are_chips_over_a_closed_panel(): void
    {
        $page = $this->open()->assertDontSeeHtml('data-clear-all')->assertDontSeeHtml('hc-col-filters')
            ->assertSeeHtml('data-open="filters"')->assertSeeHtml('x-show="panelOpen" x-cloak');
        $all = $this->total($page);
        $page->call('toggleFilterValue', 'city', (string) $this->city('DAM'))->set('search', 'DAM-1001');
        $page->assertSeeHtml('data-chip="city"')->assertSeeHtml('data-chip="search"')->assertSeeHtml('data-clear-all');
        $page->call('removeFilter', 'city')->assertDontSeeHtml('data-chip="city"');
        $page->call('clearFilters')->assertDontSeeHtml('data-clear-all');
        $this->assertSame($all, $this->total($page));
    }

    public function test_the_funded_line_goes_to_the_state_and_back(): void
    {
        $page = $this->open(['ds' => 'projects', 'f' => ['funded' => ['op' => 'in', 'values' => ['funded']]]])->assertSeeHtml('data-funded-explain');
        $all = $this->total($page);
        $page->call('fundedStateOnly', true)->assertSeeHtml('data-funded-explain');
        $financed = collect($page->viewData('stageTiles'))->firstWhere('key', 'financed')['count'];
        $this->assertSame($financed, $this->total($page));
        $this->assertLessThan($all, $financed, 'finished and cancelled projects are funded too');
        $page->call('fundedStateOnly', false);
        $this->assertSame($all, $this->total($page));
        $this->open()->assertDontSeeHtml('data-funded-explain');
    }

    public function test_the_address_opens_the_same_list(): void
    {
        $page = $this->open()->call('toggleFilterValue', 'city', (string) $this->city('DAM'))->call('sortTo', '-requested_amount')->set('search', 'a')->set('search', '');
        $again = $this->open(['ds' => 'projects', 'f' => $page->get('filters'), 'sort' => $page->get('tableSort'), 'w' => $page->get('whereParam')]);
        $this->assertSame($this->ids($page), $this->ids($again));
        $this->assertSame($page->viewData('list')['title'], $again->viewData('list')['title']);

        // The words of the search never stand in the address: they come back by the page's own session key.
        $page->set('search', 'DAM-1001');
        $token = $page->get('handoff');
        $this->assertNotSame('', (string) $token);
        $back = $this->open(['ds' => 'projects', 'f' => $page->get('filters'), 'h' => $token])->assertSet('search', 'DAM-1001');
        $this->assertSame($this->ids($page), $this->ids($back));
    }

    public function test_changing_the_source_keeps_what_exists_there_and_names_the_rest(): void
    {
        $dam = (string) $this->city('DAM');
        $page = $this->open()->call('toggleFilterValue', 'city', $dam)->call('setFilterRange', 'requested_amount', '1', '');
        $page->call('setSource', 'search_loans')->assertSet('source', 'search_loans');
        $this->assertSame([$dam], $page->get('filters')['city']['values']);
        $this->assertArrayNotHasKey('requested_amount', $page->get('filters'));
        $this->assertStringContainsString(DatasetRegistry::find('projects')->field('requested_amount')->label(), $page->get('askNote'));
    }

    public function test_states_with_no_project_are_hidden_but_the_chosen_one_stays(): void
    {
        $tiles = collect($this->open()->viewData('stageTiles'));
        $page = $this->open(['ds' => 'projects', 'f' => ['number' => ['op' => 'in', 'values' => ['999999']]]]);
        foreach ($tiles as $tile) {
            $page->assertDontSeeHtml('data-stage="'.$tile['key'].'"');
        }
        $page->call('toggleStage', $tiles[0]['key'])->assertSeeHtml('data-stage="'.$tiles[0]['key'].'"');
    }

    public function test_a_column_menu_sorts_and_filters_and_marks_its_column(): void
    {
        $page = $this->open()->assertDontSeeHtml('class="hc-l-dot"');
        $page->call('toggleFilterValue', 'city', (string) $this->city('DAM'))->assertSeeHtml('class="hc-l-dot"');
        $page->call('sortTo', 'requested_amount')->assertSeeHtml('aria-sort="ascending"');
        $amounts = array_map(fn ($r) => (float) $r->col_requested_amount, $page->viewData('rowsPage')->items());
        $sorted = $amounts;
        sort($sorted);
        $this->assertSame($sorted, $amounts);
    }

    public function test_picked_rows_are_what_excel_and_totals_use_and_the_whole_list_keeps_its_own(): void
    {
        $page = $this->open(['ds' => 'projects', 'cols' => 'number,state']);
        $ids = $this->ids($page);
        $picked = [$ids[1], $ids[3], $ids[4]];
        $page->set('picked', $picked);
        $this->assertSame('3', $this->figure($page));
        $this->assertGreaterThan(3, $this->total($page), 'the list itself is not narrowed');
        $numbers = DB::table('projects')->whereIn('id', $picked)->pluck('project_number')->map(fn ($n) => (string) $n)->sort()->values()->all();
        $rows = array_map(fn ($r) => preg_replace('/\D/', '', $r[0]), $this->csv($page));
        sort($rows);
        $this->assertSame($numbers, $rows);

        // The whole list, less one row taken out of it.
        $page->set('pickedAll', true)->set('picked', [$ids[0]]);
        $this->assertSame((string) ($this->total($page) - 1), $this->figure($page));
        $page->set('picked', []);
        $this->assertCount($this->total($page), $this->csv($page));
    }

    public function test_picks_survive_the_order_and_the_page_and_go_with_the_conditions_and_the_source(): void
    {
        $page = $this->open();
        $id = $this->ids($page)[0];
        $page->set('picked', [$id])->call('sortTo', 'requested_amount')->call('nextPage')->assertSet('picked', [$id]);
        $page->call('toggleFilterValue', 'city', (string) $this->city('DAM'))->assertSet('picked', []);
        $page->set('picked', [$id])->call('setSource', 'people')->assertSet('picked', []);
        $page->set('pickedAll', true)->set('search', 'x')->assertSet('pickedAll', false);
    }

    public function test_statistics_of_picked_rows_count_them_under_one_removable_chip(): void
    {
        $page = $this->open();
        $all = $this->total($page);
        $page->set('picked', array_slice($this->ids($page), 0, 2))->call('toSummary');
        $this->assertStringNotContainsString(urlencode('f[row]'), (string) $page->effects['redirect'], 'the ids stay in the session');
        $pivot = $this->follow($page, PivotWorkbench::class);
        $this->assertSame(2, $pivot->viewData('head')['total']);
        // Sent to a report from here, the analysis stays of the picked rows.
        $kept = clone $pivot;
        $kept->call('addToReport')->assertSet('error', null);
        $this->assertStringContainsString('"field":"row"', (string) json_encode(session()->all()));
        $pivot->assertSee(__('lists.rows_picked'))->call('removeFilter', Dataset::ROW);
        $this->assertSame($all, $pivot->viewData('head')['total']);
    }

    public function test_a_report_of_picked_rows_is_saved_and_opens_again(): void
    {
        $page = $this->open();
        $ids = array_slice($this->ids($page), 0, 3);
        $page->set('picked', $ids)->call('addToReport', null);
        $this->follow($page, ReportsPage::class);
        $report = Report::query()->where('account_id', auth()->id())->sole();
        $this->assertStringContainsString('"field":"row"', json_encode($report->pages));
        $this->assertEqualsCanonicalizing($ids, collect(data_get($report->pages, '*.items.*.data.filters'))->flatten(1)->filter()->firstWhere('field', 'row')['values'] ?? []);
        $opened = Livewire::withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)->assertOk();
        Livewire::withQueryParams([]);
        $this->assertSame($report->id, $opened->get('reportId'));
    }

    public function test_picked_rows_never_reach_another_city_nor_a_list_of_fields(): void
    {
        $alp = $this->city('ALP');
        $foreign = (string) DB::table('projects')->whereNull('deleted_at')->where('city_id', '<>', $alp)->value('id');
        $one = app(AccountProvisioner::class)->createPlain('one.city', 'one.city@hcsyria.org', Hash::make('a-long-test-password'), 'test:list');
        foreach ([...DatasetRegistry::find('projects')->viewCapabilities(), DatasetRegistry::find('projects')->exportCapability()] as $capability) {
            app(AccountProvisioner::class)->grant($one->fresh(), $alp, $capability, 'test:list');
        }
        $one->forceFill(['password_changed_at' => now()])->save();
        $this->as('one.city', [$alp]);
        $page = $this->open();
        $own = $this->ids($page)[0];
        $this->assertSame('1', $this->figure($page->set('picked', [$foreign, $own])));
        $this->assertCount(1, $this->csv($page));
        // What is no row id stops the action; it never becomes "the whole list".
        $page->set('picked', ['1 or 1=1'])->call('exportTable', 'csv')->assertNoRedirect()->assertSee(__('lists.too_many_picked', ['max' => QuerySpec::MAX_VALUES]));
        $page->set('picked', array_map('strval', range(1, QuerySpec::MAX_VALUES + 1)))->call('exportTable', 'csv')->assertNoRedirect();

        foreach (array_map(DatasetRegistry::find(...), DatasetRegistry::keys()) as $dataset) {
            foreach (['fields', 'filterable'] as $list) {
                $this->assertArrayNotHasKey(Dataset::ROW, $dataset->{$list}(), $dataset->key());
            }
        }
        // Written into the address it is ignored.
        $typed = $this->open(['ds' => 'projects', 'f' => [Dataset::ROW => ['op' => 'in', 'values' => [$own]]]]);
        $this->assertArrayNotHasKey(Dataset::ROW, $typed->get('filters'));
    }

    public function test_a_view_saved_before_opens_with_its_conditions(): void
    {
        $dam = (string) $this->city('DAM');
        $view = SavedView::create(['account_id' => auth()->id(), 'dataset' => 'projects', 'kind' => 'view', 'name' => 'old', 'is_shared' => false, 'is_default' => false, 'spec' => ['filters' => [['field' => 'city', 'op' => 'in', 'values' => [$dam]]], 'sort' => []]]);
        $page = $this->open();
        $page->call('applyView', $view->id)->assertSet('filters', ['city' => ['op' => 'in', 'values' => [$dam]]])->assertSeeHtml('data-chip="city"');
    }

    public function test_the_phone_parts_and_what_a_reader_without_export_sees(): void
    {
        $this->open()->assertSeeHtml('data-select-rows')->assertSeeHtml('data-open="filters-phone"')->assertSeeHtml('hc-l-card')->assertSeeHtml('data-export="list"');
        $this->get('/ar/explore?s=requests&ds=projects')->assertOk()->assertSee('data-new-request', false)->assertSee('data-section-tab="ready"', false);
        $this->get('/ar/explore?s=people&ds=people')->assertOk()->assertSee('data-new-person', false)->assertSee('data-project-tab="without"', false);
        $this->as('role.guest', DB::table('cities')->pluck('id')->all());
        $this->open()->assertDontSeeHtml('data-export="list"')->assertDontSeeHtml('data-open="download"')->assertDontSeeHtml("exportTable('xlsx')")
            ->set('picked', ['1'])->call('exportTable', 'csv')->assertForbidden();
    }
}
