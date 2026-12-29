<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Navigation;
use App\Support\SmartSearch;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** W4 «البحث الذكي»: one head for the table, chart and records; saved and ready views; the old addresses; the report editor's values. */
class SmartSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function cityId(): int
    {
        return (int) DB::table('cities')->where('code', 'DAM')->value('id');
    }

    public function test_reports_groups_analysis_and_documents_without_the_general_records_mode(): void
    {
        $account = $this->as('administrator');
        $items = collect(Navigation::for($account))->flatten(1)->keyBy('key');
        $this->assertTrue($items['data']['hidden']);
        $this->assertStringContainsString('/analyze', $items['reports']['url']);
        foreach (['ar', 'en'] as $locale) {
            $html = $this->get('/'.$locale.'/analyze')->assertOk()->getContent();
            foreach (['data-hub-tab="analysis"', 'data-hub-tab="reports"', 'data-mode="table"', 'data-mode="chart"'] as $marker) {
                $this->assertSame(1, substr_count($html, $marker));
            }
            $this->assertStringNotContainsString('data-mode="records"', $html);
            $this->assertSame(1, substr_count($html, '<h1'), 'one heading: the sentence of the conditions');
            $this->assertStringContainsString('/'.$locale.'/reports/documents', $html);
            $this->get('/'.$locale.'/reports/documents')->assertOk()->assertSeeHtml('data-hub-tab="analysis"');
        }
    }

    public function test_language_switch_preserves_real_query_without_route_view_defaults(): void
    {
        $this->as('administrator');
        foreach (['/analyze?ds=people&view=123', '/reports/documents'] as $path) {
            $url = '/ar'.$path;
            foreach (['en', 'ar'] as $locale) {
                $html = $this->get($url)->assertOk()->getContent();
                preg_match('/data-language-switch href="([^"]+)"/', $html, $match);
                $this->assertArrayHasKey(1, $match);
                $url = html_entity_decode($match[1], ENT_QUOTES);
                $this->assertSame('/'.$locale.parse_url($path, PHP_URL_PATH), parse_url($url, PHP_URL_PATH));
                $this->assertLessThanOrEqual(1, substr_count($url, '?'));
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $this->assertSame(str_starts_with($path, '/analyze') ? ['ds' => 'people', 'view' => '123'] : [], $query);
            }
        }
    }

    public function test_old_addresses_open_smart_search(): void
    {
        $this->as('administrator');
        $this->get('/ar/finance/analysis')->assertRedirect(route('analyze', ['locale' => 'ar', 'ds' => 'search_loans']));
        $this->get('/ar/reports/summary?ds=people&rows=sex')->assertRedirect(route('analyze', ['locale' => 'ar', 'ds' => 'people', 'rows' => 'sex']));
        $this->get('/ar/explore?ds=projects&v=pivot')->assertRedirect();
        $this->get('/ar/reports')->assertRedirect(route('reports.documents', ['locale' => 'ar']));

        // An old summary address keeps its row field.
        $component = Livewire::withQueryParams(['ds' => 'people', 'rows' => 'sex', 'v' => 'chart'])->test(PivotWorkbench::class);
        $this->assertSame('people', $component->get('source'));
        $this->assertSame('sex', $component->get('rowFields')[0]['field']);
        $this->assertTrue($component->get('showChart'));
    }

    public function test_the_loans_list_and_the_people_list_carry_the_analyze_button_only_where_the_source_is_read(): void
    {
        $this->as('financial');
        $this->get('/ar/loans')->assertOk()->assertSeeHtml('data-analyze="search_loans"')->assertDontSee(route('finance.analysis', ['locale' => 'ar']));
        $this->get('/ar/payments')->assertOk()->assertSeeHtml('data-analyze="installments"');
        $this->as('guest');
        $this->assertNull(SmartSearch::analyzeUrl(auth()->user(), 'search_loans'));
    }

    public function test_words_become_chips_and_words_it_cannot_read_are_a_search(): void
    {
        $this->as('administrator');
        $component = Livewire::test(PivotWorkbench::class, ['source' => 'projects'])->call('askWords', 'zzqx');
        $this->assertSame('zzqx', $component->get('search'));
        $component->assertSeeHtml('data-chip="search"')->call('clearSearch');
        $this->assertSame('', $component->get('search'));

        $records = Livewire::test(ExplorePage::class, ['source' => 'projects'])->call('askWords', 'qqzzx');
        $this->assertSame('qqzzx', $records->get('search'));
    }

    public function test_an_open_date_range_survives_the_switch_to_the_records(): void
    {
        $this->as('administrator');
        $component = Livewire::test(PivotWorkbench::class, ['source' => 'search_loans'])->call('askWords', 'قروض من 2026')->call('setMode', 'records');
        parse_str((string) parse_url($component->effects['redirect'], PHP_URL_QUERY), $query);

        $this->assertSame(['2026-01-01', ''], $query['f']['loan_date']['values']);
        $this->assertSame('finance', $query['s']);
    }

    public function test_switching_keeps_the_source_filters_search_and_the_analysis_both_ways(): void
    {
        $this->as('administrator');
        $component = Livewire::test(PivotWorkbench::class, ['source' => 'people'])
            ->call('addField', 'rows', 'sex')->set('search', 'Ali')->call('setMode', 'records');
        $url = $component->effects['redirect'];
        $this->assertStringContainsString('ds=people', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $sectionQuery);
        $this->assertSame('people', $sectionQuery['s']);
        $this->assertStringNotContainsString('Ali', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $records = Livewire::withQueryParams($query)->test(ExplorePage::class);
        $this->assertSame('Ali', $records->get('search'));
        $this->assertNotSame([], $records->get('pivotState'));
        $back = $records->call('setMode', 'table')->effects['redirect'];
        $this->assertStringContainsString('/analyze', $back);
        parse_str((string) parse_url($back, PHP_URL_QUERY), $query);

        $again = Livewire::withQueryParams($query)->test(PivotWorkbench::class);
        $this->assertSame('people', $again->get('source'));
        $this->assertSame('Ali', $again->get('search'));
        $this->assertContains('sex', array_column($again->get('rowFields'), 'field'));
    }

    public function test_a_saved_view_opens_by_its_id_over_the_default_view(): void
    {
        $me = $this->as('administrator');
        SavedView::create(['account_id' => $me->id, 'dataset' => 'people', 'kind' => 'report', 'name' => 'Default', 'columns' => null, 'is_shared' => false, 'is_default' => true,
            'spec' => ['filters' => [], 'rows' => ['field' => 'city'], 'measures' => [['key' => 'm1', 'type' => 'count']], 'analyze' => ['chart' => false]]]);
        $view = SavedView::create(['account_id' => $me->id, 'dataset' => 'search_loans', 'kind' => 'report', 'name' => 'Loans', 'columns' => null, 'is_shared' => false, 'is_default' => false,
            'spec' => ['filters' => [], 'rows' => ['field' => 'currency'], 'measures' => [['key' => 'm1', 'type' => 'count']], 'analyze' => ['chart' => true]]]);

        $component = Livewire::withQueryParams(['view' => $view->id])->test(PivotWorkbench::class);
        $this->assertSame('search_loans', $component->get('source'));
        $this->assertSame('currency', $component->get('rowFields')[0]['field']);
        $this->assertTrue($component->get('showChart'));
        $this->assertSame($view->id, $component->get('activeViewId'));
        $component->assertSeeLivewire('desk-view-pin');

        // Someone else's view that is not shared does not open.
        $other = $this->as('financial');
        $refused = Livewire::withQueryParams(['view' => $view->id])->test(PivotWorkbench::class);
        $this->assertNull($refused->get('activeViewId'));
        $this->assertNotSame($me->id, $other->id);
    }

    public function test_the_saved_panel_lists_ready_views_by_section_and_only_what_the_account_reads(): void
    {
        $admin = $this->as('administrator');
        $groups = collect(SmartSearch::saved($admin))->keyBy('key');
        $this->assertTrue($groups->has('projects-axes'));
        $this->assertCount(15, $groups['projects-axes']['items']);
        $this->assertTrue($groups->has('search_loans'));
        $this->assertTrue($groups->has('installments'));
        $labels = array_column($groups['installments']['items'], 'label');
        $this->assertContains(__('explore.q.installments.overdue_by_city'), $labels);
        $this->assertContains(__('explore.q.installments.collected_by_month'), $labels);

        $guest = $this->as('guest');
        $readable = DatasetRegistry::readableBy($guest);
        foreach (SmartSearch::saved($guest) as $group) {
            foreach ($group['items'] as $item) {
                parse_str((string) parse_url($item['href'], PHP_URL_QUERY), $query);
                $this->assertArrayHasKey($query['ds'] ?? 'projects', $readable);
            }
        }

        // A ready view fills the workbench: its filters, rows and value.
        $this->as('administrator');
        $component = Livewire::withQueryParams(['ds' => 'installments', 'preset' => 'overdue_by_city'])->test(PivotWorkbench::class);
        $this->assertSame(['op' => 'in', 'values' => ['overdue']], $component->get('filters')['status']);
        $this->assertSame('city', $component->get('rowFields')[0]['field']);
        $this->assertSame('sum', $component->get('values')[0]['type']);
    }

    public function test_the_report_editor_takes_the_median_and_the_recorded_counts_of_the_workbench(): void
    {
        $account = $this->as('administrator');
        $editor = app(ReportItemEditor::class);
        $dataset = DatasetRegistry::find('search_loans');
        $this->assertContains('median', $editor->tableTypes($dataset));
        $this->assertContains('filled', $editor->tableTypes($dataset));
        $this->assertTrue(ReportItemEditor::percentable('filled'));
        // An item the workbench adds goes through the editor and back unchanged in its values.
        $draft = $editor->draft(['type' => 'table', 'title' => 'T', 'data' => ['source' => 'search_loans', 'rows' => ['field' => 'city'],
            'measures' => [['key' => 'm1', 'type' => 'median', 'field' => 'amount'], ['key' => 'm2', 'type' => 'filled', 'field' => 'note', 'percent' => 'total']]]]);
        $item = $editor->item($account, $draft);
        $this->assertSame(['median', 'filled'], array_column($item['data']['measures'], 'type'));
        $this->assertSame(['amount', 'note'], array_column($item['data']['measures'], 'field'));
    }
}
