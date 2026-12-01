<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Saved\ReportStore;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Saved reports of the Reports page (X6.3 R4a; schema v1.9 `reports`): saving, sharing, copying and the rules approved with the table. */
class SavedReportScenarioTest extends TestCase
{
    use RefreshDatabase;

    private ReportStore $store;

    private WebAccount $owner;

    /** Reads the Data page in one city only. */
    private WebAccount $other;

    private WebAccount $refused;

    private int $first;

    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $this->store = app(ReportStore::class);
        [$this->first, $this->second] = DB::table('cities')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->owner = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $this->other = $this->account('report.other');
        app(AccessRoles::class)->assign($this->other, $this->second, 'communication', 'test:reports');
        $this->refused = $this->account('report.refused');
    }

    private function account(string $username): WebAccount
    {
        return app(AccountProvisioner::class)->createPlain($username, null, Hash::make(bin2hex(random_bytes(8))), 'test:reports');
    }

    private function params(): array
    {
        return ['cities' => [$this->first, $this->second], 'year_from' => 2019, 'year_to' => 2025];
    }

    /** One page of every kind and item. */
    private function pages(): array
    {
        $state = (int) DB::table('project_states')->orderBy('id')->value('id');
        $count = ['source' => 'projects', 'measures' => [['type' => 'count']]];

        return [
            ['type' => 'cover', 'title' => 'التقرير الإحصائي', 'subtitle' => '2019 - 2025'],
            ['type' => 'contents'],
            ['type' => 'page', 'title' => 'المشاريع', 'items' => [
                ['type' => 'section', 'title' => 'نظرة عامة'],
                ['type' => 'text', 'paragraphs' => ['عدد المشاريع {{n:all}} بمبلغ 15,000,000,000'], 'bullets' => ['الممولة {{n:funded}}'], 'numbers' => [
                    ['key' => 'all', 'data' => $count],
                    ['key' => 'funded', 'data' => $count + ['filters' => [['field' => 'state', 'op' => 'in', 'values' => [$state]]]]],
                ]],
                ['type' => 'cards', 'cards' => [['label' => 'المشاريع', 'data' => $count]]],
                ['type' => 'table', 'title' => 'حسب السنة', 'total' => true, 'data' => [
                    'source' => 'projects', 'rows' => ['field' => 'request_date', 'grain' => 'year'], 'columns' => ['field' => 'sex'],
                    'measures' => [
                        ['type' => 'count', 'label' => 'المتقدمون'],
                        ['type' => 'count', 'label' => 'الممولون', 'filters' => [['field' => 'state', 'op' => 'in', 'values' => [$state]]]],
                        ['type' => 'count', 'percent' => 'row'],
                    ],
                    'filters' => [['field' => 'stage', 'op' => 'in', 'values' => ['full']]],
                ]],
                ['type' => 'chart', 'chart' => 'hbar', 'data' => [
                    'source' => 'projects', 'rows' => ['field' => 'state', 'groups' => [['label' => 'قيد العمل', 'values' => [$state]]]], 'measures' => [['type' => 'count']],
                ]],
                ['type' => 'chart', 'chart' => 'pie', 'data' => [
                    'source' => 'family_members', 'rows' => ['field' => 'age', 'bands' => [['label' => 'أطفال', 'to' => 18], ['label' => 'بالغون', 'from' => 18]]], 'measures' => [['type' => 'count']],
                ]],
                ['type' => 'note', 'text' => 'الأرقام حسب صلاحيات من يعرض التقرير.'],
            ]],
        ];
    }

    private function make(string $name = 'تقريري', ?WebAccount $account = null): Report
    {
        return $this->store->create($account ?? $this->owner, $name, 'statistical', $this->params(), $this->pages());
    }

    private function refusedWith(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$status}.");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function invalid(string $field, callable $call): string
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $this->assertSame([$field], array_keys($e->errors()));

            return $e->errors()[$field][0];
        }
        $this->fail("Expected a refusal on {$field}.");
    }

    private function events(string $type): int
    {
        return DB::table('account_audit_events')->where('event_type', $type)->count();
    }

    public function test_the_owner_creates_lists_opens_updates_shares_and_deletes(): void
    {
        $report = $this->make('  التقرير   السنوي ');
        $this->assertSame('التقرير السنوي', $report->name);
        $report = $report->fresh();
        $this->assertSame([$this->owner->id, 'statistical', false, 1], [$report->account_id, $report->template_key, $report->is_shared, $report->lock_version]);
        $this->assertEquals($this->pages(), $report->pages);

        $list = $this->store->list($this->owner);
        $this->assertSame([[$report->id], []], [$list['own']->modelKeys(), $list['shared']->modelKeys()]);

        $opened = $this->store->open($this->owner, $report->id);
        $this->assertSame([true, 0, false], [$opened->own, $opened->citiesDropped, $opened->outOfScope]);
        $this->assertEquals($this->params(), $opened->params);

        $pages = $this->pages();
        $pages[0]['title'] = 'عنوان جديد';
        $saved = $this->store->update($this->owner, $report->id, 1, ['name' => 'اسم جديد', 'pages' => $pages, 'params' => $this->params()]);
        $this->assertSame([2, 'اسم جديد', 'عنوان جديد'], [$saved->lock_version, $saved->name, $saved->fresh()->pages[0]['title']]);
        $details = json_decode(DB::table('account_audit_events')->where('event_type', 'reports.updated')->value('details'), true);
        $this->assertSame([['field' => 'report.name', 'hidden' => true], ['field' => 'report.pages', 'hidden' => true]], $details);

        // Nothing changed: no new version, nothing audited.
        $this->assertSame(2, $this->store->update($this->owner, $report->id, 2, ['name' => 'اسم جديد', 'pages' => $pages])->lock_version);
        $this->assertSame(1, $this->events('reports.updated'));

        $this->assertTrue($this->store->share($this->owner, $report->id)->is_shared);
        $this->store->share($this->owner, $report->id);
        $this->assertFalse($this->store->unshare($this->owner, $report->id)->is_shared);
        $this->assertSame([1, 1], [$this->events('reports.shared'), $this->events('reports.unshared')]);
        $this->assertSame(2, $report->fresh()->lock_version, 'Sharing does not make an open editor stale.');

        $this->store->recordDownload($this->owner, $report->id, 'pptx');
        $this->store->recordDownload($this->owner, null, 'pdf');
        $this->invalid('format', fn () => $this->store->recordDownload($this->owner, $report->id, 'exe'));
        $this->assertDatabaseHas('account_audit_events', ['actor_account_id' => $this->owner->id, 'event_type' => 'reports.downloaded', 'decision_locator' => 'report:'.$report->id.'/format:pptx']);
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.downloaded', 'decision_locator' => 'report:unsaved/format:pdf']);

        $this->store->delete($this->owner, $report->id);
        $this->assertSame(0, Report::count());
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.created', 'decision_locator' => 'report:'.$report->id]);
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.deleted', 'decision_locator' => 'report:'.$report->id]);

        // No report text in the audit log.
        $log = json_encode(DB::table('account_audit_events')->where('event_type', 'like', 'reports.%')->get(), JSON_UNESCAPED_UNICODE);
        foreach (['اسم جديد', 'عنوان جديد', 'السنوي', 'نظرة عامة'] as $text) {
            $this->assertStringNotContainsString($text, $log);
        }
    }

    public function test_a_stale_save_is_refused_and_keeps_the_newer_one(): void
    {
        $report = $this->make();
        $this->store->update($this->owner, $report->id, 1, ['name' => 'الأحدث']);

        $message = $this->invalid('lock_version', fn () => $this->store->update($this->owner, $report->id, 1, ['name' => 'الأقدم']));
        $this->assertSame(__('report_saved.errors.stale'), $message);
        $this->assertSame(['الأحدث', 2], [$report->fresh()->name, $report->fresh()->lock_version]);
        $this->assertSame(1, $this->events('reports.updated'));
    }

    public function test_another_allowed_account_reads_and_copies_a_shared_report_only(): void
    {
        $report = $this->make();

        // Private: it does not exist for the others.
        $this->assertSame([], $this->store->list($this->other)['shared']->modelKeys());
        foreach (['open', 'copy', 'delete', 'share'] as $method) {
            $this->refusedWith(404, fn () => $this->store->{$method}($this->other, $report->id));
        }
        $this->refusedWith(404, fn () => $this->store->recordDownload($this->other, $report->id, 'pdf'));

        $this->store->share($this->owner, $report->id);
        $shared = $this->store->list($this->other)['shared'];
        $this->assertSame([[$report->id], $this->owner->username], [$shared->modelKeys(), $shared->first()->account->username]);

        // Their own cities only.
        $opened = $this->store->open($this->other, $report->id);
        $this->assertSame([false, [$this->second], 1, false], [$opened->own, $opened->params['cities'], $opened->citiesDropped, $opened->outOfScope]);
        $this->store->recordDownload($this->other, $report->id, 'docx');

        // Read only.
        $this->refusedWith(403, fn () => $this->store->update($this->other, $report->id, 1, ['name' => 'لي']));
        $this->refusedWith(403, fn () => $this->store->delete($this->other, $report->id));
        $this->refusedWith(403, fn () => $this->store->unshare($this->other, $report->id));
        $this->assertSame(['تقريري', true, 1], [$report->fresh()->name, $report->fresh()->is_shared, $report->fresh()->lock_version]);
        $this->assertSame(3, DB::table('account_audit_events')->where('actor_account_id', $this->other->id)->where('event_type', 'access.denied')->count());

        $copy = $this->store->copy($this->other, $report->id)->fresh();
        $this->assertSame([$this->other->id, 'تقريري', false, 1, [$this->second]], [$copy->account_id, $copy->name, $copy->is_shared, $copy->lock_version, $copy->params['cities']]);
        $this->assertEquals($report->fresh()->pages, $copy->pages);
        $this->assertSame('تقريري (نسخة)', $this->store->copy($this->other, $report->id)->name);
        $this->assertSame('تقريري (نسخة 2)', $this->store->copy($this->other, $report->id)->name);
        $this->invalid('name', fn () => $this->store->copy($this->other, $report->id, 'تقريري'));
        $this->invalid('name', fn () => $this->store->copy($this->other, $report->id, '0933123456'));
        $this->assertDatabaseHas('account_audit_events', ['actor_account_id' => $this->other->id, 'event_type' => 'reports.copied', 'decision_locator' => 'report:'.$copy->id.'/from:'.$report->id]);

        // The copy is theirs to change; the source stays.
        $this->store->update($this->other, $copy->id, 1, ['name' => 'نسختي']);
        $this->store->delete($this->other, $copy->id);
        $this->assertNotNull($report->fresh());

        // A report naming only cities the viewer cannot see is out of scope, never widened silently.
        $this->store->update($this->owner, $report->id, 1, ['params' => ['cities' => [$this->first]]]);
        $opened = $this->store->open($this->other, $report->id);
        $this->assertSame([[], 1, true], [$opened->params['cities'], $opened->citiesDropped, $opened->outOfScope]);

        $this->store->unshare($this->owner, $report->id);
        $this->refusedWith(404, fn () => $this->store->open($this->other, $report->id));
    }

    public function test_an_account_without_the_data_page_is_refused_everything(): void
    {
        $report = $this->make();
        $this->store->share($this->owner, $report->id);

        $this->assertFalse($this->store->allowed($this->refused));
        $calls = [
            fn () => $this->store->list($this->refused),
            fn () => $this->store->open($this->refused, $report->id),
            fn () => $this->store->create($this->refused, 'تقرير', null, [], $this->pages()),
            fn () => $this->store->update($this->refused, $report->id, 1, ['name' => 'x']),
            fn () => $this->store->delete($this->refused, $report->id),
            fn () => $this->store->share($this->refused, $report->id),
            fn () => $this->store->unshare($this->refused, $report->id),
            fn () => $this->store->copy($this->refused, $report->id),
            fn () => $this->store->recordDownload($this->refused, $report->id, 'pdf'),
        ];
        foreach ($calls as $call) {
            $this->refusedWith(403, $call);
        }
        $this->assertSame(1, Report::count());
        $this->assertSame(count($calls), DB::table('account_audit_events')->where('actor_account_id', $this->refused->id)->where('event_type', 'access.denied')->count());

        // A disabled owner is refused too.
        DB::table('web_accounts')->where('id', $this->owner->id)->update(['disabled_at' => now()]);
        $this->refusedWith(403, fn () => $this->store->open($this->owner, $report->id));
    }

    public function test_parameters_hold_only_visible_cities_and_a_year_range(): void
    {
        $create = fn (array $params) => $this->store->create($this->other, 'تقرير', null, $params, [['type' => 'contents']]);

        foreach ([
            ['cities' => [$this->first]], ['cities' => [999999]], ['cities' => 'all'], ['cities' => [[1]]],
            ['year_from' => 2025, 'year_to' => 2020], ['year_from' => 'abc'], ['year_to' => 99999], ['search' => 'محمد'],
        ] as $params) {
            $this->invalid('params', fn () => $create($params));
        }
        $this->assertSame(0, Report::count());

        $report = $create(['cities' => [(string) $this->second, $this->second], 'year_from' => '2020', 'year_to' => '']);
        $this->assertSame(['cities' => [$this->second], 'year_from' => 2020, 'year_to' => null], $report->params);
        $this->assertSame(['cities' => [], 'year_from' => null, 'year_to' => null], $this->store->create($this->other, 'آخر', null, [], [['type' => 'contents']])->params);
    }

    public function test_names_are_checked(): void
    {
        $report = $this->make();
        $this->make('ثان');
        foreach (['', '   ', str_repeat('م', 161), 'تقرير 01010123456', 'تقرير ٠٩٣٣ ١٢٣ ٤٥٦', 'تقريري'] as $name) {
            $this->invalid('name', fn () => $this->make($name));
        }
        $this->invalid('name', fn () => $this->store->update($this->owner, $report->id, 1, ['name' => 'ثان']));
        $this->invalid('name', fn () => $this->store->update($this->owner, $report->id, 1, ['name' => 'هاتف 0933-123-456']));
        $this->invalid('template_key', fn () => $this->store->create($this->owner, 'قالب', 'Bad Key', [], [['type' => 'contents']]));
        $this->assertSame(2, Report::count());

        // Figures are not numbers of people; another account may use the same name.
        $this->make('منح 2019 - 2025 بمبلغ 15,000,000,000');
        $this->store->create($this->other, 'تقريري', null, [], $this->pages());
        $this->assertSame(4, Report::count());
    }

    public function test_a_number_anywhere_in_the_authors_text_refuses_the_save(): void
    {
        $report = $this->make();
        $places = [
            [0, 'title'], [0, 'subtitle'], [2, 'title'], [2, 'items', 0, 'title'], [2, 'items', 1, 'paragraphs', 0], [2, 'items', 1, 'bullets', 0],
            [2, 'items', 2, 'cards', 0, 'label'], [2, 'items', 3, 'title'], [2, 'items', 3, 'data', 'measures', 0, 'label'],
            [2, 'items', 4, 'data', 'rows', 'groups', 0, 'label'], [2, 'items', 5, 'data', 'rows', 'bands', 0, 'label'], [2, 'items', 6, 'text'],
        ];
        foreach ($places as $place) {
            $pages = $this->pages();
            data_set($pages, implode('.', $place), 'اتصل ٠٩٣٣-١٢٣-٤٥٦');
            $message = $this->invalid('pages', fn () => $this->store->update($this->owner, $report->id, 1, ['pages' => $pages]));
            $this->assertSame(__('report_saved.errors.contact_in_page', ['page' => $place[0] + 1]), $message, implode('.', $place));
        }
        $this->assertEquals($this->pages(), $report->fresh()->pages);
    }

    #[DataProvider('badPages')]
    public function test_pages_outside_the_definition_whitelist_are_refused(string $path, mixed $value): void
    {
        $pages = $this->pages();
        data_set($pages, $path, $value);

        $this->invalid('pages', fn () => $this->store->create($this->owner, 'تقرير', null, [], $pages));
        $this->assertSame(0, Report::count());
    }

    public static function badPages(): array
    {
        return [
            'unknown page type' => ['0.type', 'slide'],
            'unknown page key' => ['0.html', '<b>x</b>'],
            'contents with items' => ['1.items', []],
            'unknown item type' => ['2.items.0.type', 'image'],
            'computed card value' => ['2.items.2.cards.0.value', 120],
            'stored table rows' => ['2.items.3.rows', [['a', 1]]],
            'records inside data' => ['2.items.3.data.records', [['name' => 'x']]],
            'stored chart series' => ['2.items.4.series', [1, 2]],
            'unknown chart' => ['2.items.4.chart', 'radar'],
            'unknown source' => ['2.items.3.data.source', 'web_accounts'],
            'unknown field' => ['2.items.3.data.rows.field', 'password_hash'],
            'sensitive field' => ['2.items.3.data.rows.field', 'national_number'],
            'field that cannot be grouped' => ['2.items.3.data.columns', ['field' => 'requested_amount']],
            'same field twice' => ['2.items.3.data.columns', ['field' => 'request_date']],
            'grain on a list' => ['2.items.3.data.columns.grain', 'year'],
            'unknown measure' => ['2.items.3.data.measures.0.type', 'median'],
            'sum without a field' => ['2.items.3.data.measures.0.type', 'sum'],
            'percent of nothing known' => ['2.items.3.data.measures.2.percent', 'city'],
            'unknown measure key' => ['2.items.3.data.measures.0.key', 'Bad Key'],
            'too many measures' => ['2.items.3.data.measures', array_fill(0, 9, ['type' => 'count'])],
            'text filter' => ['2.items.3.data.filters.0', ['field' => 'name', 'op' => 'contains', 'values' => ['محمد']]],
            'sensitive filter' => ['2.items.3.data.filters.0', ['field' => 'national_number', 'op' => 'in', 'values' => ['1']]],
            'city filter' => ['2.items.3.data.filters.0', ['field' => 'city', 'op' => 'in', 'values' => [1]]],
            'unknown option' => ['2.items.3.data.filters.0.values', ['someone']],
            'unknown group value' => ['2.items.4.data.rows.groups.0.values', [999999]],
            'bands on a list' => ['2.items.4.data.rows', ['field' => 'state', 'bands' => [['label' => 'أ', 'from' => 1]]]],
            'band upside down' => ['2.items.5.data.rows.bands.0', ['label' => 'أ', 'from' => 5, 'to' => 1]],
            'card on a measure it lacks' => ['2.items.2.cards.0.measure', 'nope'],
            'card on a row without rows' => ['2.items.2.cards.0.row', 'full'],
            'label of no row' => ['2.items.2.cards.0.show', 'label'],
            'sensitive measure filter' => ['2.items.3.data.measures.1.filters.0', ['field' => 'national_number', 'op' => 'not_empty']],
            'city in a measure' => ['2.items.3.data.measures.1.filters.0', ['field' => 'city', 'op' => 'in', 'values' => [1]]],
            'rows as a bare string' => ['2.items.3.data.rows', 'state'],
            'number without a definition' => ['2.items.1.paragraphs.0', 'العدد {{n:missing}}'],
            'empty title' => ['2.title', ' '],
            'long title' => ['2.title', str_repeat('م', 201)],
            'long text' => ['2.items.6.text', str_repeat('م', 2001)],
            'too many items' => ['2.items', array_fill(0, 21, ['type' => 'section', 'title' => 'x'])],
            'title not text' => ['0.title', ['x']],
            'page not an object' => ['1', 'contents'],
        ];
    }

    public function test_the_number_of_pages_and_the_size_are_bounded(): void
    {
        $this->invalid('pages', fn () => $this->store->create($this->owner, 'فارغ', null, [], []));
        $this->invalid('pages', fn () => $this->store->create($this->owner, 'كثير', null, [], array_fill(0, 61, ['type' => 'contents'])));
        $page = ['type' => 'page', 'title' => 'x', 'items' => array_fill(0, 20, ['type' => 'note', 'text' => str_repeat('م', 2000)])];
        $message = $this->invalid('pages', fn () => $this->store->create($this->owner, 'ضخم', null, [], array_fill(0, 5, $page)));
        $this->assertSame(__('report_saved.errors.too_large'), $message);
    }

    public function test_the_database_keeps_one_name_per_account(): void
    {
        $row = $this->make()->getAttributes();
        unset($row['id']);

        $this->expectException(QueryException::class);
        DB::table('reports')->insert($row);
    }
}
