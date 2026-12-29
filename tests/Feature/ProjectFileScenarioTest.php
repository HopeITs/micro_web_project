<?php

namespace Tests\Feature;

use App\Livewire\FollowBoardPage;
use App\Livewire\ProjectFollowPath;
use App\Livewire\ProjectNextStep;
use App\Livewire\StepConfirm;
use App\Models\WebAccount;
use App\Services\FollowUp\FollowPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** X17.5: the project file as each role meets it: the next step with its one button, the phases, the steps that open their work, the loan, the tabs. */
class ProjectFileScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $used = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        foreach (['checklists', 'skills_tests', 'price_quotes', 'disbursement_requests', 'equipment_receipts', 'partnership_contracts', 'visits', 'me_visits', 'website_stories', 'attachments',
            'checklist_member_opinions', 'loans'] as $table) {
            DB::table($table)->update(['deleted_at' => now()]);
        }
        DB::table('projects')->update(['responsible_account_id' => null, 'project_subtype_id' => null, 'application_stage' => 'full']);
        DB::table('project_state_history')->update(['is_current' => false]);
        DB::table('project_follow_steps')->delete();
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function as(string $name): WebAccount
    {
        $account = $this->account($name);
        $this->actingAs($account);

        return $account;
    }

    private function step(string $proof): object
    {
        return DB::table('follow_steps')->where('proof', $proof)->first(['id', 'name_ar', 'name_en', 'sort_order']);
    }

    /** A project of Aleppo in a state; `$at`: every step of the path before this one is done. */
    private function project(string $state, ?string $at = null, int $days = 5): int
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'p.id')->whereNull('a.deleted_at'))->orderBy('p.id')->skip($this->used++)->first(['p.id', 'p.city_id']);
        $row = ['city_id' => $project->city_id, 'project_id' => $project->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('project_state_history')->insert($row + ['project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'), 'changed_on' => now()->subDays($days)->toDateString(), 'is_current' => true]);
        if ($at !== null) {
            foreach (DB::table('follow_steps')->where('is_active', true)->where('sort_order', '<', $this->step($at)->sort_order)->get() as $step) {
                DB::table('project_follow_steps')->insert($row + ['follow_step_id' => $step->id, 'status' => 'done', 'source' => 'manual', 'done_on' => now()->subDays(max(2, $days))->toDateString()]);
            }
            DB::table('projects')->where('id', $project->id)->update(['responsible_account_id' => $this->account('role.data-entry')->id]);
        }

        return (int) $project->id;
    }

    private function checklist(int $project, array $values = []): void
    {
        $row = DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->where('p.id', $project)->whereNull('a.deleted_at')->orderBy('a.id')->first(['p.city_id', 'a.person_id']);
        DB::table('checklists')->updateOrInsert(['project_id' => $project], $values + ['person_id' => $row->person_id, 'city_id' => $row->city_id, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function loan(int $project): void
    {
        $city = DB::table('projects')->where('id', $project)->value('city_id');
        $loan = DB::table('loans')->insertGetId(['city_id' => $city, 'project_id' => $project, 'currency' => 'SYP', 'amount' => 7654321, 'returned_amount' => 5000000, 'taken_on' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()]);
        // The last one is waived: neither paid, nor left, nor late.
        foreach ([[1234567, 3, true, null], [2345678, 2, false, null], [1419755, -1, false, null], [3111222, 4, false, 'waived']] as [$amount, $monthsAgo, $paid, $adjustment]) {
            DB::table('loan_installments')->insert(['adjustment' => $adjustment, 'city_id' => $city, 'loan_id' => $loan, 'amount' => $amount, 'due_on' => now()->subMonths($monthsAgo)->toDateString(), 'is_paid' => $paid, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function page(int $project, string $locale = 'ar'): string
    {
        return $this->get("/{$locale}/projects/{$project}")->assertOk()->getContent();
    }

    private function next(int $project): Testable
    {
        return Livewire::test(ProjectNextStep::class, ['projectId' => $project]);
    }

    private function path(int $project): Testable
    {
        return Livewire::test(ProjectFollowPath::class, ['projectId' => $project]);
    }

    public function test_every_state_says_what_is_next_or_that_nothing_is(): void
    {
        $this->as('role.administrator');

        $hold = $this->project('On Hold');
        $this->next($hold)->assertSee(__('project_file.next.complete_full'))->assertSee(__('lifecycle.next.actions.open_form'))->assertSeeHtml('/ar/applications/'.$hold.'/edit"');
        $waiting = $this->project('Waiting');
        $this->next($waiting)->assertSee(__('lifecycle.next.actions.open_checklist'))->assertSeeHtml('/ar/applications/'.$waiting.'/checklist"');

        // Under review: the step of the path by its own name, with whom and since the last done step, and the work on the button.
        $review = $this->project('Under Review', 'church_opinion', 4);
        $this->checklist($review);
        $this->next($review)->assertSeeHtml('<h2 id="pf-next-title">'.$this->step('church_opinion')->name_ar.'</h2>')->assertSee(__('follow.board.with', ['role' => __('admin.bundles.data-entry')]))
            ->assertSee(trans_choice('lifecycle.next.since', 4, ['days' => 4]))->assertSee(__('desk.work.church_opinion'))->assertSeeHtml('open-step');
        DB::table('project_follow_steps')->where('project_id', $review)->update(['done_on' => now()->toDateString()]);
        $this->next($review)->assertSee(__('lifecycle.next.today'));

        $decide = $this->project('Under Review', 'decision');
        $this->checklist($decide);
        $this->next($decide)->assertSee(__('project_file.next.decide'))->assertSee(__('desk.do.decide'))->assertSeeHtml('href="#lifecycle"');
        $choose = $this->project('Under Review');
        $this->checklist($choose);
        $this->next($choose)->assertSee(__('follow.board.act.choose'))->assertSeeHtml('href="#follow-path"');

        $accepted = $this->project('Accepted');
        $this->next($accepted)->assertSee(__('project_file.next.loan'))->assertSee(__('desk.do.loan'))->assertSeeHtml('/ar/applications/'.$accepted.'/finance"');
        $financed = $this->project('Financed', 'visit_opening');
        $this->next($financed)->assertSee($this->step('visit_opening')->name_ar)->assertSee(__('desk.work.visit_opening'))->assertSeeHtml('/ar/applications/'.$financed.'/visits');

        // Rejected: the applicant is told first; then, as for every ended file, one plain sentence with the state and its day.
        $rejected = $this->project('Rejected');
        $this->next($rejected)->assertSee($this->step('notified')->name_ar)->assertSee(__('desk.work.notified'))->assertSeeHtml('data-phase="study"');
        DB::table('project_follow_steps')->insert(['city_id' => DB::table('projects')->where('id', $rejected)->value('city_id'), 'project_id' => $rejected, 'follow_step_id' => $this->step('notified')->id,
            'status' => 'done', 'source' => 'manual', 'done_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $ended = [$rejected => 'Rejected', $this->project('Withdrew') => 'Withdrew', $this->project('Canceled') => 'Canceled', $this->project('Finished') => 'Finished', $this->project('Closed') => 'Closed'];
        foreach ($ended as $project => $state) {
            $name = DB::table('project_states')->where('name_en', $state)->value('name_ar');
            $this->next($project)->assertDontSee(__('hc.next_step'))->assertDontSeeHtml('data-next-do')->assertSee(__('project_file.ended', ['state' => $name, 'day' => now()->subDays(5)->toDateString()]))->assertSeeHtml('data-phase="financed"');
        }
        $this->next($rejected)->assertSee(__('project_file.phases.none'));
    }

    public function test_the_button_is_for_who_may_do_the_work_and_the_phases_for_who_sees_the_path(): void
    {
        $review = $this->project('Under Review', 'church_opinion');
        $this->checklist($review);
        $accepted = $this->project('Accepted');
        $decide = $this->project('Under Review', 'decision');
        $this->checklist($decide);
        // role => may do the step of data entry, record the loan, record the decision
        foreach (['administrator' => [true, true, true], 'data-entry' => [true, false, false], 'financial' => [false, true, false], 'legal' => [false, false, false], 'monitoring' => [false, false, false], 'media' => [false, false, false]] as $role => $may) {
            $this->as('role.'.$role);
            foreach ([$review, $accepted, $decide] as $i => $project) {
                $card = $this->next($project);
                $may[$i] ? $card->assertSeeHtml('data-next-do')->assertDontSee(__('project_file.see_steps')) : $card->assertDontSeeHtml('data-next-do')->assertSee(__('project_file.see_steps'));
            }
        }
        // Without tasks.view the next step stays, without phases, steps or a link to them; without applications.view there is no card at all.
        $guest = $this->as('role.guest');
        $html = $this->page($review);
        $this->assertStringContainsString('data-next-step', $html);
        foreach (['data-phase=', 'data-next-do', 'data-step=', 'href="#follow-path"', __('project_file.see_steps')] as $absent) {
            $this->assertStringNotContainsString($absent, $html, $absent);
        }
        DB::table('account_city_capabilities')->where('account_id', $guest->id)->where('capability', 'applications.view')->update(['revoked_at' => now()]);
        $this->assertStringNotContainsString('hc-pf-next', $this->page($review));
        DB::table('account_city_capabilities')->where('account_id', $guest->id)->update(['revoked_at' => now()]);
        $this->assertContains($this->get('/ar/projects/'.$review)->getStatusCode(), [403, 404]);
    }

    public function test_the_phases_count_as_the_follow_up_page_does(): void
    {
        $this->as('role.administrator');
        foreach ([[$this->project('Under Review', 'skills_test'), 'study'], [$this->project('Financed', 'visit_opening'), 'financed']] as [$project, $phase]) {
            $html = $this->next($project)->assertSeeHtml('data-phase="'.$phase.'"')->html();
            $this->assertSame(1, preg_match('#class="is-now"[^>]*data-phase="'.$phase.'" data-done="(\d+)" data-total="(\d+)"#', $html, $count));
            $this->assertGreaterThan(0, (int) $count[1]);
            Livewire::test(FollowBoardPage::class)->call('selectTab', 'team')->set('phase', $phase)
                ->assertSeeHtmlInOrder(['data-card="'.$project.'"', __('follow.board.in_phase', ['done' => $count[1], 'total' => $count[2], 'phase' => __('follow.phase.'.$phase)])]);
        }
        // The study of a funded file is complete: a tick, never colour alone.
        $this->next($project)->assertSeeHtml('class="is-done"')->assertSee(__('project_file.phases.done'));
    }

    public function test_a_step_is_recorded_and_confirmed_in_the_window(): void
    {
        $entry = $this->as('role.data-entry');
        $project = $this->project('Under Review', 'church_opinion');
        $this->checklist($project);
        $church = $this->step('church_opinion')->id;
        $position = DB::table('checklist_positions')->where('type', 'k')->value('id') ?? DB::table('checklist_positions')->insertGetId(['type' => 'k', 'name_ar' => 'كاهن', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('checklist_members')->insert(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'checklist_position_id' => $position, 'name_ar' => FollowPath::CHURCH_MEMBER, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        // The button of the next step and the row of the step open the same window; an empty record is refused and nothing is stored.
        $path = $this->path($project)->assertSeeHtml('wire:click="openStep('.$church.')"')->dispatch('open-step', step: $church)->assertSeeHtml('data-proof="church_opinion"');
        $path->call('saveProof')->assertHasErrors('proof.text')->assertNotDispatched('project-progress');
        $this->assertSame(0, DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $church)->count());
        $path->set('proofWin.data.text', 'موافقة')->call('saveProof')->assertHasNoErrors()->assertSeeHtml('data-proof-ask="church_opinion"')->assertDispatched('project-progress');

        // The record is there and only the answer is missing: asked in the card under the next step, so its own button gives way until "not yet".
        $this->next($project)->assertDontSeeHtml('data-next-do');
        Livewire::test(StepConfirm::class, ['projectId' => $project, 'cityId' => (int) DB::table('projects')->where('id', $project)->value('city_id')])->assertSeeHtml('data-ask-step="'.$church.'"')
            ->call('no', $church)->assertDispatched('project-progress');
        $this->next($project)->assertSeeHtml('data-next-do')->assertSee(__('follow.board.act.confirm'));

        $path->call('confirmStep')->assertSee(__('follow.saved'))->assertDontSeeHtml('data-proof-ask=');
        $this->assertSame(['done', $entry->id], array_values((array) DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $church)->first(['status', 'done_by_account_id'])));
        // A page that still shows the step open changes nothing, and a done step only opens its record: nothing is taken back here.
        $path->call('openStep', $church)->assertSee(__('follow.board.stale'))->assertDontSeeHtml('openStep('.$church.')');
        $this->assertSame('done', DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $church)->whereNull('deleted_at')->value('status'));
    }

    public function test_a_partial_record_says_what_is_missing(): void
    {
        $this->as('role.data-entry');
        $project = $this->project('Under Review', 'checklist_shop_visit');
        $this->checklist($project, ['has_project_visit' => 1, 'project_visit_date' => '2026-12-18', 'project_visitor_1_id' => null]);
        $shop = $this->step('checklist_shop_visit')->id;
        $missing = __('follow.partial', ['missing' => __('follow.missing.visitor')]);
        $this->next($project)->assertSee(__('follow.board.act.complete'))->assertSee($missing);
        $this->path($project)->assertSeeHtml('data-record="partial"')->assertSeeHtml('hc-pf-mark is-partial')->assertSee($missing)
            ->call('openStep', $shop)->assertSeeHtml('data-proof-missing')->assertSet('proofWin.data.date', '2026-12-18');
    }

    public function test_foreign_steps_and_missing_rights_are_refused(): void
    {
        $project = $this->project('Under Review', 'church_opinion');
        $this->checklist($project);
        $church = $this->step('church_opinion')->id;
        $this->as('role.administrator');
        $this->path($project)->call('openStep', 999999)->assertForbidden();
        // The decision is recorded with the state, never by a press.
        $decision = $this->step('decision')->id;
        $this->path($project)->call('openStep', $decision);
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $decision)->exists());

        // A financial account reads the steps but may not press one of data entry.
        $this->as('role.financial');
        $path = $this->path($project)->assertDontSeeHtml('openStep('.$church.')')->call('openStep', $church);
        $this->assertNull($path->effects['redirect'] ?? null);
        $path->assertDontSeeHtml('data-proof=');
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $church)->exists());
        $this->as('role.administrator');
        foreach (['proofStep' => ['project' => $project, 'step' => $church, 'ask' => true], 'projectId' => 1] as $locked => $value) {
            try {
                $this->path($project)->set($locked, $value);
                $this->fail('the browser changed '.$locked);
            } catch (CannotUpdateLockedPropertyException) {
            }
        }
    }

    /** @return array<string, ?string> the proof of a step => where its name leads: an address, "press", or null for plain text */
    private function targets(int $project): array
    {
        $out = [];
        foreach ($this->path($project)->viewData('steps') as $rows) {
            foreach ($rows as $row) {
                $out[$row['proof'] ?? $row['id']] = $row['go'] === null ? null : ($row['go']['href'] ?? 'press');
            }
        }

        return $out;
    }

    public function test_every_step_leads_to_its_record_or_is_plain_text(): void
    {
        $project = $this->project('Financed', 'visit_opening');
        $this->checklist($project);
        $base = url('/ar/applications/'.$project);

        $this->as('role.administrator');
        $targets = $this->targets($project);
        // Only a step ticked by hand has no record to open.
        $this->assertSame(['manual'], array_keys($targets, null, true));
        $this->assertSame([$base.'/edit', $base.'/edit', '#follow-path', '#lifecycle', '#attachments', '#story'], [$targets['zero_form'], $targets['full_form'], $targets['responsible'], $targets['decision'], $targets['attachment_legal'], $targets['website_story']]);
        // Done steps open their record too, on its own page.
        $this->assertStringStartsWith($base.'/checklist', $targets['church_opinion']);
        $this->assertStringStartsWith($base.'/purchases', $targets['price_quote']);
        $this->assertStringStartsWith($base.'/paper-data', $targets['contract']);
        $this->assertStringStartsWith($base.'/visits', $targets['visit_opening']);

        // The financial account: finance records and attachments, no form, no checklist, no purchases.
        $this->as('role.financial');
        $targets = $this->targets($project);
        foreach (['zero_form', 'responsible', 'church_opinion', 'price_quote'] as $proof) {
            $this->assertNull($targets[$proof], $proof);
        }
        $this->assertStringStartsWith($base.'/paper-data', $targets['contract']);
        // Every link that a role is given opens.
        foreach (['role.financial', 'role.legal', 'role.monitoring', 'role.data-entry'] as $name) {
            $this->as($name);
            foreach (array_unique(array_filter($this->targets($project), fn (?string $to) => $to !== null && str_starts_with($to, 'http'))) as $proof => $to) {
                $this->get($to)->assertOk();
            }
        }
    }

    public function test_the_loan_amount_is_for_all_and_paid_left_and_late_for_who_manages_finance(): void
    {
        $project = $this->project('Financed', 'visit_opening');
        $this->loan($project);
        $amounts = ['7,654,321', '1,234,567', '3,765,433', '2,345,678'];

        $this->as('role.financial');
        $html = $this->page($project);
        foreach ($amounts as $amount) {
            $this->assertSame(1, substr_count($html, $amount), $amount);
        }
        $this->assertStringContainsString(__('desk.do.payment'), $html);
        $this->assertStringContainsString('5,000,000', $html);
        $this->assertStringContainsString(__('project_page.tile.paid', ['percent' => 25]), $html);
        // Sees finance, does not manage it (MoneyAccess): the loan amount alone, nothing paid, left or late, no button.
        $this->as('role.legal');
        $html = $this->page($project);
        $this->assertStringContainsString($amounts[0], $html);
        foreach ([$amounts[1], $amounts[2], $amounts[3], 'data-attention="overdue"', __('project_file.loan.left'), __('project_file.loan.overdue_amount'), '5,000,000', 'hc-pf-of'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'role.legal · '.$absent);
        }
        $this->assertStringContainsString(__('project_file.loan.all'), $html);
        $this->assertStringNotContainsString(__('desk.do.payment'), $html);
        foreach (['role.data-entry', 'role.monitoring', 'role.media', 'role.logistics', 'role.guest'] as $name) {
            $this->as($name);
            $html = $this->page($project);
            $this->assertSame(1, substr_count($html, $amounts[0]), $name.' · the loan amount alone');
            foreach ([$amounts[1], $amounts[2], $amounts[3], '5,000,000', 'hc-pf-of', __('project_file.loan.left'), __('project_file.loan.all'), 'data-attention="overdue"', 'id="installments"', __('project_file.loan.overdue_amount')] as $absent) {
                $this->assertStringNotContainsString($absent, $html, $name.' · '.$absent);
            }
        }

        $this->assertStringNotContainsString('pf-loan-title', $this->page($this->project('Under Review')), 'nothing to tell, no card');

        // No loan yet: a quiet line, and the way to record it in the state that allows it.
        $this->as('role.financial');
        $none = $this->page($this->project('Under Review'));
        $this->assertStringContainsString(__('hc.no_loan'), $none);
        $this->assertStringNotContainsString(__('desk.do.loan'), $none);
        $this->assertStringContainsString(__('desk.do.loan'), $this->page($this->project('Accepted')));
    }

    public function test_the_page_keeps_every_old_address_in_both_languages(): void
    {
        $project = $this->project('Financed', 'visit_opening');
        $this->loan($project);
        $this->as('role.administrator');
        foreach (['ar', 'en'] as $locale) {
            $html = $this->page($project, $locale);
            foreach (['overview', 'progress', 'follow-path', 'lifecycle', 'attachments', 'papers', 'story', 'fp-responsible'] as $id) {
                $this->assertSame(1, substr_count($html, ' id="'.$id.'"'), $locale.' #'.$id);
            }
            $this->assertSame(1, substr_count($html, 'role="tablist"'));
            foreach (['overview', 'state', 'attachments', 'papers', 'story'] as $tab) {
                $this->assertStringContainsString('id="pj-tab-'.$tab.'"', $html);
                $this->assertStringContainsString('id="pj-panel-'.$tab.'"', $html);
            }
            $this->assertSame(1, substr_count($html, '<h1'));
            $this->assertStringNotContainsString('project_file.', $html);
            // One name for the page: the beneficiary; the three phases are all in it.
            foreach (['study', 'accepted', 'financed'] as $phase) {
                $this->assertStringContainsString('data-steps-of="'.$phase.'"', $html);
                $this->assertStringContainsString(e(__('project_file.steps.title.'.$phase, [], $locale)), $html);
            }
        }
        // Both listeners of the phase buttons reach the browser (Blade would swallow the short form).
        $this->assertSame(2, substr_count($html, 'x-on:show-phase.window='));
        // Without an applicant the project names its page.
        DB::table('project_applicants')->where('project_id', $project)->update(['deleted_at' => now()]);
        DB::table('projects')->where('id', $project)->update(['name' => 'مشروع بلا مقدم']);
        $html = $this->page($project);
        $this->assertMatchesRegularExpression('#<h1[^>]*>\s*مشروع بلا مقدم\s*</h1>#u', $html);
        $this->assertStringContainsString(__('project_page.no_applicant'), $html);
    }
}
