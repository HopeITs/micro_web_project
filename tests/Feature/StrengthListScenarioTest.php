<?php

namespace Tests\Feature;

use App\Livewire\StrengthList;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\ProjectNumberAllocator;
use App\Services\Strength\StrengthListQuery;
use App\Services\Strength\StrengthScoring;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X9.5: the list of all strength assessments, on the shared list bar like the executive files list. */
class StrengthListScenarioTest extends TestCase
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

    /** A project of the city that has an applicant (so it has an owner name). */
    private function projectIn(int $city, int $skip = 0): object
    {
        return DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id')->whereNull('a.deleted_at'))
            ->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function answers(array $over = []): array
    {
        return $over + [
            'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => 'USD', 'exchange_rate' => null,
            'annual_rent' => '1200', 'setup_cost' => '3000', 'monthly_operating' => '200', 'monthly_salaries' => '100', 'monthly_revenue' => '1000',
            'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple', 'license' => 'have_or_no_need',
            'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0',
        ];
    }

    private function assess(object $project, array $over = []): void
    {
        DB::table('project_strength_assessments')->insert($this->answers($over) + ['city_id' => $project->city_id, 'project_id' => $project->id, 'lock_version' => 1,
            'rules_version' => (string) config('strength.rules_version'), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function number(object $project): string
    {
        return ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $project->city_id)->value('code'), (int) $project->project_number);
    }

    private function ownerName(object $project): string
    {
        $person = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')->orderBy('id')->value('person_id');

        return (string) DB::table('people')->where('id', $person)->value('first_name');
    }

    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:strength-list');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:strength-list');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    /** One strong, one losing (risk) assessment in DAM and one more in another city. @return array<string, object> */
    private function sample(): array
    {
        $dam = $this->city('DAM');
        $other = (int) DB::table('cities')->where('id', '!=', $dam)->orderBy('id')->value('id');
        $p = ['strong' => $this->projectIn($dam, 0), 'risk' => $this->projectIn($dam, 1), 'other' => $this->projectIn($other, 0)];
        $this->assess($p['strong']);
        $this->assess($p['risk'], ['monthly_revenue' => '100', 'monthly_operating' => '900', 'dedication' => 'none', 'experience' => 'none']);
        $this->assess($p['other']);
        foreach ($p as $project) {
            $person = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')->value('person_id');
            DB::table('people')->where('id', $person)->update(['national_number' => self::NATIONAL, 'mobile' => self::MOBILE]);
        }

        return $p;
    }

    private function ids($list): array
    {
        return collect($list->viewData('rows')->items())->pluck('project_id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_rows_are_limited_to_the_permitted_cities_and_rows_never_show_the_identifiers(): void
    {
        $p = $this->sample();
        $this->accountWith('qa.strength', 'DAM', ['projects.view']);

        $this->get('/ar/strength')->assertOk()->assertSee(__('strength.list.title', [], 'ar'))->assertSee($this->number($p['strong']))
            ->assertSee(route('strength.show', ['locale' => 'ar', 'project' => $p['strong']->id]), false)->assertDontSee($this->number($p['other']))
            ->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
        $list = Livewire::test(StrengthList::class);
        $this->assertEqualsCanonicalizing([(int) $p['strong']->id, (int) $p['risk']->id], $this->ids($list));
        $this->assertSame(2, $list->viewData('rows')->total());
    }

    public function test_tabs_with_counts_and_selecting_a_status_narrow_the_rows(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $list = Livewire::test(StrengthList::class);

        $strong = StrengthScoring::compute($this->answers())['status'];
        $risk = StrengthScoring::compute($this->answers(['monthly_revenue' => '100', 'monthly_operating' => '900', 'dedication' => 'none', 'experience' => 'none']))['status'];
        $this->assertNotSame($strong, $risk);
        $counts = collect($list->viewData('listBar')['tabs'])->pluck('count', 'key');
        $this->assertSame(3, $counts['all']);
        $this->assertSame(2, $counts[$strong]);
        $this->assertSame(1, $counts[$risk]);

        $list->call('selectTab', $risk);
        $this->assertSame([(int) $p['risk']->id], $this->ids($list));
        $this->assertSame(3, collect($list->viewData('listBar')['tabs'])->first()['count']);
        $list->call('selectTab', 'all');
        $list->call('toggleCity', (int) $p['other']->city_id);
        $this->assertSame([(int) $p['other']->id], $this->ids($list));
    }

    public function test_search_by_owner_name_and_by_project_number_and_sort_by_score(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $list = Livewire::test(StrengthList::class);

        $list->set('search', $this->number($p['risk']));
        $this->assertSame([(int) $p['risk']->id], $this->ids($list));
        $list->set('search', $this->ownerName($p['risk']));
        $this->assertContains((int) $p['risk']->id, $this->ids($list));
        $list->set('search', 'no-such-owner-zzzz');
        $this->assertSame([], $this->ids($list));

        $list->set('search', '')->call('sortBy', 'score');
        $this->assertNotSame((int) $p['risk']->id, $this->ids($list)[0], 'the default score order is highest first');
        $list->call('sortBy', 'score');
        $this->assertSame((int) $p['risk']->id, $this->ids($list)[0]);
    }

    /** X9.12: the list standard: columns chosen and ordered, a filter under the headers, and an Excel of the shown columns. */
    public function test_columns_header_filters_and_the_excel_follow_what_is_shown(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $list = Livewire::test(StrengthList::class);
        $this->assertSame(StrengthListQuery::COLUMNS, $list->viewData('shown'));

        $list->call('setColumns', ['owner', 'number', 'score']);
        $this->assertSame(['owner', 'number', 'score'], $list->viewData('shown'));
        $list->call('setColumns', ['number', 'bogus'])->assertSet('columnError', __('hc.columns_invalid'));
        $this->assertSame(['owner', 'number', 'score'], $list->viewData('shown'));

        // The status header is the tab; the city header ticks cities; a trade header narrows like the drawer.
        $risk = StrengthScoring::compute($this->answers(['monthly_revenue' => '100', 'monthly_operating' => '900', 'dedication' => 'none', 'experience' => 'none']))['status'];
        $list->call('setColumnFilter', 'status', $risk)->assertSet('tab', $risk);
        $this->assertSame([(int) $p['risk']->id], $this->ids($list));
        $list->call('setColumnFilter', 'status', '')->call('toggleColumnValue', 'city', (string) $p['other']->city_id);
        $this->assertSame([(int) $p['other']->id], $this->ids($list));
        $list->call('setColumnFilter', 'city', '')->call('setColumnFilter', 'trade', 'no-such-trade');
        $this->assertCount(3, $this->ids($list), 'a value that is not offered is ignored');

        // The Excel holds the shown columns only, in their order.
        $url = $list->call('exportTable', 'xlsx')->effects['redirect'];
        $file = tempnam(sys_get_temp_dir(), 'sl').'.xlsx';
        file_put_contents($file, $this->get($url)->assertOk()->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        $xml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $xml .= $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($file);
        $this->assertStringContainsString(__('strength.list.score'), $xml);
        $this->assertStringNotContainsString(__('strength.list.version'), $xml);

        $list->call('resetColumns');
        $this->assertSame(StrengthListQuery::COLUMNS, $list->viewData('shown'));
    }

    public function test_export_needs_reports_export_is_audited_single_use_and_never_holds_the_identifiers(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $list = Livewire::test(StrengthList::class)->call('exportTable', 'xlsx');
        $url = $list->effects['redirect'];
        $this->assertStringContainsString('/strength/export/', $url);

        $file = tempnam(sys_get_temp_dir(), 'sl').'.xlsx';
        file_put_contents($file, $this->get($url)->assertOk()->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        $xml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $xml .= $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($file);
        $this->assertStringContainsString($this->number($p['strong']), $xml);
        $this->assertStringContainsString($this->number($p['other']), $xml);
        $this->assertStringNotContainsString(self::NATIONAL, $xml);
        $this->assertStringNotContainsString(self::MOBILE, $xml);
        $this->get($url)->assertNotFound();
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'strength.exported')->count());

        // Without the capability: no export button, and the action is refused.
        $this->sample_without_export();
    }

    private function sample_without_export(): void
    {
        $this->accountWith('qa.noexport', 'DAM', ['projects.view']);
        $list = Livewire::test(StrengthList::class);
        $this->assertFalse($list->viewData('listBar')['can_export']);
        $list->call('exportTable', 'xlsx')->assertForbidden();
    }

    /** X17.3: a title sentence with the count, chips, order and conditions from the column names, no button at the end of a row. */
    public function test_the_title_the_chips_and_the_order_from_the_column_names(): void
    {
        $p = $this->sample();
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $this->assertSame(1, substr_count($this->get('/ar/strength')->assertOk()->getContent(), '<h1'));
        $list = Livewire::test(StrengthList::class)->assertSee(__('strength.list.all_title'))->assertSee(trans_choice('strength.list.count', 3, ['count' => 3]))
            ->assertSeeHtml('data-column="status"')->assertDontSeeHtml('hc-col-filters')->assertDontSeeHtml('data-row-action');

        $list->call('sortTo', '-score');
        $down = $this->ids($list);
        $list->call('sortTo', 'score');
        $this->assertSame((int) $p['risk']->id, $this->ids($list)[0]);
        $this->assertNotSame($down[0], $this->ids($list)[0]);
        $list->call('sortTo', 'no-such-column')->assertOk();

        $list->call('toggleColumnValue', 'city', (string) $p['other']->city_id)->assertSeeHtml('data-chip="city"')->assertDontSee(__('strength.list.all_title'));
        $this->assertSame([(int) $p['other']->id], $this->ids($list));
        $list->call('clearFilters')->assertDontSeeHtml('data-chip=')->assertSee(__('strength.list.all_title'));
        $this->assertCount(3, $this->ids($list));

        // The status is one choice, the same as its tab.
        $risk = StrengthScoring::compute($this->answers(['monthly_revenue' => '100', 'monthly_operating' => '900', 'dedication' => 'none', 'experience' => 'none']))['status'];
        $list->call('setFilterPreset', 'status', $risk)->assertSet('tab', $risk);
        $this->assertSame([(int) $p['risk']->id], $this->ids($list));
    }

    public function test_the_english_page_renders_and_an_account_without_projects_view_is_refused(): void
    {
        $this->sample();
        $this->accountWith('qa.strength-en', 'DAM', ['projects.view']);
        $this->get('/en/strength')->assertOk()->assertSee('Strength scores')->assertSee('Total score')->assertSee('Net monthly profit');

        $this->accountWith('qa.nothing', 'DAM', ['people.view']);
        $this->get('/ar/strength')->assertForbidden();
        $this->get('/ar')->assertDontSee(route('strength.index', ['locale' => 'ar']), false);
    }

    public function test_the_sidebar_offers_the_list_with_projects_view(): void
    {
        $this->accountWith('qa.nav', 'DAM', ['projects.view']);
        $this->get('/en')->assertOk()->assertSee(route('strength.index', ['locale' => 'en']), false);
    }
}
