<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X6.1 (approved 30 November 2026): the "Data" page is one table. The source is its title, the application path is a row of tabs with an
 * "all" tab, each column filters under its header, one box searches and takes questions, and every download sits in one dialog. The
 * filters, permissions and numbers are those of the page before.
 */
class DataPageScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $this->as('role.administrator');
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $account;
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function projects(): Builder
    {
        return DB::table('projects as p')->whereNull('p.deleted_at');
    }

    private function page(): Testable
    {
        return Livewire::test(ExplorePage::class)->set('source', 'projects');
    }

    private function assertOnlyCity(Testable $page, int $city): void
    {
        $ids = array_map(fn ($row) => (int) $row->id, $page->viewData('rowsPage')->items());
        $this->assertSame(0, $this->projects()->whereIn('p.id', $ids)->where('p.city_id', '<>', $city)->count());
    }

    public function test_the_page_is_one_table_under_the_source_title_the_path_tabs_and_one_bar(): void
    {
        $page = $this->page();
        $page->assertSeeHtml('data-sources')->assertSeeHtml('class="hc-l-tab"')->assertSeeHtml('data-open="filters"')
            ->assertSeeHtml('data-open="download"')->assertSeeHtml('data-ask="search"')->assertSeeHtml('data-column="city"')->assertDontSeeHtml('hc-col-filters')
            ->assertSeeHtml('data-download="mix"')->assertDontSeeHtml('hc-ask-toggle')->assertDontSeeHtml('hc-counts-path');
        $this->assertSame($this->projects()->count(), $page->viewData('stageTotal'));
        $this->assertSame($page->viewData('stageTotal'), array_sum(array_column($page->viewData('stageTiles'), 'count')), 'the tabs add up to "all"');

        // A stage tab narrows the table; "all" keeps its number and removes only the state.
        $tile = collect($page->viewData('stageTiles'))->firstWhere('count', '>', 0);
        $page->call('toggleCity', $this->city('DAM'));
        $inCity = $this->projects()->where('p.city_id', $this->city('DAM'))->count();
        $this->assertSame($inCity, $page->viewData('stageTotal'));
        $tile = collect($page->viewData('stageTiles'))->firstWhere('count', '>', 0);
        $page->call('toggleStage', $tile['key']);
        $this->assertSame($tile['count'], $page->viewData('rowsPage')->total());
        $this->assertSame($inCity, $page->viewData('stageTotal'));
        $page->call('removeFilter', 'state');
        $this->assertSame($inCity, $page->viewData('rowsPage')->total());
    }

    public function test_each_column_filters_under_its_header(): void
    {
        $page = $this->page();
        $columns = $page->viewData('columnFilters');
        $this->assertSame('multi', $columns['city']['kind']);
        $this->assertSame('multi', $columns['stage']['kind']);
        $this->assertSame('date', $columns['request_date']['kind']);
        $this->assertSame('range', $columns['requested_amount']['kind']);
        $this->assertSame('text', $columns['beneficiary']['kind']);

        $dam = $this->city('DAM');
        $page->call('setColumnFilter', 'city', (string) $dam);
        $this->assertSame($this->projects()->where('p.city_id', $dam)->count(), $page->viewData('rowsPage')->total());
        $this->assertSame([(string) $dam], $page->viewData('columnFilters')['city']['selected']);
        $page->call('toggleFilterValue', 'city', (string) $this->city('ALP'));
        $this->assertEqualsCanonicalizing([(string) $dam, (string) $this->city('ALP')], $page->viewData('columnFilters')['city']['selected']);
        $page->call('setColumnFilter', 'city', '');
        $this->assertSame($this->projects()->count(), $page->viewData('rowsPage')->total());

        // The project number as it is shown ("DAM-1001") or plain.
        $one = $this->projects()->where('p.city_id', $dam)->orderBy('p.id')->first(['p.project_number']);
        $number = (int) $one->project_number;
        $page->call('setColumnFilter', 'number', 'DAM-'.$number);
        $this->assertSame($this->projects()->where('p.project_number', $number)->count(), $page->viewData('rowsPage')->total());
        $page->call('setColumnFilter', 'number', '');

        // A name stays in the component state, never among the filters that go to the address.
        $page->call('setColumnFilter', 'beneficiary', 'zz-nobody');
        $this->assertSame(0, $page->viewData('rowsPage')->total());
        $this->assertArrayNotHasKey('beneficiary', $page->get('filters'));
        $this->assertSame(['zz-nobody'], $page->get('textFilters.beneficiary.values'));
        // Nothing matches, and the filters under the headers are still there to change it.
        $page->assertSeeHtml('data-column="beneficiary"')->assertSee(__('lists.none'));
        $page->call('setColumnFilter', 'beneficiary', '');

        $page->call('setColumnFilter', 'request_date', 'this_year');
        $this->assertSame(['this_year'], $page->get('filters.request_date.values'));
        $page->call('setColumnFilter', 'request_date', '');

        // Values the field cannot take change nothing, and neither does an unknown field.
        $page->call('setColumnFilter', 'city', '999999')->call('setColumnFilter', 'request_date', 'someday')
            ->call('setColumnFilter', 'number', 'abc')->call('setColumnFilter', 'no_such_field', '1')->call('setColumnFilter', 'requested_amount', '5');
        $this->assertSame([], $page->get('filters'));
        $this->assertSame($this->projects()->count(), $page->viewData('rowsPage')->total());
    }

    public function test_the_search_box_takes_a_question_and_keeps_plain_words_as_a_search(): void
    {
        $page = $this->page()->set('search', 'المشاريع الممولة في حلب')->call('askSearch')->assertSet('search', '')->assertSet('askNote', '');
        $funded = DB::table('project_states')->whereIn('name_en', ['Financed', 'Finished', 'Canceled', 'Closed'])->pluck('id');
        $expected = $this->projects()->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->whereIn('h.project_state_id', $funded)->where('p.city_id', $this->city('ALP'))->count();
        $this->assertSame($expected, $page->viewData('rowsPage')->total());
        $this->assertNotSame([], $page->get('filters'));

        // Words the parser does not know stay as the search they already are, and the page says so.
        $page = $this->page()->set('search', 'zzzxq qqqzz')->call('askSearch')->assertSet('search', 'zzzxq qqqzz')->assertSet('askNote', __('ask.nothing_understood'));
        $page->set('search', 'zzzxq')->assertSet('askNote', '');

        // Understood and not understood together: filters apply and the unknown words are named.
        $page = $this->page()->set('search', 'المشاريع الممولة في حلب zzzxq')->call('askSearch')->assertSet('search', '');
        $this->assertStringContainsString('zzzxq', $page->get('askNote'));

        // A grouping question opens the pivot with its measure and measured field.
        Livewire::test(ExplorePage::class)->set('source', 'installments')->set('search', 'مجموع المبلغ لكل عملة')->call('askSearch')
            ->assertSet('show', 'pivot')->assertSet('rows', 'currency')->assertSet('measure', 'sum')->assertSet('measureField', 'amount');
    }

    public function test_a_one_city_account_filters_inside_its_city_only(): void
    {
        $dam = $this->city('DAM');
        $provisioner = app(AccountProvisioner::class);
        $one = $provisioner->createPlain('one.city', 'one.city@hcsyria.org', Hash::make('a-long-test-password'), 'test:data-page');
        foreach (['projects.view', 'people.view'] as $capability) {
            $provisioner->grant($one->fresh(), $dam, $capability, 'test:data-page');
        }
        app()->forgetInstance(CityContext::class);
        $this->actingAs($one->fresh());

        $page = $this->page();
        $page->call('setColumnFilter', 'city', (string) $this->city('ALP'));
        $this->assertOnlyCity($page, $dam);
        $page->call('setColumnFilter', 'city', '')->set('search', 'مشاريع حلب')->call('askSearch');
        $this->assertOnlyCity($page, $dam);
    }

    public function test_the_page_opens_in_both_languages_with_one_download_dialog_only_for_those_who_may_download(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->get(route('explore.index', ['locale' => $locale]))->assertOk()
                ->assertSee(__('lists.add_condition_label', [], $locale))->assertSee(__('data.download_mix', [], $locale))->assertSee(__('data.stage_all', [], $locale));
        }
        $this->as('role.guest');
        $this->page()->assertDontSeeHtml('data-open="download"')->assertDontSeeHtml('hc-downbar')->assertSeeHtml('data-open="filters"');
    }
}
