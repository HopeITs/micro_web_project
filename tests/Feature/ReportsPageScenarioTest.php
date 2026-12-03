<?php

namespace Tests\Feature;

use App\Livewire\ReportsPage;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\DataHub;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * X6.3 R3 + R4b: the Reports page as people use it: open it from Data & reports, start from the statistical template, ask a question
 * and add its chart, arrange pages, save, save as, share and copy, delete, refuse a contact number and a stale save, print and download.
 */
class ReportsPageScenarioTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    private int $first;

    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        [$this->first, $this->second] = DB::table('cities')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function account(string $username, ?string $role = null, ?int $city = null): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, $username.'@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:reports');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]); // not a one-time password
        if ($role !== null) {
            app(AccessRoles::class)->assign($account, $city ?? $this->first, $role, 'test:reports');
        }

        return $account->fresh();
    }

    private function audits(WebAccount $account, string $event): int
    {
        return DB::table('account_audit_events')->where('actor_account_id', $account->id)->where('event_type', $event)->count();
    }

    public function test_the_page_is_a_tab_of_data_and_reports_in_both_languages_and_refused_without_data(): void
    {
        $this->assertContains('reports', array_column(DataHub::tabs($this->admin), 'key'));
        $this->actingAs($this->admin);
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->get(route('reports.documents', ['locale' => $locale]))->assertOk()->assertSeeLivewire(ReportsPage::class)
                ->assertSee(__('data.tab.reports'))->assertSee(__('reports_page.question'))->assertSee(__('report_templates.city_statistical.name'))
                ->assertSee('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', false);
        }

        $nobody = $this->account('report.nobody');
        app(AccountProvisioner::class)->grant($nobody, $this->first, 'tasks.view', 'test:reports');
        $nobody = $nobody->fresh();
        $this->assertNotContains('reports', array_column(DataHub::tabs($nobody), 'key'));
        $this->actingAs($nobody)->get(route('reports.documents', ['locale' => 'ar']))->assertForbidden();
        // X6.4: nor the quick summary, nor the data page, and neither menu item.
        $this->assertSame([], DataHub::tabs($nobody));
        $this->get(route('reports.summary', ['locale' => 'ar']))->assertForbidden();
        $this->get(route('explore.index', ['locale' => 'ar']))->assertForbidden();
        $keys = collect(\App\Support\Navigation::for($nobody))->flatten(1)->pluck('key')->all();
        $this->assertNotContains('data', $keys);
        $this->assertNotContains('reports', $keys);
    }

    public function test_a_quick_summary_is_added_to_a_document_with_its_data_definition_only(): void
    {
        $this->actingAs($this->admin);
        app()->setLocale('ar');
        $summary = \Livewire\Livewire::test(\App\Livewire\ReportSummary::class)->set('source', 'projects')->set('rows', 'state')
            ->call('toggleFilterValue', 'stage', 'full')->set('search', 'DAM-1')->call('addToDocument');
        $url = (string) $summary->effects['redirect'];
        $this->assertStringContainsString('/ar/reports/documents?add=', $url);
        $this->assertStringNotContainsString('DAM-1', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $page = \Livewire\Livewire::withQueryParams($query)->test(ReportsPage::class)->assertSee(__('reports_page.add_new_page'));
        \Livewire\Livewire::withQueryParams([]);
        $answer = $page->get('answer');
        $this->assertSame('table', $answer['item']['type']);
        $this->assertSame(['source' => 'projects', 'rows' => ['field' => 'state']], array_intersect_key($answer['item']['data'], ['source' => 1, 'rows' => 1]));
        $this->assertSame([['field' => 'stage', 'op' => 'in', 'values' => ['full']]], $answer['item']['data']['filters']);
        $this->assertStringNotContainsString('DAM-1', json_encode($answer));
        $this->assertContains(__('reports_page.question_dropped'), $answer['notes']); // the search words are not carried
        $page->call('addAnswer', true);
        $this->assertSame('table', $page->get('pages')[$page->get('current')]['items'][0]['type']);

        // A token of nothing, or of another session, adds nothing.
        \Livewire\Livewire::withQueryParams(['add' => str_repeat('a', 16)])->test(ReportsPage::class)->assertSet('answer', null);
        \Livewire\Livewire::withQueryParams([]);
    }

    public function test_template_question_pages_and_save_with_audit_and_no_contact_numbers(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->call('startTemplate', 'city_statistical')
            ->assertSet('templateKey', 'city_statistical')
            ->assertSee(__('report_templates.city_statistical.c_projects'));
        $html = $page->html();
        $this->assertStringContainsString('<svg', $html);
        // No national number or mobile of any person is ever in the report.
        foreach (DB::table('people')->whereNotNull('national_number')->limit(50)->pluck('national_number') as $number) {
            $this->assertStringNotContainsString((string) $number, $html);
        }
        foreach (DB::table('people')->whereNotNull('mobile')->limit(50)->pluck('mobile') as $number) {
            $this->assertStringNotContainsString((string) $number, $html);
        }

        // A one-sentence question becomes a pie chart of the projects by status, added as a new page.
        $pages = count($page->get('pages'));
        $page->set('question', 'number of projects by status')->set('questionKind', 'pie')->call('ask');
        $answer = $page->get('answer');
        $this->assertNotNull($answer);
        $this->assertSame(['type' => 'chart', 'chart' => 'pie'], array_intersect_key($answer['item'], ['type' => 1, 'chart' => 1]));
        $this->assertSame('projects', $answer['item']['data']['source']);
        $this->assertSame('state', $answer['item']['data']['rows']['field']);
        $page->set('questionKind', 'table');
        $this->assertSame('table', $page->get('answer')['item']['type']);
        $page->call('addAnswer', true);
        $this->assertCount($pages + 1, $page->get('pages'));
        $this->assertSame('table', $page->get('pages')[$page->get('current')]['items'][0]['type']);
        $this->assertDatabaseHas('ai_queries', ['account_id' => $this->admin->id]);
        $page->set('question', 'zzzz qqqq')->call('ask')->assertSet('answer', null)->assertSet('error', __('reports_page.question_not_understood'));

        // Pages: add, move, remove.
        $page->call('addPage', 'page');
        $added = $page->get('current');
        $this->assertSame('page', $page->get('pages')[$added]['type']);
        $page->call('addItem', 'text')->call('movePage', $added, -1)->assertSet('current', $added - 1);
        $this->assertSame('text', $page->get('pages')[$added - 1]['items'][0]['type']);
        $page->call('removePage', $added - 1);
        $this->assertCount($pages + 1, $page->get('pages'));

        // A mobile number in a text is refused; the report is not saved.
        $page->call('selectPage', 1)->call('addItem', 'text');
        $items = $page->get('pages')[1]['items'];
        $page->call('setLines', count($items) - 1, 'paragraphs', 'Call 0933 123 456 for details');
        $page->set('name', 'City report')->call('save');
        $this->assertStringContainsString(__('report_saved.errors.contact_in_page', ['page' => 2]), (string) $page->get('error'));
        $this->assertSame(0, Report::query()->count());
        $page->call('removeItem', count($items) - 1)->call('save')->assertSet('error', null)->assertSet('dirty', false);
        $report = Report::query()->firstOrFail();
        $this->assertSame('City report', $report->name);
        $this->assertSame('city_statistical', $report->template_key);
        $this->assertSame(1, $this->audits($this->admin, 'reports.created'));

        // Parameters: one city and years, saved with the report.
        $page->set('cities', [(string) $this->first])->set('yearFrom', '2020')->set('yearTo', '2024')->assertSet('dirty', true)->call('save');
        $this->assertSame(['cities' => [$this->first], 'year_from' => 2020, 'year_to' => 2024], $report->fresh()->params);
        $this->assertSame(2, $report->fresh()->lock_version);
        $this->assertSame(1, $this->audits($this->admin, 'reports.updated'));
    }

    public function test_a_stale_save_is_refused_with_a_clear_message(): void
    {
        $store = app(ReportStore::class);
        $template = ReportTemplates::make('blank', 'ar');
        $report = $store->create($this->admin, 'تقرير', 'blank', [], $template['pages']);
        $page = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('reportId', $report->id)->assertSet('lockVersion', 1);
        // Saved meanwhile elsewhere (another tab).
        $store->update($this->admin, $report->id, 1, ['name' => 'تقرير آخر']);
        $page->set('name', 'تقرير ثالث')->call('save')->assertSet('error', __('report_saved.errors.stale'))->assertSet('dirty', true);
        $this->assertSame('تقرير آخر', $report->fresh()->name);
    }

    public function test_share_read_only_copy_unshare_and_delete(): void
    {
        $store = app(ReportStore::class);
        $template = ReportTemplates::make('city_statistical', 'ar');
        $owner = $this->account('report.owner', 'data-entry', $this->first);
        $report = $store->create($owner, 'تقرير المالك', 'city_statistical', ['cities' => [$this->first]], $template['pages']);
        $colleague = $this->account('report.colleague', 'data-entry', $this->second);

        // Not shared: the colleague cannot open it.
        Livewire::actingAs($colleague)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)->assertNotFound();

        $mine = Livewire::actingAs($owner)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->call('toggleShare')->assertSet('shared', true)->assertSet('message', __('reports_page.shared_on'));
        $this->assertTrue($report->fresh()->is_shared);
        $this->assertSame(1, $this->audits($owner, 'reports.shared'));

        // Shared: read only for the colleague, with their own cities' numbers (the owner's city is not theirs: no figures).
        $theirs = Livewire::actingAs($colleague)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('own', false)->assertSet('message', __('reports_page.out_of_scope'))
            ->assertSee(__('reports_page.state_read_only', ['name' => 'report.owner']))->assertDontSee(__('reports_page.question_go'));
        $theirs->set('name', 'سرقة')->call('save')->call('toggleShare')->call('deleteReport');
        $this->assertSame('تقرير المالك', $report->fresh()->name);
        $this->assertTrue($report->fresh()->is_shared);
        $this->assertSame([], $theirs->get('cities'));
        // … and may copy it: a private copy of their own.
        $theirs->set('saveAsName', 'نسختي')->call('saveAs')->assertSet('own', true)->assertSet('name', 'نسختي');
        $copy = Report::query()->where('account_id', $colleague->id)->firstOrFail();
        $this->assertFalse($copy->is_shared);
        $this->assertSame([], $copy->params['cities']);
        $this->assertSame(1, $this->audits($colleague, 'reports.copied'));
        // The store itself refuses a colleague's change (403), not only the page.
        try {
            $store->delete($colleague, $report->id);
            $this->fail('A colleague deleted a shared report.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // The owner: save as (the edited report under a new name), stop sharing, delete.
        Livewire::actingAs($owner);
        $mine->set('saveAsName', 'تقرير المالك 2')->call('saveAs')->assertSet('name', 'تقرير المالك 2');
        $this->assertSame(2, Report::query()->where('account_id', $owner->id)->count());
        $mine->call('openReport', $report->id)->call('toggleShare')->assertSet('shared', false);
        $this->assertFalse($report->fresh()->is_shared);
        $mine->call('deleteReport')->assertSet('reportId', null)->assertSet('message', __('reports_page.deleted'));
        $this->assertNull(Report::query()->find($report->id));
        $this->assertSame(1, $this->audits($owner, 'reports.deleted'));
    }

    public function test_print_and_files_are_authorised_audited_and_single_use(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');

        // Unsaved: a single-use token for each format.
        foreach (['pptx' => 'presentationml', 'docx' => 'wordprocessingml', 'xlsx' => 'spreadsheetml'] as $format => $type) {
            $page->call('download', $format)->assertRedirect();
            $url = $page->effects['redirect'];
            $this->assertStringContainsString('/reports/document/', $url);
            $file = $this->actingAs($this->admin)->get($url)->assertOk();
            $this->assertStringContainsString($type, (string) $file->headers->get('Content-Type'));
            $this->assertStringStartsWith('PK', $file->getContent());
            $this->get($url)->assertNotFound();
        }
        $page->call('download', 'print')->assertDispatched('report-print', function (string $event, array $params) use (&$print) {
            $print = $params['url'];

            return true;
        });
        $this->assertStringContainsString('size:A4 landscape', $this->get($print)->assertOk()->getContent());
        $this->assertSame(4, DB::table('account_audit_events')->where('event_type', 'reports.downloaded')->where('decision_locator', 'like', 'report:unsaved/%')->count());

        // Saved and unchanged: by its id.
        $page->set('name', 'للتنزيل')->call('save');
        $id = $page->get('reportId');
        $page->call('download', 'xlsx');
        $this->assertSame(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => 'xlsx']), $page->effects['redirect']);
        $this->get($page->effects['redirect'])->assertOk();
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.downloaded', 'decision_locator' => 'report:'.$id.'/format:xlsx']);

        // Without reports.export: no download buttons, no file, nothing audited.
        $reader = $this->account('report.reader', 'guest', $this->first);
        $theirs = Livewire::actingAs($reader)->test(ReportsPage::class)->call('startTemplate', 'city_statistical')
            ->assertSee(__('reports_page.no_export'))->call('download', 'pptx')->assertSet('error', __('reports_page.no_export'))->assertNoRedirect();
        $this->assertSame(0, $this->audits($reader, 'reports.downloaded'));
        $this->actingAs($reader)->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => 'pptx']))->assertNotFound();
        $this->assertNotNull($theirs);
    }

    /** @return array{0: int, 1: int} the page and item index of the first table or chart the test accepts */
    private function findItem(array $pages, \Closure $accept): array
    {
        foreach ($pages as $p => $page) {
            foreach ($page['items'] ?? [] as $j => $item) {
                if (in_array($item['type'], ['table', 'chart'], true) && $accept($item)) {
                    return [$p, $j];
                }
            }
        }
        $this->fail('No such table or chart.');
    }

    public function test_a_question_table_is_edited_switched_to_a_chart_cancelled_and_refused_outside_the_rules(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask')->call('addAnswer', true);
        $p = $page->get('current');
        $before = $page->get('pages')[$p]['items'][0];
        $this->assertSame('state', $before['data']['rows']['field']);

        // Edit: rows by project type, a second measure (beneficiaries each once, as a share of the total).
        $page->call('editItem', 0)->assertSet('editing', 0)->assertSee(__('reports_page.edit_apply'))
            ->set('draft.rows.field', 'project_type')->call('addMeasure')->set('draft.measures.1.type', 'persons')->set('draft.measures.1.percent', 'total')
            ->call('applyEdit')->assertSet('editing', null)->assertSet('draftError', null)->assertSet('dirty', true);
        $item = $page->get('pages')[$p]['items'][0];
        $this->assertSame('project_type', $item['data']['rows']['field']);
        $this->assertSame(['count', 'persons'], array_column($item['data']['measures'], 'type'));
        // The computed table follows: one row per project type, the two measures and the share.
        $document = app(ReportOutput::class)->preview($this->admin, [], [$page->get('pages')[$p]], 'en');
        $table = collect($document->pages[0]->elements)->first(fn ($e) => $e instanceof Table);
        $this->assertCount(4, $table->headers);
        $types = DB::table('projects')->whereNull('deleted_at')->distinct()->pluck('project_type_id')->filter()->count();
        $this->assertCount($types, $table->rows);
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), $table->total[1]);

        // Table to chart.
        $page->call('editItem', 0)->set('draft.kind', 'hbar')->call('applyEdit');
        $this->assertSame(['type' => 'chart', 'chart' => 'hbar'], array_intersect_key($page->get('pages')[$p]['items'][0], ['type' => 1, 'chart' => 1]));
        $chart = $page->get('pages')[$p]['items'][0];

        // Cancel leaves it as it was.
        $page->call('editItem', 0)->set('draft.rows.field', 'stage')->set('draft.kind', 'pie')->call('cancelEdit')->assertSet('editing', null);
        $this->assertSame($chart, $page->get('pages')[$p]['items'][0]);

        // A field a report may not use (national number) and the same field twice are refused; nothing changes.
        $page->call('editItem', 0)->set('draft.rows.field', 'national_number')->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_not_allowed'))->assertSet('editing', 0);
        $page->set('draft.rows.field', 'stage')->set('draft.columns.field', 'stage')->call('applyEdit')->assertSet('draftError', __('reports_page.edit_same_field'));
        $page->call('cancelEdit');
        $this->assertSame($chart, $page->get('pages')[$p]['items'][0]);

        // A source the account may not read: a projects-only account cannot move the chart to family members.
        $limited = $this->account('report.limited', 'communication', $this->first);
        Livewire::actingAs($limited)->test(ReportsPage::class)
            ->set('question', 'number of projects by status')->call('ask')->call('addAnswer', true)
            ->call('editItem', 0)->assertSet('editing', 0)
            ->set('draft.source', 'family_members')->assertSet('draftError', __('reports_page.edit_not_allowed'))
            ->call('applyEdit')->assertSet('draftError', __('reports_page.edit_not_allowed'));
    }

    public function test_template_elements_keep_their_bands_groups_and_conditions_when_edited(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        // The applicants' ages: bands of a number field.
        [$p, $j] = $this->findItem($page->get('pages'), fn ($i) => $i['type'] === 'table' && ($i['data']['rows']['field'] ?? null) === 'owner_years');
        $original = $page->get('pages')[$p]['items'][$j];
        $page->call('selectPage', $p)->call('editItem', $j);
        $this->assertCount(3, $page->get('draft')['rows']['bands']);
        $page->set('draft.rows.bands.2.label', '60 فأكثر')->call('addBand', 'rows')->set('draft.rows.bands.3.from', '80')->call('applyEdit')->assertSet('draftError', null);
        $bands = $page->get('pages')[$p]['items'][$j]['data']['rows']['bands'];
        $this->assertCount(4, $bands);
        $this->assertSame(['from' => 19, 'to' => 43, 'label' => '19-42'], $bands[0]);
        $this->assertSame('60 فأكثر', $bands[2]['label']);
        $this->assertSame($original['data']['measures'][1]['filters'], $page->get('pages')[$p]['items'][$j]['data']['measures'][1]['filters']);

        // Value groups (ongoing / closed) and the data's own condition (funded only) survive an edit of the chart kind.
        [$p, $j] = $this->findItem($page->get('pages'), fn ($i) => ! empty($i['data']['rows']['groups']) && ! empty($i['data']['filters']));
        $original = $page->get('pages')[$p]['items'][$j];
        $page->call('selectPage', $p)->call('editItem', $j)->set('draft.kind', 'bar')->call('applyEdit')->assertSet('draftError', null);
        $edited = $page->get('pages')[$p]['items'][$j];
        $this->assertSame('bar', $edited['chart']);
        $this->assertSame($original['data']['rows']['groups'], $edited['data']['rows']['groups']);
        $this->assertSame($original['data']['filters'], $edited['data']['filters']);
        // The edited report is still a valid definition that saves.
        $page->set('name', 'معدّل')->call('save')->assertSet('error', null)->assertSet('dirty', false);
    }

    public function test_a_shared_report_cannot_be_edited_by_someone_else(): void
    {
        $template = ReportTemplates::make('city_statistical', 'ar');
        $report = app(ReportStore::class)->create($this->admin, 'مشترك', 'city_statistical', [], $template['pages']);
        app(ReportStore::class)->share($this->admin, $report->id);
        $colleague = $this->account('report.reader2', 'data-entry', $this->second);
        [$p, $j] = $this->findItem($report->pages, fn ($i) => $i['type'] === 'table');
        $theirs = Livewire::actingAs($colleague)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('own', false)->call('selectPage', $p)->assertDontSee(__('reports_page.edit_data'))
            ->call('editItem', $j)->assertSet('editing', null)
            ->set('draft', ['kind' => 'pie'])->call('applyEdit')->call('save');
        $this->assertSame($report->pages, $theirs->get('pages'));
        $this->assertSame($report->pages, $report->fresh()->pages);
    }

    public function test_changing_a_field_warns_that_its_bands_or_groups_go_and_choosing_it_again_brings_them_back(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        [$p, $j] = $this->findItem($page->get('pages'), fn ($i) => $i['type'] === 'table' && ($i['data']['rows']['field'] ?? null) === 'owner_years');
        $original = $page->get('pages')[$p]['items'][$j];
        $page->call('selectPage', $p)->call('editItem', $j)->assertDontSee(__('reports_page.edit_lost_bands'))
            ->set('draft.rows.field', 'owner_sex')->assertSet('draft.rows.lost', 'bands')->assertSee(__('reports_page.edit_lost_bands'));
        // The same field again: nothing is dropped.
        $page->set('draft.rows.field', 'owner_years')->assertSet('draft.rows.lost', '')->assertDontSee(__('reports_page.edit_lost_bands'));
        $this->assertCount(3, $page->get('draft')['rows']['bands']);
        // Cancel keeps them.
        $page->set('draft.rows.field', 'owner_sex')->call('cancelEdit');
        $this->assertSame($original, $page->get('pages')[$p]['items'][$j]);

        // Value groups too (ongoing / closed of the funded projects).
        [$p, $j] = $this->findItem($page->get('pages'), fn ($i) => ! empty($i['data']['rows']['groups']));
        $page->call('selectPage', $p)->call('editItem', $j)->set('draft.rows.field', 'stage')
            ->assertSet('draft.rows.lost', 'groups')->assertSee(__('reports_page.edit_lost_groups'));
    }

    public function test_an_added_measure_never_clashes_and_a_refusal_names_its_reason(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->set('question', 'number of projects by status')->call('ask')->call('addAnswer', true);
        $p = $page->get('current');
        // The first measure is named "m2" (as a live number may refer to it); the added one takes a key of its own.
        $page->call('editItem', 0)->set('draft.measures.0.key', 'm2')->call('addMeasure');
        $this->assertSame('m3', $page->get('draft')['measures'][1]['key']);
        $page->call('applyEdit')->assertSet('draftError', null);
        $this->assertSame(['m2', 'm3'], array_column($page->get('pages')[$p]['items'][0]['data']['measures'], 'key'));

        // A clash typed by hand is refused with its own reason, not a generic message.
        $page->call('editItem', 0)->set('draft.measures.1.key', 'm2')->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_invalid').' '.__('reports_page.reason_key_twice', ['measure' => __('reports_page.edit_measure_n', ['n' => 2]), 'key' => 'm2']))
            ->assertSet('editing', 0);
        $this->assertSame(['m2', 'm3'], array_column($page->get('pages')[$p]['items'][0]['data']['measures'], 'key'));
    }

    public function test_the_order_of_the_rows_and_the_age_basis_are_edited(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask')->call('addAnswer', true);
        $p = $page->get('current');
        $page->call('editItem', 0)->assertSee(__('reports_page.edit_sort'))
            ->set('draft.sort', '#label')->set('draft.sortDir', 'asc')->call('applyEdit')->assertSet('draftError', null);
        $this->assertSame(['by' => '#label', 'dir' => 'asc'], $page->get('pages')[$p]['items'][0]['sort']);
        $table = collect(app(ReportOutput::class)->preview($this->admin, [], [$page->get('pages')[$p]], 'en')->pages[0]->elements)->first(fn ($e) => $e instanceof Table);
        $labels = array_values(array_filter(array_column($table->rows, 0), fn ($l) => $l !== __('report_builder.not_set')));
        $sorted = $labels;
        natcasesort($sorted);
        $this->assertSame(array_values($sorted), $labels);

        // By the count, largest first; a measure the table does not have is refused.
        $page->call('editItem', 0)->set('draft.sort', 'm1')->set('draft.sortDir', 'desc')->call('applyEdit')->assertSet('draftError', null);
        $table = collect(app(ReportOutput::class)->preview($this->admin, [], [$page->get('pages')[$p]], 'en')->pages[0]->elements)->first(fn ($e) => $e instanceof Table);
        $counts = array_column(array_filter($table->rows, fn ($r) => $r[0] !== __('report_builder.not_set')), 1);
        $desc = $counts;
        rsort($desc);
        $this->assertSame($desc, array_values($counts));
        $page->call('editItem', 0)->set('draft.sort', 'nope')->call('applyEdit')->assertSet('draftError', __('reports_page.edit_sort_invalid'));
        $page->set('draft.sort', '')->call('applyEdit')->assertSet('draftError', null);
        $this->assertArrayNotHasKey('sort', $page->get('pages')[$p]['items'][0]);

        // The template's applicant ages are counted at the report date; the form shows it and can go back to the request date.
        $page->call('startTemplate', 'city_statistical');
        [$p, $j] = $this->findItem($page->get('pages'), fn ($i) => $i['type'] === 'table' && ($i['data']['rows']['field'] ?? null) === 'owner_years');
        $this->assertSame('report', $page->get('pages')[$p]['items'][$j]['data']['rows']['basis']);
        $page->call('selectPage', $p)->call('editItem', $j)->assertSet('draft.rows.basis', 'report')->assertSee(__('reports_page.edit_basis_report'))
            ->set('draft.rows.basis', '')->call('applyEdit')->assertSet('draftError', null);
        $this->assertArrayNotHasKey('basis', $page->get('pages')[$p]['items'][$j]['data']['rows']);

        // A definition sorted by a key it lacks, or sorted with several row fields, is refused.
        $data = ['source' => 'projects', 'rows' => ['field' => 'stage'], 'measures' => [['key' => 'n', 'type' => 'count']]];
        foreach ([['by' => 'x', 'dir' => 'asc'], ['by' => 'n', 'dir' => 'up'], ['by' => 'n'], 'n'] as $sort) {
            try {
                app(ReportDefinition::class)->validate([['type' => 'page', 'title' => 'T', 'items' => [['type' => 'table', 'data' => $data, 'sort' => $sort]]]]);
                $this->fail('Accepted sort '.json_encode($sort));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_share_base_and_the_name_of_the_not_set_row_are_edited(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask')->call('addAnswer', true);
        $p = $page->get('current');
        $page->call('editItem', 0)->set('draft.measures.0.percent', 'total')->assertSee(__('reports_page.edit_share_base'))
            ->set('draft.measures.0.base', 'set')->set('draft.rows.emptyLabel', 'Unspecified')->call('applyEdit')->assertSet('draftError', null);
        $item = $page->get('pages')[$p]['items'][0];
        $this->assertSame('set', $item['data']['measures'][0]['base']);
        $this->assertSame('Unspecified', $item['data']['rows']['empty_label']);
        // Without a share the base goes; an empty name goes too.
        $page->call('editItem', 0)->assertSet('draft.measures.0.base', 'set')->assertSet('draft.rows.emptyLabel', 'Unspecified')
            ->set('draft.measures.0.percent', '')->set('draft.rows.emptyLabel', '')->call('applyEdit')->assertSet('draftError', null);
        $item = $page->get('pages')[$p]['items'][0];
        $this->assertArrayNotHasKey('base', $item['data']['measures'][0]);
        $this->assertArrayNotHasKey('empty_label', $item['data']['rows']);
    }
}
