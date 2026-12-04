<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** X7 T1b: "what this stage needs" on the project page: items and done flags per stage, who sees it, and that no offered link is refused. */
class StageChecklistScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $city;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->city = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $this->project = (int) DB::table('projects')->where('city_id', $this->city)->where('application_stage', 'full')->whereNull('deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))->orderByDesc('id')->value('id');
        DB::table('project_tasks')->where('project_id', $this->project)->delete();
        DB::table('checklists')->where('project_id', $this->project)->delete();
        DB::table('project_scores')->where('project_id', $this->project)->delete();
        DB::table('attachments')->where('project_id', $this->project)->delete();
        DB::table('loans')->where('project_id', $this->project)->update(['deleted_at' => now()]);
    }

    private function signIn(string $name): WebAccount
    {
        Auth::guard()->logout();
        $this->flushSession();
        $account = WebAccount::where('username', $name)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function state(string $en): void
    {
        DB::table('project_state_history')->where('project_id', $this->project)->delete();
        DB::table('project_state_history')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'project_state_id' => (int) DB::table('project_states')->where('name_en', $en)->value('id'),
            'changed_on' => now()->subDays(3), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function task(string $type, bool $done): string
    {
        $definition = DB::table('task_definitions')->where('type', $type)->orderBy('sort_order')->first();
        DB::table('project_tasks')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'task_definition_id' => $definition->id, 'state' => $done ? 1 : 0,
            'task_date' => $done ? '2026-11-20 10:00:00' : null, 'created_at' => now(), 'updated_at' => now()]);

        return $definition->name_ar;
    }

    /** @return list<string> "key=done" in page order */
    private function needs(string $html): array
    {
        preg_match_all('#data-need="([a-z]+)" data-done="([01])"#', $html, $m);

        return array_map(fn ($k, $d) => $k.'='.$d, $m[1], $m[2]);
    }

    private function page(string $locale = 'ar'): string
    {
        return $this->get('/'.$locale.'/projects/'.$this->project)->assertOk()->getContent();
    }

    public function test_intake_lists_the_application_and_the_checklist(): void
    {
        $this->signIn('super.admin');
        $this->state('On Hold');
        DB::table('projects')->where('id', $this->project)->update(['application_stage' => 'preliminary']);
        $this->assertSame(['full=0', 'strength=0'], $this->needs($this->page()));

        DB::table('projects')->where('id', $this->project)->update(['application_stage' => 'full']);
        $this->assertSame(['full=1', 'strength=0'], $this->needs($this->page()));

        $this->state('Waiting');
        $this->assertSame(['checklist=0', 'strength=0'], $this->needs($this->page()));
        DB::table('checklists')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'person_id' => (int) DB::table('project_applicants')->where('project_id', $this->project)->value('person_id'), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['checklist=1', 'strength=0'], $this->needs($this->page()));
    }

    public function test_assessment_lists_the_checklist_the_study_tasks_and_their_dates(): void
    {
        $this->signIn('super.admin');
        $this->state('Under Review');
        $done = $this->task('a', true);
        $this->assertSame(['checklist=0', 'task=1', 'strength=0'], $this->needs($html = $this->page()));
        $this->assertStringContainsString($done, $html);
        $this->assertStringContainsString('2026-11-20', $html);
    }

    public function test_funding_and_followup_list_donor_loan_instalments_and_clearance(): void
    {
        $this->signIn('super.admin');
        $this->state('Accepted');
        DB::table('projects')->where('id', $this->project)->update(['donor_id' => null]);
        $this->assertSame(['donor=0', 'loan=0', 'strength=0'], $this->needs($this->page()));

        $donor = DB::table('donors')->insertGetId(['name_ar' => 'مانح', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('projects')->where('id', $this->project)->update(['donor_id' => $donor]);
        $loan = DB::table('loans')->insertGetId(['city_id' => $this->city, 'project_id' => $this->project, 'currency' => 'SYP', 'amount' => 1000000, 'taken_on' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[now()->subMonths(2), true], [now()->subMonth(), false], [now()->addMonth(), false]] as [$due, $paid]) {
            DB::table('loan_installments')->insert(['city_id' => $this->city, 'loan_id' => $loan, 'amount' => 100000, 'due_on' => $due->toDateString(), 'is_paid' => $paid, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame(['donor=1', 'loan=1', 'strength=0'], $this->needs($html = $this->page()));
        $this->assertStringContainsString('1,000,000', $html);

        $this->state('Financed');
        $this->task('f', false);
        $this->assertSame(['task=0', 'instalments=0', 'clearance=0'], $this->needs($html = $this->page()));
        $this->assertStringContainsString('1 من 3', strip_tags($html));

        $type = (int) DB::table('attachment_types')->where('name_en', 'Clearance')->value('id');
        DB::table('attachments')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'attachment_type_id' => $type, 'original_name' => 'c.pdf', 'stored_path' => 'x/c.pdf', 'extension' => 'pdf', 'legacy_source' => 'file', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['task=0', 'instalments=0', 'clearance=1'], $this->needs($this->page()));
    }

    public function test_the_strength_reminder_shows_before_funding_until_an_assessment_exists_and_never_after(): void
    {
        $this->signIn('super.admin');
        $link = '/ar/projects/'.$this->project.'/strength';
        // The page also has a strength tile; only the line in "what this stage needs" is judged.
        $line = function (string $html): string {
            preg_match('#<li[^>]*data-need="strength".*?</li>#s', $html, $m);

            return $m[0] ?? '';
        };
        foreach (['On Hold', 'Waiting', 'Under Review', 'Accepted'] as $state) {
            $this->state($state);
            $html = $this->page();
            $this->assertContains('strength=0', $this->needs($html), $state);
            $this->assertStringContainsString($link, $line($html), $state);
        }
        // A reader who may not write sees the plain line, no link.
        $this->signIn('role.guest');
        $html = $this->page();
        $this->assertContains('strength=0', $this->needs($html));
        $this->assertStringNotContainsString($link, $line($html));
        $this->signIn('super.admin');

        $this->state('Waiting');
        DB::table('project_strength_assessments')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'lock_version' => 1, 'rules_version' => (string) config('strength.rules_version'),
            'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => 'USD', 'annual_rent' => '1200', 'setup_cost' => '3000', 'monthly_operating' => '200',
            'monthly_salaries' => '100', 'monthly_revenue' => '1000', 'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple', 'license' => 'have_or_no_need',
            'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0', 'created_at' => now(), 'updated_at' => now()]);
        $html = $this->page();
        $this->assertContains('strength=1', $this->needs($html));
        $this->assertStringNotContainsString($link, $line($html));

        DB::table('project_strength_assessments')->where('project_id', $this->project)->delete();
        $this->state('Financed');
        $this->assertStringNotContainsString('data-need="strength"', $this->page());
    }

    public function test_stopped_and_closed_projects_show_nothing_and_amounts_follow_finance_view(): void
    {
        $this->signIn('super.admin');
        foreach (['Rejected', 'Withdrew', 'Canceled', 'Finished', 'Closed', 'Delayed'] as $state) {
            $this->state($state);
            $this->assertStringNotContainsString('data-needs', $this->page(), $state);
        }
        $this->state('Accepted');
        DB::table('loans')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'currency' => 'SYP', 'amount' => 1234567, 'taken_on' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (array_keys(AccessRoles::ROLES) as $role) {
            $account = $this->signIn('role.'.$role);
            $access = app(AccountAccess::class);
            $html = $this->page();
            $this->assertSame($access->check($account, $this->city, 'applications.view'), str_contains($html, 'data-needs'), $role);
            if (str_contains($html, 'data-needs')) {
                $this->assertSame($access->check($account, $this->city, 'finance.view'), str_contains($html, '1,234,567'), $role.' amount');
            }
        }
    }

    public function test_no_offered_link_is_refused_for_any_role(): void
    {
        foreach (['Waiting', 'Under Review', 'Accepted', 'Financed', 'On Hold'] as $state) {
            $this->state($state);
            $this->task('a', false);
            $this->task('f', false);
            foreach (array_keys(AccessRoles::ROLES) as $role) {
                $this->signIn('role.'.$role);
                $html = $this->page();
                if (! preg_match('#<section class="hc-pj-needs".*?</section>#s', $html, $box)) {
                    continue;
                }
                preg_match_all('#href="([^"]+)"#', $box[0], $links);
                foreach ($links[1] as $href) {
                    if (! str_starts_with($href, '#')) {
                        $this->get($href)->assertOk();
                    }
                }
            }
            DB::table('project_tasks')->where('project_id', $this->project)->delete();
        }
    }
}
