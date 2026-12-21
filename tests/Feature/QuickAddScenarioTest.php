<?php

namespace Tests\Feature;

use App\Livewire\ProjectPicker;
use App\Livewire\QuickAdd;
use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\ProjectNumberAllocator;
use App\Services\Search\GlobalSearch;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X7 T6 (owner request): "add loan and funding" in the Finance group and one general "add on a project" shortcut: search a project by
 * number or beneficiary name, then the writes this account may do on that project's city. The pickers only offer projects whose target
 * page the account may also open (applications.view + the view capability).
 */
class QuickAddScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function project(string $city): object
    {
        return DB::table('projects')->where('city_id', $this->city($city))->whereNull('deleted_at')->orderBy('id')->first();
    }

    private function number(object $project): string
    {
        return ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $project->city_id)->value('code'), (int) $project->project_number);
    }

    /** An account holding exactly these capabilities in one city (already past the first sign-in). */
    private function accountWith(string $username, string $city, array $capabilities): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:quick-add');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($capabilities as $capability) {
            app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:quick-add');
        }
        $account = $account->fresh();
        $this->actingAs($account);

        return $account;
    }

    public function test_the_strength_score_is_offered_right_after_the_checklist_to_writers_only(): void
    {
        $project = $this->project('DAM');
        $url = route('strength.show', ['locale' => app()->getLocale(), 'project' => $project->id]);
        $this->accountWith('qa.writer', 'DAM', ['projects.view', 'visits.view', 'visits.manage', 'assessments.view', 'assessments.manage']);
        $html = Livewire::test(QuickAdd::class)->set('term', $this->number($project))->call('choose', $project->id)
            ->assertSee(__('strength.entry.title'))->assertSee(__('strength.entry.hint'))->assertSee($url, false)->html();
        $this->assertLessThan(strpos($html, 'data-add="strength"'), strpos($html, 'data-add="checklist"'));

        $this->accountWith('qa.viewer', 'DAM', ['projects.view', 'applications.view', 'special_cases.view', 'special_cases.manage']);
        Livewire::test(QuickAdd::class)->set('term', $this->number($project))->call('choose', $project->id)
            ->assertDontSee(__('strength.entry.title'))->assertDontSee($url, false);
    }

    public function test_finance_account_sees_both_shortcuts_and_reaches_the_finance_page_of_a_searched_project(): void
    {
        $this->as('role.financial');
        $project = $this->project('DAM');
        $add = route('quick-add', ['locale' => 'ar']);
        $loan = route('finance.loans', ['locale' => 'ar']);
        $this->get('/ar')->assertOk()->assertSee($add, false)->assertSee($loan, false)->assertSee(__('hc.nav_quick_add', [], 'ar'))->assertSee(__('hc.nav_loans', [], 'ar'));
        $this->get('/en')->assertOk()->assertSee('Loans and instalments')->assertSee('Add on a project');

        $this->get('/ar/add?kind=finance')->assertOk()->assertSee(__('hc.qa.finance_title', [], 'ar'));
        $this->get('/en/add')->assertOk()->assertSee('Add on a project');

        // The finance form goes straight to the finance page of the project, found by number or by beneficiary name.
        $finance = route('finance.show', ['locale' => app()->getLocale(), 'project' => $project->id]);
        Livewire::test(QuickAdd::class, ['kind' => 'finance'])->set('term', $this->number($project))->assertSee($this->number($project))->assertSee($finance, false);
        $name = (string) DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('a.project_id', $project->id)->orderBy('a.id')->value('p.first_name');
        Livewire::test(QuickAdd::class, ['kind' => 'finance'])->set('term', $name)->assertSee($this->number($project));
        $this->get('/ar/applications/'.$project->id.'/finance')->assertOk();

        // The general page lists the actions of the chosen project, with no national number or mobile in the results.
        $page = Livewire::test(QuickAdd::class)->set('term', $this->number($project))->call('choose', $project->id)
            ->assertSee(__('hc.add_act.loan'))->assertSee(route('finance.show', ['locale' => app()->getLocale(), 'project' => $project->id]), false);
        $person = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('a.project_id', $project->id)->first(['p.national_number', 'p.mobile']);
        foreach (array_filter([$person->national_number ?? null, $person->mobile ?? null]) as $private) {
            $page->assertDontSee((string) $private);
        }
        Livewire::test(QuickAdd::class)->set('term', $name)->assertDontSee((string) ($person->national_number ?? 'zz-none'));

        // The payments page offers the same through the picker.
        $this->get('/ar/payments')->assertOk()->assertSee(__('hc.nav_add_loan', [], 'ar'));
    }

    public function test_a_view_only_account_sees_no_shortcut_and_gets_403(): void
    {
        $this->as('role.guest');
        $this->get('/ar')->assertOk()->assertDontSee(route('quick-add', ['locale' => 'ar']), false)->assertDontSee(route('finance.loans', ['locale' => 'ar']), false);
        $this->get('/ar/add')->assertForbidden();
        $this->get('/ar/add?kind=finance')->assertForbidden();
        // Monitoring may add visits, so it sees the general page but not the finance form.
        $this->as('role.monitoring');
        $this->get('/ar/add')->assertOk();
        $this->get('/ar/add?kind=finance')->assertForbidden();
        $this->get('/ar')->assertDontSee(route('quick-add', ['locale' => 'ar', 'kind' => 'finance']), false);
    }

    public function test_an_account_with_only_special_case_writes_sees_only_that_action(): void
    {
        $project = $this->project('DAM');
        $this->accountWith('qa.cases', 'DAM', ['projects.view', 'applications.view', 'special_cases.view', 'special_cases.manage']);
        $this->get('/ar')->assertSee(route('quick-add', ['locale' => 'ar']), false)->assertDontSee(route('quick-add', ['locale' => 'ar', 'kind' => 'finance']), false);
        $this->get('/ar/add')->assertOk();
        $this->get('/ar/add?kind=finance')->assertForbidden();

        $special = route('special-cases.project', ['locale' => app()->getLocale(), 'project' => $project->id, 'new' => 1]);
        Livewire::test(QuickAdd::class)->set('term', $this->number($project))->call('choose', $project->id)
            ->assertSee($special, false)->assertSee(__('hc.add_act.special_case'))
            ->assertDontSee(route('finance.show', ['locale' => app()->getLocale(), 'project' => $project->id]), false)
            ->assertDontSee(route('purchasing.show', ['locale' => app()->getLocale(), 'project' => $project->id]), false)
            ->assertDontSee(__('hc.add_act.loan'));
        // A project of a city where the account holds nothing cannot be chosen.
        $other = $this->project('HMS');
        Livewire::test(QuickAdd::class)->set('term', $this->number($other))->assertSee(__('hc.qa.none'))->call('choose', $other->id)->assertForbidden();
    }

    public function test_the_pickers_only_offer_projects_where_the_target_page_opens(): void
    {
        $project = $this->project('DAM');
        // The write grant alone is not enough: without applications.view and special_cases.view the page would be a 403.
        $this->accountWith('qa.half', 'DAM', ['projects.view', 'special_cases.manage', 'finance.manage']);
        $picker = fn (string $target, string $capability) => Livewire::test(ProjectPicker::class, ['target' => $target, 'capability' => $capability, 'label' => 'x'])->set('term', $this->number($project));
        $picker('special-cases.project', 'special_cases.manage')->assertSee(__('hc.picker_none'));
        $picker('finance.show', 'finance.manage')->assertSee(__('hc.picker_none'));
        $this->get('/ar/add')->assertForbidden();

        $this->accountWith('qa.full', 'DAM', ['projects.view', 'applications.view', 'special_cases.view', 'special_cases.manage', 'finance.view', 'finance.manage']);
        $picker('special-cases.project', 'special_cases.manage')->assertSee($this->number($project));
        $picker('finance.show', 'finance.manage')->assertSee($this->number($project));
    }

    public function test_ctrl_k_offers_the_two_commands_only_to_those_who_may_add(): void
    {
        $this->as('role.financial');
        $search = app(GlobalSearch::class);
        $titles = fn () => array_column($search->search(auth()->user(), 'add')['commands'], 'title');
        $this->assertContains(__('hc.cmd_add_loan'), $titles());
        $this->as('role.guest');
        $this->assertNotContains(__('hc.cmd_add_loan'), array_column($search->search(auth()->user(), 'add')['commands'], 'title'));
    }
}
