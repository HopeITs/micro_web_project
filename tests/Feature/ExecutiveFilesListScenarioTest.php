<?php

namespace Tests\Feature;

use App\Livewire\ExecutiveFilesList;
use App\Livewire\ProjectPicker;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\ProjectNumberAllocator;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X7 T12c (owner request): the list of all executive files, with the add (+) button, on the shared list bar. */
class ExecutiveFilesListScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const NATIONAL = '99887766554';

    private const MOBILE = '0999123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function projectIn(int $city, int $skip = 0): object
    {
        return DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function file(object $project, string $current, int $months, string $impound = 'Land'): int
    {
        return DB::table('executive_files')->insertGetId(['city_id' => $project->city_id, 'project_id' => $project->id, 'file_number' => 'EF-'.$project->id, 'begin_on' => $current,
            'current_on' => $current, 'months' => $months, 'impound_type' => $impound, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function number(object $project): string
    {
        return ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $project->city_id)->value('code'), (int) $project->project_number);
    }

    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:executive-list');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:executive-list');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    /** One file per state of the list in DAM and one more in another city. @return array<string, object> */
    private function sample(): array
    {
        $dam = $this->city('DAM');
        $other = (int) DB::table('cities')->where('id', '!=', $dam)->orderBy('id')->value('id');
        $p = [
            'expired' => $this->projectIn($dam, 0), 'soon' => $this->projectIn($dam, 1), 'valid' => $this->projectIn($dam, 2), 'other' => $this->projectIn($other, 0),
        ];
        $this->file($p['expired'], now()->subMonths(30)->toDateString(), 12, 'Land');
        $this->file($p['soon'], now()->subMonths(11)->subDays(10)->toDateString(), 12, 'Car');
        $this->file($p['valid'], now()->toDateString(), 60, 'Land');
        $this->file($p['other'], now()->toDateString(), 60, 'Land');
        // The first applicant of every sample project carries the identifiers that must never appear.
        foreach ($p as $project) {
            $person = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')->value('person_id');
            $person && DB::table('people')->where('id', $person)->update(['national_number' => self::NATIONAL, 'mobile' => self::MOBILE]);
        }

        return $p;
    }

    public function test_legal_sees_the_list_the_add_button_and_each_row_opens_its_project_page_in_both_languages(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());

        $this->get('/ar/executive-files')->assertOk()->assertSee(__('executive_list.title', [], 'ar'))->assertSee(__('executive_list.add', [], 'ar'))
            ->assertSee($this->number($p['expired']))->assertSee(route('executive.show', ['locale' => 'ar', 'project' => $p['expired']->id]), false)
            ->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
        $this->get('/en/executive-files')->assertOk()->assertSee('Executive files')->assertSee('Add executive file')->assertSee('Expiring within 30 days');

        // The add button is the picker: the project's number leads to its executive-file page.
        Livewire::test(ProjectPicker::class, ['target' => 'executive.show', 'capability' => 'executive_files.manage', 'label' => __('executive_list.add')])
            ->set('term', $this->number($p['valid']))->assertSee(route('executive.show', ['locale' => app()->getLocale(), 'project' => $p['valid']->id]), false);
    }

    public function test_a_reader_without_manage_sees_the_list_without_the_add_button_and_who_may_not_open_it_gets_403(): void
    {
        $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $this->get('/ar/executive-files')->assertOk()->assertDontSee(__('executive_list.add', [], 'ar'));

        foreach (['role.guest', 'role.data-entry'] as $username) {
            $this->actingAs(WebAccount::where('username', $username)->firstOrFail());
            $this->get('/ar/executive-files')->assertForbidden();
        }
    }

    public function test_the_list_holds_only_the_files_of_the_cities_the_account_reads(): void
    {
        $p = $this->sample();
        $account = $this->accountWith('qa.exec', 'DAM', ['projects.view', 'applications.view', 'executive_files.view']);
        // Another city's executive_files.view alone (no applications.view there) is not enough to read its files.
        app(AccountProvisioner::class)->grant($account, (int) $p['other']->city_id, 'executive_files.view', 'test:executive-list');

        $this->get('/ar/executive-files')->assertOk()->assertSee($this->number($p['valid']))->assertDontSee($this->number($p['other']));
        $rows = Livewire::test(ExecutiveFilesList::class)->viewData('rows');
        $this->assertSame([(int) $p['expired']->city_id], collect($rows->items())->pluck('city_id')->map(fn ($c) => (int) $c)->unique()->values()->all());
        $this->assertSame(3, $rows->total());
    }

    public function test_tabs_with_counts_filters_search_and_sort_narrow_the_rows(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        $list = Livewire::test(ExecutiveFilesList::class);

        $bar = $list->viewData('listBar');
        $this->assertSame('all', $bar['tabs'][0]['key']);
        $this->assertSame(4, $bar['tabs'][0]['count']);
        $counts = collect($bar['tabs'])->pluck('count', 'key');
        $this->assertSame(1, $counts['expired']);
        $this->assertSame(1, $counts['soon']);
        $this->assertSame(2, $counts['valid']);

        $list->call('selectTab', 'expired');
        $this->assertSame([$p['expired']->id], collect($list->viewData('rows')->items())->pluck('project_id')->all());
        $this->assertSame(4, $list->viewData('listBar')['tabs'][0]['count'], 'the tab counts leave the tab itself out');
        $list->call('selectTab', 'all');

        // A multi-choice filter becomes a chip; the city menu narrows the list and the counts.
        $list->call('togglePick', 'impound', 'Car');
        $this->assertSame([$p['soon']->id], collect($list->viewData('rows')->items())->pluck('project_id')->all());
        $this->assertSame(['impound'], array_column($list->viewData('listBar')['chips'], 'key'));
        $list->call('clearFilters')->assertSet('impound', [])->assertSet('cities', []);
        $list->call('toggleCity', (int) $p['other']->city_id);
        $this->assertSame([$p['other']->id], collect($list->viewData('rows')->items())->pluck('project_id')->all());
        $list->call('clearFilters');

        // Search by project number; sorting by expiry puts the oldest first, and again the newest.
        $list->set('search', $this->number($p['soon']));
        $this->assertSame([$p['soon']->id], collect($list->viewData('rows')->items())->pluck('project_id')->all());
        $list->set('search', '')->call('sortBy', 'expiry');
        $this->assertSame($p['expired']->id, $list->viewData('rows')->items()[0]->project_id);
        $list->call('sortBy', 'expiry');
        $this->assertNotSame($p['expired']->id, $list->viewData('rows')->items()[0]->project_id);
    }

    public function test_the_export_holds_every_matching_row_once_for_its_owner_and_never_the_identifiers(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $list = Livewire::test(ExecutiveFilesList::class)->call('selectTab', 'valid')->call('exportTable', 'xlsx');
        $url = $list->effects['redirect'];
        $this->assertStringContainsString('/executive-files/export/', $url);

        $file = tempnam(sys_get_temp_dir(), 'ef').'.xlsx';
        file_put_contents($file, $this->get($url)->assertOk()->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        $xml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $xml .= $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($file);
        $this->assertStringContainsString($this->number($p['valid']), $xml);
        $this->assertStringContainsString($this->number($p['other']), $xml);
        $this->assertStringNotContainsString($this->number($p['expired']), $xml);
        $this->assertStringNotContainsString($this->number($p['soon']), $xml);
        $this->assertStringNotContainsString(self::NATIONAL, $xml);
        $this->assertStringNotContainsString(self::MOBILE, $xml);

        // The token is single use, and another account cannot use it.
        $this->get($url)->assertNotFound();
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'executive_files.exported')->count());
    }

    public function test_an_account_without_reports_export_has_no_export_and_is_refused(): void
    {
        $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        $list = Livewire::test(ExecutiveFilesList::class);
        $this->assertFalse($list->viewData('listBar')['can_export']);
        $list->call('exportTable', 'xlsx')->assertForbidden();
    }

    /** X17.3.2: one sentence with its count, chips that are removed, the order from the names of the columns, and "renew" only for who may write. */
    public function test_the_list_says_its_conditions_and_offers_the_renewal_only_to_who_may_write(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.legal')->firstOrFail());
        $list = Livewire::test(ExecutiveFilesList::class)->assertSee(__('executive_list.all_title'))->assertSee('4 ملفات');
        $this->assertSame(1, substr_count($list->html(), '<h1'));
        $this->assertSame(2, substr_count($list->html(), 'data-renew="'), 'the file that ended and the one that ends soon');

        $first = fn () => $list->viewData('rows')->items()[0]->project_id;
        $list->call('sortTo', 'expiry');
        $this->assertSame($p['expired']->id, $first());
        $list->call('sortTo', '-expiry');
        $this->assertNotSame($p['expired']->id, $first());
        $list->call('sortTo', '')->assertSet('dir', '');

        // The menu of the expiry date holds the years, the filter the panel calls "year".
        $year = now()->subMonths(18)->format('Y');
        $list->call('togglePick', 'year', $year)->assertSet('year', [$year])->assertSee("removeFilter('year')");
        $list->call('setColumnFilter', 'expiry', '')->assertSet('year', []);

        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        Livewire::test(ExecutiveFilesList::class)->assertDontSeeHtml('data-renew')->assertSee('4 ملفات');
    }
}
