<?php

namespace Tests\Feature;

use App\Livewire\AllData;
use App\Livewire\ExplorePage;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Support\CityContext;
use App\Support\ContactAccess;
use App\Support\Datasets\ApplicationsSearchDataset;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\FamilyMembersDataset;
use App\Support\Datasets\FamilySearchDataset;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Dec 2026 ("shorter sources list, remove the repeats"): the source switch no longer lists the two search types a main source covers
 * (Applications → Projects, Family members → Family members); their useful columns moved into the main sources with the same values;
 * an old address, a saved view or "All data" choice of a removed type still opens; every listed source says what one row is.
 */
class ExploreSourcesListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(app(AccountAccess::class)->cities($account)->pluck('id'));

        return $account;
    }

    /** @return list<string> the option values of the source switch */
    private static function sourceOptions(string $html): array
    {
        preg_match('/<select class="hc-source-select".*?<\/select>/s', $html, $select);
        preg_match_all('/<option value="([^"]*)"/', $select[0] ?? '', $m);

        return array_values(array_filter($m[1]));
    }

    public function test_the_switch_lists_every_readable_source_but_the_covered_ones_with_a_heading_and_descriptions(): void
    {
        $this->as('role.administrator');
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->get(route('explore.index', ['locale' => $locale]))->assertOk()
                ->assertSee(__('data.more_sources'))->assertSee($locale === 'ar' ? 'تفاصيل إضافية' : 'More details')
                ->assertDontSee($locale === 'ar' ? 'أنواع البحث' : 'search types')
                ->assertSee(__('data.source_groups.people'))->assertSee(__('data.source_groups.money'))
                ->assertSee('data-source-desc', false)->assertSee(__('data.source_desc.projects'))
                ->assertSee('title="'.e(__('data.source_desc.search_loans')).'"', false)
                ->assertSee(__('data.source_label.search_current_works'))->assertSee(__('data.source_label.search_work_experiences'))
                ->assertDontSee('data.source_', false)->getContent();
            $options = self::sourceOptions($html);
            $this->assertNotContains('search_applications', $options);
            $this->assertNotContains('search_family', $options);
            $this->assertContains('search_loans', $options, 'loans are per loan: installments do not cover them');
            $this->assertContains('installments', $options);
            $this->assertCount(4 + 1 + 22, $options, 'four main sources, "All data" and 22 more details (the Kobo forms and the strength scores included)');
        }
        // every listed source has its line, in both languages
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (DatasetRegistry::keys() as $key) {
                $this->assertNotSame('', DatasetRegistry::find($key)->description(), "{$locale}: {$key}");
            }
        }
    }

    public function test_each_role_sees_exactly_the_sources_it_did_minus_the_covered_ones(): void
    {
        $usernames = WebAccount::where('username', 'like', 'role.%')->orderBy('username')->pluck('username');
        $this->assertGreaterThan(3, $usernames->count());
        foreach ($usernames as $username) {
            $account = $this->as($username);
            $readable = array_keys(DatasetRegistry::readableBy($account));
            $response = $this->get(route('explore.index', ['locale' => 'en']));
            if ($readable === []) {
                $response->assertForbidden();

                continue;
            }
            $expected = [...array_values(array_filter($readable, DatasetRegistry::listed(...))), 'all'];
            $actual = self::sourceOptions($response->assertOk()->getContent());
            sort($expected);
            sort($actual);
            $this->assertSame($expected, $actual, $username);
        }
    }

    public function test_an_old_address_and_a_saved_view_of_a_removed_type_still_open(): void
    {
        $this->as('role.administrator');
        foreach (DatasetRegistry::UNLISTED as $key => $main) {
            $html = $this->get(route('explore.index', ['locale' => 'en', 'ds' => $key]))->assertOk()
                ->assertSee('data-source-covered', false)->assertSee('?ds='.$main, false)->getContent();
            $this->assertContains($key, self::sourceOptions($html), 'the open source stays in the switch so it shows as chosen');
            $this->assertMatchesRegularExpression('/<option value="'.$key.'"[^>]*selected/', $html);
        }

        // A saved view of the old family type opens with its filter.
        $page = Livewire::withQueryParams(['ds' => 'search_family'])->test(ExplorePage::class)->assertSet('source', 'search_family')
            ->call('setColumnFilter', 'works', '1')->call('saveView', 'Old family view');
        $view = SavedView::where('name', 'Old family view')->firstOrFail();
        $this->assertSame('search_family', $view->dataset);
        Livewire::withQueryParams(['ds' => 'search_family'])->test(ExplorePage::class)->call('applyView', $view->id)
            ->assertSet('source', 'search_family')->assertSet('filters.works', ['op' => 'in', 'values' => ['1']]);

        // "All data" no longer offers them, but an old choice keeps them.
        $offered = fn ($page) => array_keys(array_merge(...array_values($page->viewData('sections'))));
        $all = Livewire::test(AllData::class)->call('selectAllGroups');
        $this->assertNotContains('search_applications', $offered($all));
        $this->assertNotContains('search_family', explode(',', $all->get('groups')));
        $old = Livewire::withQueryParams(['g' => 'projects,search_applications'])->test(AllData::class)
            ->assertSet('groups', 'projects,search_applications');
        $this->assertContains('search_applications', $offered($old));
    }

    /** @return array<string, object> rows of $keys by $by (a row value) */
    private static function rows(Dataset $dataset, array $keys, string $by): array
    {
        $cities = DB::table('cities')->pluck('id')->all();
        $out = [];
        foreach ($dataset->selectColumns($dataset->query()->whereIn($dataset->cityColumn(), $cities), $keys)->toBase()->get() as $row) {
            $out[(string) $row->{$by}] = $row;
        }

        return $out;
    }

    public function test_the_moved_columns_compute_what_the_old_types_computed(): void
    {
        $this->as('role.administrator');
        $closed = DB::table('project_states')->where('name_en', 'Closed')->value('id');
        $first = DB::table('loans')->whereNull('deleted_at')->orderBy('id')->value('project_id');
        DB::table('project_state_history')->where('project_id', $first)->where('is_current', true)->update(['project_state_id' => $closed, 'changed_on' => now()->subMonths(3)->toDateString()]);
        DB::table('projects')->whereNull('deleted_at')->update(['speciality' => 'Test speciality', 'place_address' => 'Test place']);

        // Projects: one loan per project gives exactly the old per-loan value.
        $single = DB::table('loans')->whereNull('deleted_at')->groupBy('project_id')->havingRaw('COUNT(*) = 1')->pluck('project_id')->all();
        $this->assertNotSame([], $single);
        $pairs = ['career' => 'career', 'speciality' => 'speciality', 'project_street' => 'project_street', 'project_place' => 'project_place',
            'state_count' => 'state_count', 'waiting_months' => 'waiting_months', 'sustainability_years' => 'sustainability'];
        $new = self::rows(new ProjectsDataset, array_keys($pairs), 'id');
        $compared = 0;
        $seen = [];
        foreach (self::rows(new ApplicationsSearchDataset, ['number', ...array_values($pairs)], 'id') as $row) {
            if (! in_array((int) $row->row_project_id, $single, true)) {
                continue;
            }
            foreach ($pairs as $to => $from) {
                $this->assertEquals($row->{'col_'.$from}, $new[(string) $row->row_project_id]->{'col_'.$to}, "project {$row->row_project_id}: {$to}");
                $row->{'col_'.$from} !== null && $seen[$to] = true;
            }
            $compared++;
        }
        $this->assertGreaterThan(0, $compared);
        foreach (['state_count', 'waiting_months', 'sustainability_years', 'speciality', 'project_place'] as $key) {
            $this->assertArrayHasKey($key, $seen, "{$key} has a value in the invented data");
        }

        // People: the applicant's person details, per person.
        $people = ['mother', 'parish', 'priest1', 'priest2', 'home_street', 'registration', 'military', 'military_war', 'discharge_date', 'mobile2'];
        $byPerson = self::rows(new PeopleDataset, $people, 'id');
        $compared = 0;
        foreach (self::rows(new ApplicationsSearchDataset, ['beneficiary', ...$people], 'id') as $row) {
            if ($row->row_pe_id === null) {
                continue;
            }
            foreach ($people as $key) {
                $this->assertEquals($row->{'col_'.$key}, $byPerson[(string) $row->row_pe_id]->{'col_'.$key}, "person {$row->row_pe_id}: {$key}");
            }
            $compared++;
        }
        $this->assertGreaterThan(0, $compared);

        // Family members: the member's own details, per family row.
        $family = ['person_number', 'father', 'mother', 'work'];
        $byMember = self::rows(new FamilyMembersDataset, $family, 'id');
        $compared = 0;
        foreach (self::rows(new FamilySearchDataset, $family, 'id') as $id => $row) {
            $member = explode('-', $id)[0];
            if (! isset($byMember[$member])) {
                continue; // the old type reads the person's city, the main source the row's
            }
            foreach ($family as $key) {
                $this->assertEquals($row->{'col_'.$key}, $byMember[$member]->{'col_'.$key}, "member {$member}: {$key}");
            }
            $compared++;
        }
        $this->assertGreaterThan(0, $compared);
    }

    public function test_the_moved_contact_column_keeps_the_people_manage_rule(): void
    {
        $people = (string) DB::table('people')->whereNull('deleted_at')->value('id');
        DB::table('people')->where('id', $people)->update(['mobile_2' => '0999000111']);

        $admin = $this->as('role.administrator');
        $this->assertNotSame([], ContactAccess::cities($admin));
        $this->assertSame('0999000111', self::rows(new PeopleDataset, ['mobile2'], 'id')[$people]->col_mobile2);

        $without = WebAccount::where('username', 'like', 'role.%')->get()
            ->first(fn (WebAccount $a) => ContactAccess::cities($a) === [] && isset(DatasetRegistry::readableBy($a)['people']));
        $this->assertNotNull($without, 'a role that reads people without people.manage');
        $this->as($without->username);
        $dataset = new PeopleDataset;
        $this->assertSame('(NULL)', $dataset->field('mobile2')->sql);
        $this->assertSame([null], array_values(array_unique(array_map(fn ($r) => $r->col_mobile2, self::rows($dataset, ['mobile2'], 'id')))));
    }
}
