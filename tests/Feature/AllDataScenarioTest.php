<?php

namespace Tests\Feature;

use App\Livewire\AllData;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\People\Households;
use App\Services\Reports\AllDataExport;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\QuerySpec;
use App\Support\SharedFilters;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

/**
 * X5.6 "All data": a source of the search page that takes any mix of the sources, or all of them, with each group's columns, narrows
 * them with shared filters, previews them in pages and gives ONE file (a sheet per group and a definitions sheet, or zipped CSV)
 * prepared in steps. Cities and export rights are held per group; every group of a download is audited before the first byte.
 */
class AllDataScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);
        // what the request middleware does
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(app(AccountAccess::class)->cities($account)->pluck('id'));

        return $account;
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function exporter(int $chunk = 500, ?int $sheetRows = null): AllDataExport
    {
        $exporter = app(AllDataExport::class);
        $exporter->chunk = $chunk;
        $sheetRows !== null && $exporter->sheetRows = $sheetRows;

        return $exporter;
    }

    /** Steps (one unit of work each) until the file is ready. @return int the steps taken */
    private function finish(AllDataExport $exporter, WebAccount $account, string $token): int
    {
        for ($steps = 1; $steps <= 5000; $steps++) {
            if ($exporter->step($account, $token, 0)['status'] === 'ready') {
                return $steps;
            }
        }
        $this->fail('the file never became ready');
    }

    private function fetch(string $token, string $suffix): string
    {
        $response = $this->get(route('data.all', ['locale' => app()->getLocale(), 'token' => $token]))->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString($suffix, (string) $response->headers->get('Content-Disposition'));
        $path = tempnam(sys_get_temp_dir(), 'all').$suffix;
        file_put_contents($path, $response->streamedContent());
        $this->beforeApplicationDestroyed(fn () => File::delete($path));

        return $path;
    }

    /** @return array<string, list<list<mixed>>> sheet name => rows */
    private function workbook(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $out = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $out[$sheet->getName()] = [];
            foreach ($sheet->getRowIterator() as $row) {
                $out[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();

        return $out;
    }

    /** @return list<array<int, string>> */
    private function csv(string $body): array
    {
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $body));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    public function test_all_data_is_a_source_of_the_search_page_in_both_languages(): void
    {
        $this->as('administrator');
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->get(route('explore.index', ['locale' => $locale]))->assertOk()->assertSee('?ds=all', false)->assertSee(__('data.all.title'));
            $this->get(route('explore.index', ['locale' => $locale, 'ds' => 'all']))->assertOk()->assertSeeLivewire(AllData::class)
                ->assertSee(__('data.all.groups_title'))->assertSee(__('data.all.filters_title'))->assertSee('?ds=projects', false)
                ->assertDontSee('data.all.', false);
        }
        $page = Livewire::test(AllData::class);
        $this->assertSame(['projects'], $page->viewData('selected'));
        // Every source the account reads is offered, and "choose all" takes them all (but the search types a main source covers).
        $keys = array_values(array_filter(array_keys(DatasetRegistry::readableBy(auth()->user())), DatasetRegistry::listed(...)));
        $this->assertNotContains('search_applications', $keys);
        $page->call('selectAllGroups');
        $this->assertSame($keys, $page->viewData('selected'));
        $this->assertCount(count($keys), $page->get('counts'));
        foreach ($keys as $key) {
            // every group previews
            $page->call('showGroup', $key)->assertOk();
            $this->assertSame($page->get('counts')[$key], $page->viewData('rowsPage')->total(), $key);
        }
        $page->call('selectNoGroups')->assertSee(__('data.all.empty_choice'));
    }

    public function test_the_shared_filters_narrow_the_projects_and_everything_that_belongs_to_them(): void
    {
        $this->as('administrator');
        $state = (int) DB::table('project_state_history as h')->join('loans as l', 'l.project_id', '=', 'h.project_id')
            ->join('projects as p', 'p.id', '=', 'h.project_id')->whereNull('p.deleted_at')->whereNull('l.deleted_at')
            ->whereNull('h.deleted_at')->where('h.is_current', true)->value('h.project_state_id');
        $this->assertGreaterThan(0, $state);
        $projects = DB::table('project_state_history as h')->join('projects as p', 'p.id', '=', 'h.project_id')->whereNull('p.deleted_at')
            ->whereNull('h.deleted_at')->where('h.is_current', true)->where('h.project_state_id', $state)->distinct()->pluck('p.id');
        $this->assertGreaterThan(0, $projects->count());
        $this->assertLessThan(DB::table('projects')->whereNull('deleted_at')->count(), $projects->count());

        $page = Livewire::test(AllData::class)->call('selectAllGroups');
        $before = $page->get('counts');
        $page->call('toggleFilter', 'state', (string) $state);
        $after = $page->get('counts');

        $this->assertSame($projects->count(), $after['projects']);
        $instalments = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->whereNull('i.deleted_at')
            ->whereNull('l.deleted_at')->whereIn('l.project_id', $projects)->count();
        $this->assertSame($instalments, $after['installments']);
        $loans = DB::table('loans')->whereNull('deleted_at')->whereIn('project_id', $projects)->count();
        $this->assertSame($loans, $after['search_loans']);
        // People: the beneficiaries of those projects and the members of the households they head.
        $applicants = DB::table('project_applicants')->whereNull('deleted_at')->whereIn('project_id', $projects)->pluck('person_id');
        $households = DB::table('family_members as m')->whereNull('m.deleted_at')
            ->whereIn(DB::raw(Households::keySql('m')), $applicants->all())->get(['m.id', 'm.person_id']);
        $people = DB::table('people')->whereNull('deleted_at')->whereIn('id', $applicants->merge($households->pluck('person_id'))->unique()->all())->count();
        $this->assertSame($people, $after['people']);
        $this->assertLessThan($before['people'], $after['people']);
        $this->assertGreaterThan(0, $after['family_members']);
        $this->assertLessThan($before['family_members'], $after['family_members']);
        // A meeting belongs to no project: the filter leaves it, and the page says so.
        $this->assertSame($before['search_meetings'], $after['search_meetings']);
        $this->assertContains(DatasetRegistry::find('search_meetings')->label(), $page->viewData('cityOnly'));
        foreach ($after as $key => $count) {
            $this->assertLessThanOrEqual($before[$key], $count, $key);
        }

        // The city narrows every group, meetings included.
        $damascus = $this->city('DAM');
        $page->call('clearFilters')->call('toggleFilter', 'city', (string) $damascus);
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->where('city_id', $damascus)->count(), $page->get('counts')['projects']);
        $this->assertSame(DB::table('profession_meetings')->whereNull('deleted_at')->where('city_id', $damascus)->count(), $page->get('counts')['search_meetings']);
        $this->assertSame([], $page->viewData('cityOnly'));
    }

    public function test_request_and_funding_years_filter_as_a_range_and_unknown_values_are_dropped(): void
    {
        $this->as('administrator');
        $loan = DB::table('loans')->whereNull('deleted_at')->whereNotNull('taken_on')->orderBy('taken_on')->first(['taken_on']);
        $this->assertNotNull($loan);
        $year = (int) substr($loan->taken_on, 0, 4);
        $first = DB::table('loans')->whereNull('deleted_at')->selectRaw('MIN(id) as id')->groupBy('project_id')->pluck('id');
        $expected = DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->whereNull('p.deleted_at')
            ->whereIn('l.id', $first)->whereBetween('l.taken_on', [$year.'-01-01', $year.'-12-31 23:59:59'])->count();

        $page = Livewire::test(AllData::class)->set('filters.fund_from', (string) $year)->set('filters.fund_to', (string) $year);
        $this->assertSame($expected, $page->get('counts')['projects']);
        $this->assertGreaterThan(0, $expected);

        // The same rule on the projects source itself (a computed date field).
        $projects = new ProjectsDataset;
        $spec = new QuerySpec([['field' => 'fund_date', 'op' => 'between', 'values' => [$year.'-01-01', $year.'-12-31']]]);
        $this->assertSame($expected, $spec->apply($projects->query(), $projects)->toBase()->count());

        $requested = DB::table('projects')->whereNull('deleted_at')->whereYear('request_date', '>=', $year)->count();
        $page = Livewire::test(AllData::class)->set('filters.request_from', (string) $year);
        $this->assertSame($requested, $page->get('counts')['projects']);

        $this->assertSame(['request_from' => 2020, 'request_to' => 2024], SharedFilters::clean([
            'request_from' => '2024', 'request_to' => '2020', 'fund_from' => 'x', 'fund_to' => '1500', 'state' => ['999999'], 'donor' => 'x', 'made_up' => ['1'],
        ]));
    }

    public function test_choosing_every_group_gives_one_workbook_with_a_sheet_per_group_matching_the_preview(): void
    {
        $account = $this->as('administrator');
        $page = Livewire::test(AllData::class)->call('selectAllGroups');
        $counts = $page->get('counts');
        $keys = $page->viewData('selected');
        $exporter = $this->exporter(7);
        $token = $exporter->start($account, array_fill_keys($keys, []), [], 'xlsx');
        $this->assertGreaterThan(count($keys), $this->finish($exporter, $account, $token), 'prepared over many steps');
        $this->assertSame(['file', 'state.json'], collect(Storage::disk('local')->allFiles('all-data/'.$token))->map(fn ($f) => basename($f))->sort()->values()->all(), 'no part is left');

        $sheets = $this->workbook($this->fetch($token, '.xlsx'));
        $this->assertCount(count($keys) + 1, $sheets);
        $names = array_keys($sheets);
        $this->assertSame(__('data.definitions_sheet'), end($names));
        foreach ($keys as $i => $key) {
            $dataset = DatasetRegistry::find($key);
            $rows = $sheets[$names[$i]];
            $this->assertSame(array_values(array_map(fn ($f) => $f->label(), $dataset->columns())), $rows[0], $key);
            $this->assertCount($counts[$key] + 1, $rows, $key);
        }
        // The same rows, in the same order, as the projects source's own whole file.
        $own = $this->csv($this->post(route('data.download', ['locale' => 'ar', 'extract' => 'projects']), ['format' => 'csv'])->streamedContent());
        $mine = $sheets[$names[array_search('projects', $keys, true)]];
        $this->assertSame($own, array_map(fn ($row) => array_map(fn ($v) => (string) $v, array_pad($row, count($own[0]), '')), $mine));
        // Definitions: every group is described.
        $terms = array_column($sheets[__('data.definitions_sheet')], 0);
        foreach ($keys as $i => $key) {
            $this->assertContains($names[$i], $terms);
        }
        // One audit event per group, before the file left; the file is gone and cannot be taken twice.
        $this->assertSame(count($keys), DB::table('account_audit_events')->where('decision_locator', 'like', 'alldata:%')->count());
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'projects.exported')->where('decision_locator', 'like', 'alldata:projects/%rows:'.$counts['projects'].'/%')->count());
        Storage::disk('local')->assertMissing('all-data/'.$token.'/state.json');
        $this->get(route('data.all', ['locale' => 'ar', 'token' => $token]))->assertNotFound();
    }

    public function test_the_page_prepares_the_chosen_columns_and_filters_as_zipped_csv(): void
    {
        $account = $this->as('administrator');
        $damascus = $this->city('DAM');
        $page = Livewire::test(AllData::class)->call('toggleGroup', 'people')->call('toggleFilter', 'city', (string) $damascus)
            ->call('mainColumns', 'people')->call('toggleColumn', 'projects', 'beneficiary');
        $counts = $page->get('counts');
        $page->call('prepare', 'csv');
        $token = $page->get('token');
        $this->assertNotNull($token);
        $page->assertSeeHtml('wire:poll.keep-alive.1s="step"');
        for ($i = 0; $i < 50 && $page->get('progress')['status'] !== 'ready'; $i++) {
            $page->call('step');
        }
        $page->assertSee(__('data.all.download'));
        $page->call('download');
        $this->assertStringContainsString($token, json_encode($page->effects['xjs']));
        $page->assertSee(__('data.all.taken'))->assertDontSeeHtml('wire:click="download"');
        $this->assertNull($page->get('token'));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->fetch($token, '.zip')));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        $this->assertSame(['00-definitions.csv', '01-projects.csv', '02-people.csv'], $names);
        $projects = $this->csv($zip->getFromName('01-projects.csv'));
        $this->assertCount($counts['projects'] + 1, $projects);
        $dataset = DatasetRegistry::find('projects');
        $this->assertCount(count($dataset->columns()) - 1, $projects[0]);
        $this->assertNotContains($dataset->field('beneficiary')->label(), $projects[0]);
        $people = $this->csv($zip->getFromName('02-people.csv'));
        $this->assertCount($counts['people'] + 1, $people);
        $this->assertCount(count(DatasetRegistry::find('people')->defaultColumns()), $people[0]);
        $definitions = $zip->getFromName('00-definitions.csv');
        $this->assertStringContainsString(DB::table('cities')->where('id', $damascus)->value('name_ar'), $definitions);
        $this->assertStringContainsString(__('data.all.filter.city'), $definitions);
        $zip->close();

        // A change of the choice throws a prepared file away.
        $page->call('prepare', 'xlsx');
        $token = $page->get('token');
        $page->call('toggleGroup', 'people');
        $this->assertNull($page->get('token'));
        Storage::disk('local')->assertMissing('all-data/'.$token.'/state.json');
    }

    public function test_a_long_group_continues_on_further_sheets_and_a_broken_step_repeats_without_doubling(): void
    {
        $account = $this->as('administrator');
        $total = DB::table('projects')->whereNull('deleted_at')->count();
        $exporter = $this->exporter(5, 8);
        $token = $exporter->start($account, ['projects' => ['number', 'name']], [], 'xlsx');
        $exporter->step($account, $token, 0); // lists the records
        $exporter->step($account, $token, 0); // the first rows
        // A step that died half-way left bytes the saved state does not know about.
        $part = Storage::disk('local')->path('all-data/'.$token.'/g0-0.part');
        file_put_contents($part, '<row><c t="inlineStr"><is><t>half', FILE_APPEND);
        $this->finish($exporter, $account, $token);

        $sheets = $this->workbook($this->fetch($token, '.xlsx'));
        $names = array_keys($sheets);
        $this->assertCount((int) ceil($total / 8) + 1, $sheets);
        $label = DatasetRegistry::find('projects')->label();
        $this->assertSame([$label, $label.' 2'], array_slice($names, 0, 2));
        $numbers = [];
        foreach (array_slice($names, 0, -1) as $name) {
            $this->assertSame($sheets[$label][0], $sheets[$name][0], 'every sheet has the headings');
            $this->assertLessThanOrEqual(9, count($sheets[$name]));
            foreach (array_slice($sheets[$name], 1) as $row) {
                $numbers[] = $row[0].'|'.$row[1];
            }
        }
        $this->assertCount($total, $numbers);
        $this->assertCount($total, array_unique($numbers));
    }

    public function test_text_stays_text_in_both_files(): void
    {
        $account = $this->as('administrator');
        $project = (int) DB::table('projects')->whereNull('deleted_at')->value('id');
        DB::table('projects')->where('id', $project)->update(['name' => "=1+1 <b>&\"x\"\x01"]);
        foreach (['xlsx', 'csv'] as $format) {
            $exporter = $this->exporter();
            $token = $exporter->start($account, ['projects' => ['name']], [], $format);
            $this->finish($exporter, $account, $token);
            $path = $this->fetch($token, $format === 'csv' ? '.zip' : '.xlsx');
            if ($format === 'xlsx') {
                $this->assertContains(['=1+1 <b>&"x"'], array_values($this->workbook($path))[0]);
                $zip = new ZipArchive;
                $zip->open($path);
                $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet1.xml'));
                $zip->close();
            } else {
                $zip = new ZipArchive;
                $zip->open($path);
                $this->assertContains("'=1+1 <b>&\"x\"\x01", array_column($this->csv($zip->getFromName('01-projects.csv')), 0));
                $zip->close();
            }
        }
    }

    public function test_each_group_keeps_its_cities_and_numbers_and_losing_a_city_stops_the_file(): void
    {
        $damascus = $this->city('DAM');
        $account = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $damascus)->update(['revoked_at' => now()]);
        $account = $this->as('data-entry');
        $page = Livewire::test(AllData::class)->call('selectAllGroups');
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->where('city_id', $damascus)->count(), $page->get('counts')['projects']);
        // data entry sees no finance: the instalments are neither offered nor accepted
        $this->assertNotContains('installments', $page->viewData('selected'));
        try {
            app(AllDataExport::class)->start($account, ['installments' => []], [], 'xlsx');
            $this->fail('a group without export was accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $exporter = $this->exporter(3);
        $token = $exporter->start($account, ['projects' => [], 'people' => []], [], 'csv');
        $exporter->step($account, $token, 0);
        DB::table('account_city_capabilities')->where('account_id', $account->id)->update(['revoked_at' => now()]);
        try {
            $this->exporter()->step($account->fresh(), $token, 0);
            $this->fail('a preparation went on without the city');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Storage::disk('local')->assertMissing('all-data/'.$token.'/state.json');
        $this->assertSame(0, DB::table('account_audit_events')->where('decision_locator', 'like', 'alldata:%')->count());
    }

    public function test_a_group_that_may_be_read_but_not_exported_is_previewed_and_left_out(): void
    {
        $account = WebAccount::where('username', 'role.administrator')->firstOrFail();
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'finance.export')->update(['revoked_at' => now()]);
        $this->as('administrator');
        $page = Livewire::test(AllData::class)->call('toggleGroup', 'installments');
        $this->assertSame(['projects', 'installments'], $page->viewData('selected'));
        $this->assertSame(['projects'], $page->viewData('exportable'));
        $label = DatasetRegistry::find('installments')->label();
        $this->assertSame([$label], $page->viewData('withoutExport'));
        $page->call('showGroup', 'installments');
        $this->assertGreaterThan(0, $page->viewData('rowsPage')->total());
        $page->call('prepare', 'csv');
        $this->assertSame(1, $page->get('progress')['groups']);
        $page->call('cancel');
        $this->assertSame([], Storage::disk('local')->allFiles('all-data'));
    }

    public function test_numbers_are_written_only_for_those_who_may_see_them_and_a_file_belongs_to_one_account(): void
    {
        $person = (int) DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')
            ->whereNull('p.deleted_at')->value('p.id');
        DB::table('people')->where('id', $person)->update(['national_number' => '99887766554', 'mobile' => '0999111222']);
        $tokens = [];
        foreach (['financial' => false, 'data-entry' => true] as $role => $sees) {
            $account = $this->as($role);
            $exporter = $this->exporter();
            $token = $exporter->start($account, ['people' => [], 'family_members' => []], [], 'csv');
            $this->finish($exporter, $account, $token);
            $tokens[$role] = $token;
            if ($role === 'data-entry') {
                // another account's file is not there for you
                $this->as('administrator');
                $this->get(route('data.all', ['locale' => 'ar', 'token' => $token]))->assertNotFound();
                $this->as($role);
            }
            $zip = new ZipArchive;
            $zip->open($this->fetch($token, '.zip'));
            foreach (['01-people.csv', '02-family-members.csv'] as $file) {
                $body = $zip->getFromName($file);
                $this->assertSame($sees, str_contains($body, '99887766554'), "{$role} {$file}: the national number");
                $file === '01-people.csv' && $this->assertSame($sees, str_contains($body, '0999111222'), "{$role}: the mobile");
                $sees || $this->assertStringNotContainsString('0999111222', $body);
            }
            $zip->close();
        }
    }

    public function test_an_account_that_may_only_read_previews_but_prepares_nothing(): void
    {
        $account = $this->as('guest');
        $page = Livewire::test(AllData::class)->call('selectAllGroups');
        $this->assertNotSame([], $page->viewData('selected'));
        $this->assertSame([], $page->viewData('exportable'));
        $page->assertSee(__('data.all.nothing_to_download'))->assertDontSeeHtml("prepare('xlsx')");
        $page->call('prepare', 'xlsx')->assertForbidden();
        $this->get(route('data.all', ['locale' => 'ar', 'token' => str_repeat('a', 40)]))->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles('all-data'));
    }

    public function test_one_preparation_per_account_and_untouched_ones_expire(): void
    {
        $account = $this->as('administrator');
        $first = $this->exporter()->start($account, ['projects' => []], [], 'csv');
        $second = $this->exporter()->start($account, ['projects' => []], [], 'csv');
        Storage::disk('local')->assertMissing('all-data/'.$first.'/state.json');
        Storage::disk('local')->assertExists('all-data/'.$second.'/state.json');
        $this->travel(AllDataExport::STALE_MINUTES + 1)->minutes();
        $this->exporter()->purge();
        Storage::disk('local')->assertMissing('all-data/'.$second.'/state.json');

        // The page that was preparing it says so instead of failing, and offers a new file.
        $page = Livewire::test(AllData::class)->call('prepare', 'csv');
        $this->exporter()->start($account, ['people' => []], [], 'csv');
        $page->call('step')->assertOk()->assertSee(__('data.all.gone'))->assertSeeHtml("prepare('csv')");
        $this->assertNull($page->get('token'));
    }
}
