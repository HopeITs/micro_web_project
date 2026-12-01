<?php

namespace Tests\Feature;

use App\Livewire\ReportsPage;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Saved\ReportStore;
use App\Support\DataHub;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
}
