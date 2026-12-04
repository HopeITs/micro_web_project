<?php

namespace Tests\Feature;

use App\Livewire\ReportsPage;
use App\Livewire\ReportSummary;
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
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * X6.3 R3 + R4b, X8.5b: the report documents screen as people use it: the two starts and the list with direct downloads, a report
 * stored as soon as it is started and saved automatically, a sentence that adds a table or chart where the person is, pages arranged
 * in place, writing blocks, share and copy, delete, a refused contact number and a lock conflict, print and download.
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
                ->assertSee(__('data.tab.reports'))->assertSee(__('reports_page.documents_title'))->assertSee(__('reports_page.start.city_statistical'))
                ->assertSee(__('reports_page.start.blank'))->assertSee(__('reports_page.no_reports'))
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
        $keys = collect(Navigation::for($nobody))->flatten(1)->pluck('key')->all();
        $this->assertNotContains('data', $keys);
        $this->assertNotContains('reports', $keys);
    }

    public function test_a_quick_summary_is_added_to_a_document_with_its_data_definition_only(): void
    {
        $this->actingAs($this->admin);
        app()->setLocale('ar');
        $summary = Livewire::test(ReportSummary::class)->set('source', 'projects')->set('rows', 'state')
            ->call('toggleFilterValue', 'stage', 'full')->set('search', 'DAM-1')->call('addToDocument');
        $url = (string) $summary->effects['redirect'];
        $this->assertStringContainsString('/ar/reports/documents?add=', $url);
        $this->assertStringNotContainsString('DAM-1', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        // X8.5b: it lands as a new page of a new report, stored at once, with a visible confirmation.
        $page = Livewire::withQueryParams($query)->test(ReportsPage::class);
        Livewire::withQueryParams([]);
        $report = Report::query()->where('account_id', $this->admin->id)->sole();
        $this->assertSame($report->id, $page->get('reportId'));
        $last = $report->pages[count($report->pages) - 1];
        $item = $last['items'][0];
        $this->assertSame('table', $item['type']);
        $this->assertSame(['source' => 'projects', 'rows' => ['field' => 'state']], array_intersect_key($item['data'], ['source' => 1, 'rows' => 1]));
        $this->assertSame([['field' => 'stage', 'op' => 'in', 'values' => ['full']]], $item['data']['filters']);
        $this->assertStringNotContainsString('DAM-1', json_encode($report->pages));
        $this->assertStringContainsString(__('reports_page.incoming_added', ['n' => count($report->pages)]), (string) $page->get('message'));
        $this->assertStringContainsString(__('reports_page.question_dropped'), (string) $page->get('message')); // the search words are not carried
        $page->assertSee(__('reports_page.incoming_added', ['n' => count($report->pages)]))->assertDispatched('report-scroll');

        // The token is used once: the same address again adds nothing.
        Livewire::withQueryParams($query)->test(ReportsPage::class)->assertSet('reportId', null);
        // A token of nothing, or of another session, adds nothing.
        Livewire::withQueryParams(['add' => str_repeat('a', 16)])->test(ReportsPage::class)->assertSet('reportId', null);
        Livewire::withQueryParams([]);
        $this->assertSame(1, Report::query()->count());

        // With a report of the viewer's own open, the result goes to its end.
        $again = Livewire::test(ReportSummary::class)->set('source', 'projects')->set('rows', 'state')->call('addToDocument');
        parse_str((string) parse_url((string) $again->effects['redirect'], PHP_URL_QUERY), $query);
        $pages = count($report->pages);
        Livewire::withQueryParams([...$query, 'r' => (string) $report->id])->test(ReportsPage::class)->assertSet('reportId', $report->id);
        Livewire::withQueryParams([]);
        $this->assertCount($pages + 1, $report->fresh()->pages);
        $this->assertSame(1, Report::query()->count());
    }

    /** Figures computed after the page: every pending one is loaded as the browser does it (one request each), then the page is drawn. */
    private function loadFigures($page): void
    {
        for ($i = 0; $i < 300 && preg_match('/data-fig="([a-f0-9]{32})"/', $page->html(), $m) === 1; $i++) {
            $page->call('loadFigure', $m[1])->call('$refresh');
        }
        $this->assertStringNotContainsString('data-fig="', $page->html());
    }

    /** @return list<string> SQL of figure data (records read or counted); lookups, reports, grants and audit are not figures */
    private function dataQueries(array $queries): array
    {
        // (A lookup check such as "count(distinct name_ar) from person_states" is not a figure.)
        return array_values(array_filter($queries, fn ($sql) => preg_match('/\bfrom\s+["`]?(projects|people|beneficiaries|families|family_members)["`]?(\s|$)|group by/i', $sql) === 1));
    }

    /** @return int the index of the first content page */
    private function contentPage(array $pages): int
    {
        foreach ($pages as $p => $page) {
            if ($page['type'] === 'page') {
                return $p;
            }
        }
        $this->fail('No content page.');
    }

    public function test_template_question_pages_and_automatic_save_with_audit_and_no_contact_numbers(): void
    {
        app()->setLocale('en');
        // Started: stored at once under the template's name, and opened.
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)
            ->call('startTemplate', 'city_statistical')
            ->assertSet('templateKey', 'city_statistical')
            ->assertSee(__('report_templates.city_statistical.c_projects'))
            ->assertSee(__('reports_page.autosaved'));
        $report = Report::query()->sole();
        $this->assertSame($report->id, $page->get('reportId'));
        $this->assertSame(__('report_templates.city_statistical.name'), $report->name);
        $this->assertSame(1, $this->audits($this->admin, 'reports.created'));
        $this->loadFigures($page);
        $html = $page->html();
        $this->assertStringContainsString('<svg', $html);
        // No national number or mobile of any person is ever in the report.
        foreach (DB::table('people')->whereNotNull('national_number')->limit(50)->pluck('national_number') as $number) {
            $this->assertStringNotContainsString((string) $number, $html);
        }
        foreach (DB::table('people')->whereNotNull('mobile')->limit(50)->pluck('mobile') as $number) {
            $this->assertStringNotContainsString((string) $number, $html);
        }
        // The same template again gets a free name.
        Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical')
            ->assertSet('name', __('report_templates.city_statistical.name').' (2)');

        // A one-sentence question becomes a pie chart of the projects by status, added as a new page at the end and saved.
        $pages = count($page->get('pages'));
        $page->set('question', 'number of projects by status')->set('questionKind', 'pie')->call('ask')
            ->assertSet('error', null)->assertSet('dirty', false)->assertSee(__('reports_page.answer_added'));
        $this->assertCount($pages + 1, $page->get('pages'));
        $last = $pages;
        $item = $page->get('pages')[$last]['items'][0];
        $this->assertSame(['type' => 'chart', 'chart' => 'pie'], array_intersect_key($item, ['type' => 1, 'chart' => 1]));
        $this->assertSame('projects', $item['data']['source']);
        $this->assertSame('state', $item['data']['rows']['field']);
        $this->assertCount($pages + 1, $report->fresh()->pages);
        // Its shape changes in one click (and is saved).
        $page->call('setKind', $last, 0, 'table');
        $this->assertSame('table', $page->get('pages')[$last]['items'][0]['type']);
        $this->assertSame('table', $report->fresh()->pages[$last]['items'][0]['type']);
        $this->assertDatabaseHas('ai_queries', ['account_id' => $this->admin->id]);
        $page->set('question', 'zzzz qqqq')->call('ask')->assertSet('error', __('reports_page.question_not_understood'));
        $this->assertCount($pages + 1, $page->get('pages'));

        // Pages: a new one at the end, a writing block in it, moved up, removed.
        $page->call('addPage', 'page');
        $added = $page->get('current');
        $this->assertSame(count($page->get('pages')) - 1, $added);
        $this->assertSame('page', $page->get('pages')[$added]['type']);
        $page->call('addItem', 'text', $added)->assertDispatched('report-focus');
        $this->assertSame(['type' => 'text', 'blocks' => []], $page->get('pages')[$added]['items'][0]);
        // An empty writing block is not stored.
        $this->assertSame([], $report->fresh()->pages[$added]['items']);
        $page->call('movePage', $added, -1)->assertSet('current', $added - 1);
        $this->assertSame('text', $page->get('pages')[$added - 1]['items'][0]['type']);
        $page->call('removePage', $added - 1);
        $this->assertCount($pages + 1, $page->get('pages'));

        // A mobile number in a text is refused: the change is not stored and the reason is shown with a retry.
        $c = $this->contentPage($page->get('pages'));
        $page->call('addItem', 'text', $c);
        $items = $page->get('pages')[$c]['items'];
        $page->call('setBlocks', $c, count($items) - 1, [['kind' => 'p', 'text' => 'Call 0933 123 456 for details']]);
        $this->assertStringContainsString(__('report_saved.errors.contact_in_page', ['page' => $c + 1]), (string) $page->get('error'));
        $page->assertSet('dirty', true)->assertSee(__('reports_page.retry'));
        $this->assertStringNotContainsString('0933', json_encode($report->fresh()->pages));
        $page->call('removeItem', count($items) - 1, $c)->assertSet('error', null)->assertSet('dirty', false);

        // The name and the parameters are saved as they change.
        $page->set('name', 'City report')->assertSet('dirty', false);
        $this->assertSame('City report', $report->fresh()->name);
        $page->set('cities', [(string) $this->first])->set('yearFrom', '2020')->set('yearTo', '2024')->assertSet('dirty', false);
        $this->assertSame(['cities' => [$this->first], 'year_from' => 2020, 'year_to' => 2024], $report->fresh()->params);
        $this->assertGreaterThan(1, $report->fresh()->lock_version);
        $this->assertGreaterThan(0, $this->audits($this->admin, 'reports.updated'));

        // Back to the list: it is there, with its downloads.
        $page->call('closeReport')->assertSet('reportId', null)->assertSee('City report')
            ->assertSee(route('reports.saved.document', ['locale' => 'en', 'report' => $report->id, 'format' => 'docx']), false);
    }

    public function test_a_lock_conflict_is_shown_and_either_kept_or_reloaded(): void
    {
        $store = app(ReportStore::class);
        $template = ReportTemplates::make('blank', 'ar');
        $report = $store->create($this->admin, 'تقرير', 'blank', [], $template['pages']);
        $page = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('reportId', $report->id)->assertSet('lockVersion', 1);
        // Saved meanwhile elsewhere (another tab).
        $store->update($this->admin, $report->id, 1, ['name' => 'تقرير آخر']);
        $page->set('name', 'تقرير ثالث')->assertSet('error', __('report_saved.errors.stale'))->assertSet('conflict', true)->assertSet('dirty', true)
            ->assertSee(__('reports_page.conflict'))->assertSee(__('reports_page.conflict_keep_mine'));
        $this->assertSame('تقرير آخر', $report->fresh()->name);
        // Keep mine: saved over the other version.
        $page->call('saveOver')->assertSet('conflict', false)->assertSet('error', null)->assertSet('dirty', false);
        $this->assertSame('تقرير ثالث', $report->fresh()->name);

        // Or reload the saved one: this one's change is dropped.
        $store->update($this->admin, $report->id, $report->fresh()->lock_version, ['name' => 'من نافذة أخرى']);
        $page->set('name', 'لن يُحفظ')->assertSet('conflict', true)->call('reloadSaved')->assertSet('conflict', false)->assertSet('name', 'من نافذة أخرى');
        $this->assertSame('من نافذة أخرى', $report->fresh()->name);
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

        // Shared: in the colleague's list, read only, with their own cities' numbers (the owner's city is not theirs: no figures).
        Livewire::withQueryParams([])->actingAs($colleague)->test(ReportsPage::class)->assertSee(__('reports_page.shared_with_me'))->assertSee('تقرير المالك');
        $theirs = Livewire::actingAs($colleague)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('own', false)->assertSet('message', __('reports_page.out_of_scope'))
            ->assertSee(__('reports_page.state_read_only', ['name' => 'report.owner']))->assertSee(__('reports_page.copy_mine'))
            ->assertDontSee(__('reports_page.add_text_block'))->assertDontSee('contenteditable', false)->assertDontSee(__('reports_page.edit_data'));
        $theirs->set('name', 'سرقة')->call('save')->call('toggleShare')->call('deleteReport')->call('addPage', 'page')
            ->call('setBlocks', 2, 1, [['kind' => 'p', 'text' => 'x']]);
        $this->assertSame('تقرير المالك', $report->fresh()->name);
        $this->assertSame($template['pages'], $report->fresh()->pages);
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

        // The owner: a copy (the edited report under a new name), stop sharing, delete.
        Livewire::actingAs($owner);
        $mine->set('saveAsName', 'تقرير المالك 2')->call('saveAs')->assertSet('name', 'تقرير المالك 2');
        $this->assertSame(2, Report::query()->where('account_id', $owner->id)->count());
        $mine->call('openReport', $report->id)->call('toggleShare')->assertSet('shared', false);
        $this->assertFalse($report->fresh()->is_shared);
        $mine->call('deleteReport')->assertSet('reportId', null)->assertSet('message', __('reports_page.deleted'));
        $this->assertNull(Report::query()->find($report->id));
        $this->assertSame(1, $this->audits($owner, 'reports.deleted'));
    }

    public function test_print_and_files_from_the_report_and_from_the_list_are_authorised_and_audited(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        $id = $page->get('reportId');
        $page->assertSee(__('reports_page.download_hint_docx'));

        // Saved as shown: by its id.
        foreach (['pptx' => 'presentationml', 'docx' => 'wordprocessingml', 'xlsx' => 'spreadsheetml'] as $format => $type) {
            $page->call('download', $format)->assertRedirect();
            $url = $page->effects['redirect'];
            $this->assertSame(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => $format]), $url);
            $file = $this->actingAs($this->admin)->get($url)->assertOk();
            $this->assertStringContainsString($type, (string) $file->headers->get('Content-Type'));
            $this->assertStringStartsWith('PK', $file->getContent());
            $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.downloaded', 'decision_locator' => 'report:'.$id.'/format:'.$format]);
        }
        $page->call('download', 'print')->assertDispatched('report-print', function (string $event, array $params) use (&$print) {
            $print = $params['url'];

            return true;
        });
        $this->assertStringContainsString('size:A4 landscape', $this->get($print)->assertOk()->getContent());

        // Not saved (saved meanwhile elsewhere): the version shown, through a single-use token.
        app(ReportStore::class)->update($this->admin, $id, $page->get('lockVersion'), ['name' => 'elsewhere']);
        $page->set('name', 'shown')->assertSet('conflict', true)->call('download', 'docx');
        $url = $page->effects['redirect'];
        $this->assertStringContainsString('/reports/document/', $url);
        $this->get($url)->assertOk();
        $this->get($url)->assertNotFound();
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'reports.downloaded')->where('decision_locator', 'like', 'report:unsaved/%')->count());

        // From the list, without opening it: the same addresses.
        Livewire::actingAs($this->admin)->test(ReportsPage::class)->assertSet('reportId', null)
            ->assertSee(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => 'docx']), false)
            ->assertSee(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => 'print']), false);

        // Without reports.export: no download menu or list links, no file, nothing audited.
        $reader = $this->account('report.reader', 'guest', $this->first);
        $theirs = Livewire::actingAs($reader)->test(ReportsPage::class)->call('startTemplate', 'city_statistical')
            ->assertSee(__('reports_page.no_export'))->assertDontSee(__('reports_page.download_hint_docx'))
            ->call('download', 'pptx')->assertSet('error', __('reports_page.no_export'))->assertNoRedirect();
        $own = $theirs->get('reportId');
        Livewire::actingAs($reader)->test(ReportsPage::class)
            ->assertDontSee(route('reports.saved.document', ['locale' => 'ar', 'report' => $own, 'format' => 'docx']), false);
        $this->assertSame(0, $this->audits($reader, 'reports.downloaded'));
        $this->actingAs($reader)->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $id, 'format' => 'pptx']))->assertNotFound();
        $this->actingAs($reader)->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $own, 'format' => 'pptx']))->assertForbidden();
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
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask');
        $p = $page->get('current');
        $before = $page->get('pages')[$p]['items'][0];
        $this->assertSame('state', $before['data']['rows']['field']);

        // Edit: rows by project type, a second measure (beneficiaries each once, as a share of the total).
        // X8.5b: in place, under its block: the sentence, "more options", each change applied (and saved) as it is made.
        $page->call('editItem', 0)->assertSet('editing', 0)->assertSee(__('reports_page.done'))->assertSee(__('reports_page.sentence_show'))
            ->assertSee(__('reports_page.more_options'))
            ->set('draft.rows.field', 'project_type');
        $this->assertSame('project_type', $page->get('pages')[$p]['items'][0]['data']['rows']['field']);
        $this->assertSame('project_type', Report::query()->findOrFail($page->get('reportId'))->pages[$p]['items'][0]['data']['rows']['field']);
        $page->call('addMeasure')->set('draft.measures.1.type', 'persons')->set('draft.measures.1.percent', 'total')
            ->call('applyEdit')->assertSet('editing', null)->assertSet('draftError', null)->assertSet('dirty', false);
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

        // Table to chart (the shape switch of the block, or the same in the open editor).
        $page->call('setKind', $p, 0, 'bar');
        $this->assertSame('bar', $page->get('pages')[$p]['items'][0]['chart']);
        $page->call('editItem', 0)->set('draft.kind', 'hbar')->call('applyEdit');
        $this->assertSame(['type' => 'chart', 'chart' => 'hbar'], array_intersect_key($page->get('pages')[$p]['items'][0], ['type' => 1, 'chart' => 1]));
        $chart = $page->get('pages')[$p]['items'][0];

        // "Undo" puts it back as it was when the editor opened.
        $page->call('editItem', 0)->set('draft.rows.field', 'stage')->set('draft.kind', 'pie');
        $this->assertSame('pie', $page->get('pages')[$p]['items'][0]['chart']);
        $page->call('cancelEdit')->assertSet('editing', null);
        $this->assertSame($chart, $page->get('pages')[$p]['items'][0]);

        // A field a report may not use (national number) and the same field twice are refused; nothing changes.
        $page->call('editItem', 0)->set('draft.rows.field', 'national_number')->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_not_allowed'))->assertSet('editing', 0);
        $page->set('draft.rows.field', 'stage')->set('draft.columns.field', 'stage')->call('applyEdit')->assertSet('draftError', __('reports_page.edit_same_field'));
        $page->call('cancelEdit');
        $this->assertSame($chart, $page->get('pages')[$p]['items'][0]);

        // A source the account may not read: a projects-only account cannot move the chart to family members.
        $limited = $this->account('report.limited', 'communication', $this->first);
        Livewire::actingAs($limited)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->call('ask')
            ->call('editItem', 0)->assertSet('editing', 0)
            ->call('sentenceMeasure', 'source:family_members')->assertSet('draftError', __('reports_page.edit_not_allowed'))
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
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->call('ask');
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
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask');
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
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask');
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

    public function test_writing_blocks_are_reduced_to_plain_blocks_and_shown_as_written(): void
    {
        // Whatever the browser sends becomes {kind: p|h|li, text}: plain text ("<" kept), no control characters, "**" in pairs, only known numbers.
        $clean = ReportsPage::cleanBlocks([
            ['kind' => 'h', 'text' => '<script>x</script>Results <b>2026</b>'],
            ['kind' => 'p', 'text' => "Funded **{{n:p}}** projects{{n:zz}} {{bad}}\u{0007} and **open"],
            ['kind' => 'li', 'text' => '   '],
            ['kind' => 'blink', 'text' => 'a *b* ***c***'],
            ['kind' => 'li', 'text' => ['not text']],
            'nothing',
            ['kind' => 'li', 'text' => str_repeat('x', ReportDefinition::MAX_TEXT + 50)],
        ], ['p']);
        $this->assertSame([
            ['kind' => 'h', 'text' => '<script>x</script>Results <b>2026</b>'],
            ['kind' => 'p', 'text' => 'Funded **{{n:p}}** projects and open'],
            ['kind' => 'p', 'text' => 'a *b* **c**'],
            ['kind' => 'li', 'text' => str_repeat('x', ReportDefinition::MAX_TEXT)],
        ], $clean);
        $this->assertCount(ReportDefinition::MAX_LINES, ReportsPage::cleanBlocks(array_fill(0, 60, ['kind' => 'p', 'text' => 'a']), []));

        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $p = $this->contentPage($page->get('pages'));
        $page->assertSee(__('reports_page.start_with'))->call('addItem', 'text', $p, 0)
            ->call('setBlocks', $p, 0, [['kind' => 'h', 'text' => 'Summary'], ['kind' => 'p', 'text' => 'We funded **many** projects.'],
                ['kind' => 'li', 'text' => 'First'], ['kind' => 'li', 'text' => 'Second <i>x</i>']])
            ->assertSet('error', null)->assertSet('dirty', false)->call('$refresh');
        $blocks = [['kind' => 'h', 'text' => 'Summary'], ['kind' => 'p', 'text' => 'We funded **many** projects.'], ['kind' => 'li', 'text' => 'First'], ['kind' => 'li', 'text' => 'Second <i>x</i>']];
        $this->assertSame(['type' => 'text', 'blocks' => $blocks], $page->get('pages')[$p]['items'][0]);
        $this->assertSame($blocks, Report::query()->findOrFail($page->get('reportId'))->pages[$p]['items'][0]['blocks']);
        $page->assertSee('<h3>Summary</h3><p>We funded <b>many</b> projects.</p><ul><li>First</li><li>Second &lt;i&gt;x&lt;/i&gt;</li></ul>', false)
            ->assertSee('contenteditable="true"', false)->assertSee(__('reports_page.bold'))->assertSee(__('reports_page.list'));

        // An older text item (paragraphs, bullets) takes the new shape when it is written in; its live numbers stay.
        $template = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        foreach ($template->get('pages') as $tp => $tpage) {
            foreach ($tpage['items'] ?? [] as $tj => $titem) {
                if ($titem['type'] === 'text' && ! empty($titem['numbers'])) {
                    break 2;
                }
            }
        }
        $old = $template->get('pages')[$tp]['items'][$tj];
        $this->assertArrayHasKey('paragraphs', $old);
        $template->assertSee('class="rpb-num"', false);
        $template->call('setBlocks', $tp, $tj, ReportsPage::blocksOf($old))->assertSet('error', null);
        $new = $template->get('pages')[$tp]['items'][$tj];
        $this->assertArrayNotHasKey('paragraphs', $new);
        $this->assertSame(ReportsPage::blocksOf($old), $new['blocks']);
        $this->assertSame($old['numbers'], $new['numbers']);
    }

    public function test_plus_number_puts_a_live_number_in_the_text_with_its_value(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $p = $this->contentPage($page->get('pages'));
        $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'Projects in all:']])
            ->call('addNumber', $p, 0)->assertSet('editing', 0)->assertSet('draftError', null)->assertSee(__('reports_page.numbers_edit_hint'));
        $item = $page->get('pages')[$p]['items'][0];
        $this->assertSame(['n1'], array_column($item['numbers'], 'key'));
        $this->assertSame('Projects in all: {{n:n1}}', $item['blocks'][0]['text']);
        // Shown with its value, counted for the viewer (computed after the page, as the browser asks for it).
        $this->loadFigures($page);
        $page->assertSee('data-key="n1">'.number_format(DB::table('projects')->whereNull('deleted_at')->count()).'</span>', false);
        // Still in the text: it cannot be removed.
        $page->call('removeEntry', 0)->assertSet('draftError', __('reports_page.number_in_use', ['key' => '{{n:n1}}']));
        $page->call('applyEdit')->assertSet('editing', null)->assertSet('dirty', false);
        $this->assertSame('Projects in all: {{n:n1}}', Report::query()->findOrFail($page->get('reportId'))->pages[$p]['items'][0]['blocks'][0]['text']);
    }

    public function test_a_table_is_added_where_the_box_was_opened_and_the_ready_questions_are_understood(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
            $p = $this->contentPage($page->get('pages'));
            $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'Before']]);
            foreach (ReportsPage::SUGGESTIONS as $suggestion) {
                // Between the text and the end, then before the text.
                $page->call('openAsk', $p, 0)->assertSet('askPage', $p)->assertSee(__('reports_page.suggestions.'.$suggestion))
                    ->call('askSuggestion', $suggestion)->assertSet('error', null)->assertSet('askPage', null);
                $this->assertContains($page->get('pages')[$p]['items'][0]['type'], ['table', 'chart'], $locale.' '.$suggestion);
            }
            $items = $page->get('pages')[$p]['items'];
            $this->assertCount(count(ReportsPage::SUGGESTIONS) + 1, $items);
            $this->assertSame('text', $items[count($items) - 1]['type']);
            $page->call('openAsk', $p, 1)->set('question', 'zzzz qqqq')->call('ask')->assertSet('error', __('reports_page.question_not_understood'))
                ->assertSet('askPage', $p)->assertSee(__('reports_page.question_not_understood'));
            $this->assertCount(count(ReportsPage::SUGGESTIONS) + 1, $page->get('pages')[$p]['items']);
        }
    }

    /** @return array<int, string> the text of each page's first writing block, by page index, as the editors show it */
    private function writers(string $html): array
    {
        preg_match_all('~id="rp-w-(\d+)-0"[^>]*><p>([^<]*)</p>~', $html, $found, PREG_SET_ORDER);

        return array_map(fn ($m) => $m[2], array_column($found, null, 1));
    }

    public function test_moving_or_removing_pages_gives_every_editor_its_own_text_again(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $p = $this->contentPage($page->get('pages'));
        $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'First page text']]);
        $page->call('addPage', 'page');
        $q = $page->get('current');
        $page->call('addItem', 'text', $q)->call('setBlocks', $q, 0, [['kind' => 'p', 'text' => 'Second page text']])->call('$refresh');
        $this->assertSame([$p => 'First page text', $q => 'Second page text'], $this->writers($page->html()));

        // Moved: the pages swap and every sheet and editor gets a new key, so no editor keeps another page's text.
        $rev = $page->get('rev');
        $page->call('movePage', $q, -1);
        $this->assertGreaterThan($rev, $page->get('rev'));
        $this->assertSame([$p => 'Second page text', $q => 'First page text'], $this->writers($page->html()));
        $page->assertSee('wire:key="sheet-'.$p.'-page-'.$page->get('rev').'"', false);

        // Removed: the other page's editor is drawn again under the removed one's index.
        $rev = $page->get('rev');
        $page->call('removePage', $p);
        $this->assertGreaterThan($rev, $page->get('rev'));
        $this->assertSame([$p => 'First page text'], $this->writers($page->html()));
        $this->assertSame('First page text', Report::query()->findOrFail($page->get('reportId'))->pages[$p]['items'][0]['blocks'][0]['text']);

        // A block put before another (and a cover put first) also gives new keys.
        foreach ([fn () => $page->call('addItem', 'text', $p, 0), fn () => $page->call('addPage', 'cover')] as $shift) {
            $rev = $page->get('rev');
            $shift();
            $this->assertGreaterThan($rev, $page->get('rev'));
        }
    }

    public function test_a_refused_save_keeps_the_report_open_with_its_changes_and_reason(): void
    {
        app()->setLocale('en');
        $store = app(ReportStore::class);
        $report = $store->create($this->admin, 'Kept open', 'blank', [], ReportTemplates::make('blank', 'en')['pages']);
        $other = $store->create($this->admin, 'Another', 'blank', [], ReportTemplates::make('blank', 'en')['pages']);
        $page = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class);
        Livewire::withQueryParams([]);
        $p = $this->contentPage($page->get('pages'));
        $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'Call 0933 123 456 for details']])
            ->assertSet('dirty', true);
        $reason = (string) $page->get('error');
        $this->assertNotSame('', $reason);

        // Back, another report, the data page or a download: all refused (the text breaks the rules) while the change is not saved; the reason stays.
        $page->call('closeReport')->assertSet('reportId', $report->id)->assertSet('dirty', true)->assertSet('error', $reason)->assertSee($reason);
        $page->call('openReport', $other->id)->assertSet('reportId', $report->id)->assertSet('error', $reason);
        $page->call('chooseFromData')->assertNoRedirect()->assertSet('reportId', $report->id);
        $page->call('download', 'docx')->assertNoRedirect()->assertSet('reportId', $report->id);
        $this->assertSame('Call 0933 123 456 for details', $page->get('pages')[$p]['items'][0]['blocks'][0]['text']);

        // A conflict (saved meanwhile elsewhere) also keeps it open.
        $page->call('removeItem', 0, $p)->assertSet('dirty', false);
        $store->update($this->admin, $report->id, $report->fresh()->lock_version, ['name' => 'Elsewhere']);
        $page->set('name', 'Mine')->assertSet('conflict', true)->call('closeReport')->assertSet('reportId', $report->id)->assertSet('name', 'Mine');
    }

    public function test_text_with_less_than_or_tags_is_kept_as_written_and_shown_escaped(): void
    {
        app()->setLocale('ar');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $p = $this->contentPage($page->get('pages'));
        $blocks = [['kind' => 'p', 'text' => 'الأطفال <5 سنوات'], ['kind' => 'p', 'text' => '<script>alert(1)</script>']];
        $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, $blocks)->assertSet('dirty', false);
        $id = $page->get('reportId');
        $this->assertSame($blocks, Report::query()->findOrFail($id)->pages[$p]['items'][0]['blocks']);
        $again = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $id])->test(ReportsPage::class);
        Livewire::withQueryParams([]);
        $this->assertSame($blocks, $again->get('pages')[$p]['items'][0]['blocks']);
        $again->assertSee('الأطفال &lt;5 سنوات', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)', false);

        // Text the server changes (a control character) is sent back: the editor takes the stored text.
        $rev = $again->get('rev');
        $again->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => "a\u{0007}b"]]);
        $this->assertGreaterThan($rev, $again->get('rev'));
        $this->assertSame('a b', $again->get('pages')[$p]['items'][0]['blocks'][0]['text']);
    }

    public function test_a_new_report_closed_without_any_change_is_not_kept(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $id = $page->get('reportId');
        $this->assertNotNull(Report::query()->find($id));
        $page->call('closeReport')->assertSet('reportId', null);
        $this->assertNull(Report::query()->find($id));

        // Changed once: kept.
        $page->call('startTemplate', 'blank')->set('name', 'Kept report');
        $kept = $page->get('reportId');
        $page->call('closeReport')->assertSee('Kept report');
        $this->assertNotNull(Report::query()->find($kept));

        // Opened from the list (not started here): kept even without a change.
        $page->call('openReport', $kept)->call('closeReport');
        $this->assertNotNull(Report::query()->find($kept));
    }

    /** Two writing pages (first content page and one added after it) with their texts; returns [component, p, q]. */
    private function twoWritingPages(): array
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank');
        $p = $this->contentPage($page->get('pages'));
        $page->call('addItem', 'text', $p)->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'First page text']]);
        $page->call('addPage', 'page');
        $q = $page->get('current');
        $page->call('addItem', 'text', $q)->call('setBlocks', $q, 0, [['kind' => 'p', 'text' => 'Second page text']]);

        return [$page, $p, $q];
    }

    public function test_text_and_a_page_move_sent_together_are_both_kept_and_the_sheets_drawn_again(): void
    {
        [$page, $p, $q] = $this->twoWritingPages();
        $rev = $page->get('rev');
        // One request: the editor's pending text, then the move clicked while it was on its way.
        $page->update(calls: [
            ['method' => 'setBlocks', 'params' => [$p, 0, [['kind' => 'p', 'text' => 'First page edited']], $rev], 'path' => ''],
            ['method' => 'movePage', 'params' => [$q, -1, $rev], 'path' => ''],
        ]);
        $this->assertGreaterThan($rev, $page->get('rev'));
        $this->assertSame([$p => 'Second page text', $q => 'First page edited'], $this->writers($page->html()));
        $page->assertSee('wire:key="sheet-'.$q.'-page-'.$page->get('rev').'"', false)->assertSet('dirty', false);
        $stored = Report::query()->findOrFail($page->get('reportId'))->pages;
        $this->assertSame('Second page text', $stored[$p]['items'][0]['blocks'][0]['text']);
        $this->assertSame('First page edited', $stored[$q]['items'][0]['blocks'][0]['text']);
    }

    public function test_calls_from_an_editor_drawn_before_a_reorder_are_refused_and_current_ones_kept(): void
    {
        [$page, $p, $q] = $this->twoWritingPages();
        $old = $page->get('rev');
        $page->call('movePage', $q, -1, $old);
        $now = $page->get('rev');
        $id = $page->get('reportId');

        // Text from the old editor of page $p (now holding the other page's block): not taken, nothing stored changes.
        $page->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'Typed in the old editor']], $old);
        $this->assertSame('Second page text', $page->get('pages')[$p]['items'][0]['blocks'][0]['text']);
        $this->assertSame('Second page text', Report::query()->findOrFail($id)->pages[$p]['items'][0]['blocks'][0]['text']);
        $this->assertSame([$p => 'Second page text', $q => 'First page text'], $this->writers($page->html()));
        // The same for removing, moving or changing a block, moving or removing a page and "+ number" from the old drawing.
        $page->call('removeItem', 0, $p, $old)->call('moveItem', 0, 1, $p, $old)->call('removePage', $p, $old)->call('movePage', $q, -1, $old)
            ->call('addNumber', $p, 0, $old)->assertSet('editing', null);
        $this->assertCount(1, $page->get('pages')[$p]['items']);
        $this->assertSame('Second page text', Report::query()->findOrFail($id)->pages[$p]['items'][0]['blocks'][0]['text']);
        $this->assertSame('First page text', Report::query()->findOrFail($id)->pages[$q]['items'][0]['blocks'][0]['text']);

        // The current drawing's text is saved.
        $page->call('setBlocks', $p, 0, [['kind' => 'p', 'text' => 'Typed in the new editor']], $now)->assertSet('dirty', false);
        $this->assertSame('Typed in the new editor', Report::query()->findOrFail($id)->pages[$p]['items'][0]['blocks'][0]['text']);
    }

    public function test_titles_text_order_and_new_blocks_compute_no_figure_again(): void
    {
        app()->setLocale('en');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        $last = count($page->get('pages')) - 1;
        $this->assertSame('page', $page->get('pages')[$last - 1]['type']);
        $this->loadFigures($page);
        $this->assertStringContainsString('<svg', $page->html());

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $page->call('movePage', $last, -1, $page->get('rev'))
            ->set('pages.'.$last.'.title', 'A new title')
            ->call('addItem', 'text', $last)
            ->call('addItem', 'section', $last);
        // Figures read the records (projects, people ...) or count them; saving the definition only reads lookup names to check it.
        $this->assertSame([], $this->dataQueries($queries), 'A data query ran for a change that does not touch any figure.');
        $this->assertStringContainsString('<svg', $page->html());
    }

    public function test_the_page_opens_without_computing_and_each_follow_up_computes_one_figure(): void
    {
        app()->setLocale('ar');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        // Started: stored and shown at once, every figure a quiet placeholder.
        $started = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        $this->assertSame([], $this->dataQueries($queries), 'Starting a report computed a figure.');
        $started->assertSee(__('reports_page.figure_calculating'))->assertSee('aria-live="polite"', false);

        // Opened by its link: the same.
        $id = $started->get('reportId');
        $queries = [];
        $page = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $id])->test(ReportsPage::class);
        Livewire::withQueryParams([]);
        $this->assertSame([], $this->dataQueries($queries), 'Opening a report computed a figure.');
        preg_match_all('/data-fig="([a-f0-9]{32})"/', $page->html(), $found);
        $hashes = array_values(array_unique($found[1]));
        $this->assertGreaterThan(1, count($hashes));
        preg_match_all('/wire:key="(w-[^"]+)"/', $page->html(), $writers);
        $this->assertNotSame([], $writers[1]);
        $rev = $page->get('rev');

        // One follow-up: exactly one figure computed and kept, the others still waiting; nothing drawn again.
        $queries = [];
        $page->call('loadFigure', $hashes[0]);
        $answer = $page->effects['returns'][0];
        $this->assertSame(['hash' => $hashes[0], 'status' => 'done'], array_intersect_key($answer, ['hash' => 1, 'status' => 1]));
        $this->assertNotSame([], $this->dataQueries($queries));
        $this->assertSame([$hashes[0]], array_values(array_filter($hashes, fn ($h) => Cache::has(ReportsPage::FIGURE_CACHE.$h))));
        // A figure arriving changes no writer: same rev, same keys.
        $page->assertSet('rev', $rev)->call('$refresh');
        preg_match_all('/wire:key="(w-[^"]+)"/', $page->html(), $after);
        $this->assertSame($writers[1], $after[1]);
        $this->assertStringNotContainsString('data-fig="'.$hashes[0].'"', $page->html());
        // Already kept: shown at once the next time, without computing.
        $queries = [];
        Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $id])->test(ReportsPage::class)->assertDontSee('data-fig="'.$hashes[0].'"', false);
        Livewire::withQueryParams([]);
        $this->assertSame([], $this->dataQueries($queries));
    }

    public function test_a_figure_that_takes_too_long_shows_why_is_not_kept_and_can_be_tried_again(): void
    {
        app()->setLocale('ar');
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        preg_match('/data-fig="([a-f0-9]{32})" data-fig-kind="item"/', $page->html(), $m);
        $hash = $m[1];
        $rev = $page->get('rev');
        // The database stops the statement at the time limit (as MySQL does with MAX_EXECUTION_TIME): here a limit of 1 s, a
        // statement that runs for it and then fails with the driver's timeout (which the computer turns into a note).
        config(['reports.figure_seconds' => 1]);
        $slow = true;
        $waited = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$slow, &$waited) {
            if ($slow && $this->dataQueries([$sql]) !== []) {
                if (! $waited) {
                    $waited = true;
                    usleep(1_050_000);
                }
                $pdo = new \PDOException('SQLSTATE[HY000]: General error: 3024 Query execution was interrupted, maximum statement execution time exceeded');
                $pdo->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];
                throw new QueryException('mysql', $sql, [], $pdo);
            }
        });
        $page->call('loadFigure', $hash);
        $this->assertSame('failed', $page->effects['returns'][0]['status']);
        $this->assertFalse(Cache::has(ReportsPage::FIGURE_CACHE.$hash));
        $page->assertSee(__('reports_page.figure_slow'))->assertSee(__('reports_page.figure_retry'))
            ->assertDontSee('data-fig="'.$hash.'"', false)->assertSet('rev', $rev);
        // Not asked for again by itself.
        $page->call('loadFigure', $hash);
        $this->assertSame('gone', $page->effects['returns'][0]['status']);

        // "Try again" once the data answers in time: it waits again, then comes and is kept.
        $slow = false;
        $page->call('retryFigure', $hash)->assertSee('data-fig="'.$hash.'"', false)->assertDontSee(__('reports_page.figure_slow'));
        $page->call('loadFigure', $hash);
        $this->assertSame('done', $page->effects['returns'][0]['status']);
        $this->assertTrue(Cache::has(ReportsPage::FIGURE_CACHE.$hash));
    }
}
