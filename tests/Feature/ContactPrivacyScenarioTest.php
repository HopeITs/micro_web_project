<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\AccountProvisioner;
use App\Services\Field\VisitSupport;
use App\Services\People\FamilyService;
use App\Services\Reports\Search\SearchService;
use App\Services\Search\GlobalSearch;
use App\Services\Staff\AuditLogService;
use App\Services\Staff\TaskBoardService;
use App\Support\CityContext;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Owner decision, 30 November 2026: the national number and the mobile number are for the administrator and data entry only (the
 * roles that manage people in a city). Every other role, guest included, does not see them on any screen, list, search or export.
 * The official finance, legal and purchasing papers stay complete for those who may print them; the application form, the
 * beneficiary file and the project's consent papers are printed by the administrator and data entry only.
 */
class ContactPrivacyScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const NATIONAL = '99887766554';

    private const MOBILE = '0999111222';

    private const OTHERS = ['financial', 'legal', 'media', 'guest', 'monitoring', 'communication'];

    private int $project;

    private int $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $row = DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->join('loans as l', 'l.project_id', '=', 'p.id')
            ->whereNull('p.deleted_at')->whereNull('a.deleted_at')->whereNull('l.deleted_at')->orderBy('p.id')->orderBy('a.id')->first(['p.id as project', 'a.person_id as person']);
        $this->assertNotNull($row, 'the synthetic data holds a funded project');
        [$this->project, $this->person] = [(int) $row->project, (int) $row->person];
        // The owner is the project's only applicant, so every screen speaks about this one person.
        DB::table('project_applicants')->where('project_id', $this->project)->where('person_id', '<>', $this->person)->update(['deleted_at' => now()]);
        DB::table('people')->where('id', $this->person)->update(['national_number' => self::NATIONAL, 'mobile' => self::MOBILE]);
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $account;
    }

    public function test_the_project_page_shows_them_to_the_administrator_and_data_entry_only(): void
    {
        foreach (['administrator', 'data-entry'] as $role) {
            $this->as($role);
            $this->get(route('projects.show', ['locale' => 'ar', 'project' => $this->project]))->assertOk()
                ->assertSee(self::NATIONAL)->assertSee(self::MOBILE);
        }
        foreach (self::OTHERS as $role) {
            $this->as($role);
            $this->get(route('projects.show', ['locale' => 'ar', 'project' => $this->project]))->assertOk()
                ->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
        }
    }

    public function test_the_loan_on_the_project_page_needs_the_finance_right(): void
    {
        foreach (['guest', 'monitoring', 'communication', 'media'] as $role) {
            $this->as($role);
            $this->get(route('projects.show', ['locale' => 'ar', 'project' => $this->project]))->assertOk()
                ->assertDontSee('id="installments"', false);
        }
    }

    public function test_lists_show_empty_cells_and_a_search_by_either_number_finds_nothing(): void
    {
        foreach (['data-entry' => 1, 'financial' => 0, 'guest' => 0, 'monitoring' => 0] as $role => $found) {
            $this->as($role);
            foreach ([new ProjectsDataset] as $dataset) {
                $query = $dataset->search($dataset->query(), self::NATIONAL);
                $this->assertSame($found, $query->where('projects.id', $this->project)->count(), "{$role}: search by national number");
                $row = $dataset->selectColumns($dataset->query()->where('projects.id', $this->project), ['national_number', 'mobile'])->first();
                $this->assertSame($found === 1 ? self::NATIONAL : null, $row->col_national_number, "{$role}: the national number column");
                $this->assertSame($found === 1 ? self::MOBILE : null, $row->col_mobile, "{$role}: the mobile column");
            }
        }
        foreach (['data-entry' => 1, 'financial' => 0, 'guest' => 0] as $role => $found) {
            $this->as($role);
            $dataset = new PeopleDataset;
            foreach ([self::NATIONAL, self::MOBILE] as $term) {
                $this->assertSame($found, $dataset->search($dataset->query(), $term)->where('people.id', $this->person)->count(), "{$role}: people search for {$term}");
            }
        }
    }

    public function test_full_extracts_leave_them_empty_for_the_other_roles(): void
    {
        $this->as('data-entry');
        foreach (['projects', 'people', 'families'] as $extract) {
            $body = $this->post(route('data.download', ['locale' => 'ar', 'extract' => $extract]), ['format' => 'csv'])->assertOk()->streamedContent();
            if ($extract !== 'families') {
                $this->assertStringContainsString(self::NATIONAL, $body, "data entry downloads {$extract} complete");
            }
        }
        foreach (['financial' => ['projects', 'people', 'families', 'payments'], 'monitoring' => ['projects']] as $role => $extracts) {
            $this->as($role);
            foreach ($extracts as $extract) {
                $body = $this->post(route('data.download', ['locale' => 'ar', 'extract' => $extract]), ['format' => 'csv'])->assertOk()->streamedContent();
                $this->assertStringNotContainsString(self::NATIONAL, $body, "{$role}: {$extract}");
                $this->assertStringNotContainsString(self::MOBILE, $body, "{$role}: {$extract}");
            }
        }
    }

    public function test_the_people_pages_the_quick_search_and_the_workspace_hide_them(): void
    {
        $name = (string) DB::table('people')->where('id', $this->person)->value('first_name');
        // The newest request, so the project is on the first page of the workspace list.
        DB::table('projects')->where('id', $this->project)->update(['request_date' => '2099-01-01']);
        foreach (['guest', 'financial', 'legal', 'media'] as $role) {
            $account = $this->as($role);
            $this->get(route('people.show', ['locale' => 'ar', 'person' => $this->person]))->assertOk()
                ->assertSee($name)->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
            $this->assertStringNotContainsString(self::NATIONAL, json_encode(app(GlobalSearch::class)->search($account, $name)), "{$role}: quick search");
            $this->get(route('people.national', ['locale' => 'ar']))->assertForbidden();
            Livewire::test(ExplorePage::class)->set('source', 'projects')->set('tableColumns', 'number,national_number,mobile')
                ->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
        }
        $this->as('data-entry');
        $this->get(route('people.show', ['locale' => 'ar', 'person' => $this->person]))->assertOk()->assertSee(self::NATIONAL)->assertSee(self::MOBILE);
        $this->get(route('people.national', ['locale' => 'ar']))->assertOk();
        Livewire::test(ExplorePage::class)->set('source', 'projects')->set('tableColumns', 'number,national_number,mobile')
            ->assertSee(self::NATIONAL)->assertSee(self::MOBILE);
    }

    public function test_the_families_pages_and_the_search_page_hide_them(): void
    {
        $family = (int) DB::table('family_members')->where('person_id', $this->person)->whereNull('deleted_at')->value('family_id');
        $this->assertNotSame(0, $family, 'the owner of the numbers belongs to a family');
        $city = (int) DB::table('families')->where('id', $family)->value('city_id');
        foreach (['data-entry' => true, 'guest' => false, 'financial' => false] as $role => $sees) {
            $account = $this->as($role);
            $page = $this->get(route('families.show', ['locale' => 'ar', 'family' => $family]))->assertOk();
            $sees ? $page->assertSee(self::NATIONAL) : $page->assertDontSee(self::NATIONAL)->assertDontSee(self::MOBILE);
            foreach ([self::NATIONAL, self::MOBILE] as $term) {
                $this->assertSame($sees ? 1 : 0, app(FamilyService::class)->totals([$city], $term)['households'], "{$role}: families search for {$term}");
            }
            $found = app(SearchService::class)->page($account, 'family', ['q' => self::NATIONAL])['total'];
            $this->assertSame($sees, $found > 0, "{$role}: the family search of the search page");
        }
    }

    public function test_the_field_screens_and_the_task_board_export_hide_the_mobile(): void
    {
        $project = DB::table('projects')->where('id', $this->project)->first();
        foreach (['data-entry' => self::MOBILE, 'monitoring' => '', 'financial' => ''] as $role => $shown) {
            $this->as($role);
            $this->assertSame($shown, app(VisitSupport::class)->people($project)->firstWhere('id', $this->person)->mobile, "{$role}: the visit forms");
        }
        foreach (['administrator' => true, 'monitoring' => false] as $role => $sees) {
            $account = $this->as($role);
            $body = '';
            foreach (['a', 'f'] as $kind) {
                [, $rows] = app(TaskBoardService::class)->exportRows($account, ['kind' => $kind]);
                $body .= json_encode(iterator_to_array($rows, false));
            }
            $this->assertSame($sees, str_contains($body, self::MOBILE), "{$role}: the task board export");
        }
    }

    public function test_the_change_lines_of_the_audit_log_hide_them_from_who_does_not_manage_people(): void
    {
        $city = (int) DB::table('people')->where('id', $this->person)->value('city_id');
        app(AccountAuditTrail::class)->record(null, 'people.updated', 'succeeded', $city, subjectType: 'person_entity', subjectId: $this->person,
            details: [['field' => 'mobile', 'before' => null, 'after' => self::MOBILE]]);
        // A custom grant: the log without the right to manage people (no role of the table is set up so).
        $guest = WebAccount::where('username', 'role.guest')->firstOrFail();
        app(AccountProvisioner::class)->grant($guest, $city, 'accounts.manage', 'test:audit');
        foreach (['administrator' => true, 'guest' => false] as $role => $sees) {
            $account = $this->as($role);
            $rows = app(AuditLogService::class)->web($account, ['city' => $city, 'area' => 'people'])['rows'];
            $this->assertSame($sees, str_contains(json_encode($rows->items()), self::MOBILE), "{$role}: the audit log");
        }
    }

    public function test_application_papers_are_for_data_entry_and_finance_papers_stay_complete(): void
    {
        foreach (self::OTHERS as $role) {
            $this->as($role);
            foreach (['applications.print', 'applications.file'] as $route) {
                $this->get(route($route, ['locale' => 'ar', 'project' => $this->project]))->assertForbidden();
            }
            $this->get(route('applications.paper', ['locale' => 'ar', 'project' => $this->project, 'paper' => 'audio-consent']))->assertForbidden();
        }
        $this->as('data-entry');
        $this->get(route('applications.print', ['locale' => 'ar', 'project' => $this->project]))->assertOk()->assertSee(self::NATIONAL);

        $this->as('financial');
        $this->get(route('applications.finance-paper', ['locale' => 'ar', 'project' => $this->project, 'paper' => 'promissory-note']))->assertOk()->assertSee(self::NATIONAL);
    }
}
