<?php

namespace Tests\Feature;

use App\Livewire\FollowBoardPage;
use App\Models\WebAccount;
use App\Services\Agenda\ActivityProof;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\FollowPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.1b: the "project follow-up" page — the team's files with their steps on one screen, for the volunteer and the manager. */
class FollowBoardScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function project(string $state, int $skip, string $changed = '2026-12-01'): int
    {
        $id = (int) DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->skip($skip)->value('p.id');
        DB::table('project_state_history')->where('project_id', $id)->update(['is_current' => false]);
        DB::table('project_state_history')->insert([
            'city_id' => DB::table('projects')->where('id', $id)->value('city_id'), 'project_id' => $id, 'project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'),
            'changed_on' => $changed, 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('projects')->where('id', $id)->update(['responsible_account_id' => null, 'project_subtype_id' => null]);
        foreach (['checklists', 'skills_tests', 'price_quotes', 'disbursement_requests', 'equipment_receipts', 'partnership_contracts', 'visits', 'website_stories', 'attachments'] as $table) {
            DB::table($table)->where('project_id', $id)->update(['deleted_at' => now()]);
        }

        return $id;
    }

    private function step(string $nameAr): int
    {
        return (int) DB::table('follow_steps')->where('name_ar', $nameAr)->value('id');
    }

    public function test_the_volunteer_follows_and_ticks_their_files_in_the_grid(): void
    {
        $volunteer = $this->account('role.data-entry');
        $mine = $this->project('Under Review', 0, now()->subDays(3)->toDateString());
        DB::table('projects')->where('id', $mine)->update(['responsible_account_id' => $volunteer->id]);

        $this->actingAs($volunteer);
        $this->get('/ar/follow')->assertOk()->assertSee(__('follow.board.title'))->assertSeeLivewire(FollowBoardPage::class);
        $this->get('/ar')->assertSeeHtml('/ar/follow"');

        // A volunteer opens on their own steps, one button per file; in all files the study steps are the columns and the next step is marked.
        $church = $this->step('رأي الطائفة');
        $page = Livewire::test(FollowBoardPage::class)->assertSet('tab', 'mine')->assertSeeHtml('data-group="'.$church.'"')->assertSeeHtml('data-file="'.$mine.'"')->assertSee(__('follow.board.act.fill'))
            ->call('selectTab', 'team')->assertSeeHtml('data-step="'.$church.'" data-mark="next"');
        // Beside the name: the step it waits at, with whom, and for how long; red only over 14 days.
        $page->assertSeeHtml('data-now="'.$church.'"')->assertSee(__('follow.board.with', ['role' => __('admin.bundles.data-entry')]))->assertSeeHtmlInOrder(['data-file="'.$mine.'"', '<td class="hc-fw-since"', 'data-since="3"']);
        DB::table('project_state_history')->where('project_id', $mine)->where('is_current', true)->update(['changed_on' => now()->subDays(20)->toDateString()]);
        Livewire::test(FollowBoardPage::class)->call('selectTab', 'team')->assertSeeHtmlInOrder(['data-file="'.$mine.'"', '<td class="hc-fw-since hc-fw-late"', 'data-since="20"']);
        DB::table('project_state_history')->where('project_id', $mine)->where('is_current', true)->update(['changed_on' => now()->subDays(3)->toDateString()]);

        // Pressing the step opens the small form of its record and stores nothing; an empty form is refused; over the saved record the same window asks whether the step is done.
        $this->church($mine);
        $page->call('toggle', $mine, $church, false)->assertSeeHtml('data-proof="church_opinion"')->assertSee(__('follow.proof.save'))->assertDontSee(__('follow.saved'));
        $page->call('saveProof')->assertHasErrors('proof.text')->assertSeeHtml('data-proof="church_opinion"');
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $mine)->exists());
        $page->set('proofWin.data.text', 'الطائفة موافقة')->call('saveProof')->assertHasNoErrors()->assertDontSeeHtml('data-proof=')
            ->assertSeeHtml('data-proof-ask="church_opinion"')->assertSee(__('follow.ask.question', ['record' => __('agenda.proof.labels.church_opinion')]));
        // «No» stores nothing: the step keeps waiting, and pressing it asks again.
        $page->call('leaveStep')->assertSee(__('follow.ask.left'))->assertDontSeeHtml('data-proof-ask=')->assertSeeHtml('data-step="'.$church.'" data-mark="ask"')->assertSee(__('follow.awaiting'));
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $mine)->exists());
        $page->call('toggle', $mine, $church, false)->assertSeeHtml('data-proof-ask="church_opinion"')->call('confirmStep')->assertSee(__('follow.saved'))->assertDontSeeHtml('data-proof-ask=');
        $this->assertSame(['done', 'auto', $volunteer->id], array_values((array) DB::table('project_follow_steps')->where('project_id', $mine)->first(['status', 'source', 'done_by_account_id'])));
        // A stale click (the page still showing "open") changes nothing.
        $page->assertSeeHtml('data-step="'.$church.'" data-mark="done"')->assertSeeHtml('data-step="'.$this->step('المفتاحيين').'" data-mark="next"');
        $page->call('toggle', $mine, $church, false)->assertSee(__('follow.board.stale'));
        $page->call('toggle', $mine, $church, true)->assertSeeHtml('data-step="'.$church.'" data-mark="ask"');
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $mine)->whereNull('deleted_at')->exists());

        // The record is still there: the next press asks again, and the removed row is used again.
        $page->call('toggle', $mine, $church, false)->assertSeeHtml('data-proof-ask=')->call('confirmStep')->assertSeeHtml('data-step="'.$church.'" data-mark="done"');
        $this->assertSame(1, DB::table('project_follow_steps')->where('project_id', $mine)->count());

        // A record that misses a part opens the window with what it holds and says what is missing; completing it keeps the rest.
        $shop = $this->step('زيارة المحل');
        $other = (int) DB::table('checklist_members as m')->join('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')->where('p.type', 't')
            ->where('m.city_id', DB::table('projects')->where('id', $mine)->value('city_id'))->where('m.is_active', true)->value('m.id');
        // A visitor of the list is an account of the site.
        DB::table('checklist_members')->where('id', $other)->update(['account_id' => $this->account('role.monitoring')->id]);
        DB::table('checklists')->updateOrInsert(['project_id' => $mine], ['person_id' => DB::table('project_applicants')->where('project_id', $mine)->orderBy('id')->value('person_id'), 'city_id' => DB::table('projects')->where('id', $mine)->value('city_id'),
            'has_project_visit' => 1, 'project_visit_date' => '2026-12-18', 'project_visit_note' => 'ملاحظة محفوظة', 'project_visitor_1_id' => null, 'deleted_at' => null]);
        $page->call('$refresh')->assertSeeHtml('data-step="'.$shop.'" data-mark="partial"')->call('toggle', $mine, $shop, false)->assertSeeHtml('data-proof-missing')
            ->assertSee(__('follow.proof.partial', ['missing' => __('follow.missing.visitor')]))->assertSet('proofWin.data.date', '2026-12-18')->assertSet('proofWin.data.text', 'ملاحظة محفوظة')
            ->call('saveProof')->assertHasErrors('proof.visitor_1')->set('proofWin.data.date', now()->addDay()->toDateString())->set('proofWin.data.visitor_1', (string) $other)
            ->call('saveProof')->assertHasErrors('proof.date')->set('proofWin.data.date', '2026-12-18')->call('saveProof')->assertHasNoErrors()->assertSeeHtml('data-proof-ask=')->call('closeProof');
        $this->assertSame(['ملاحظة محفوظة', $other], array_values((array) DB::table('checklists')->where('project_id', $mine)->whereNull('deleted_at')->first(['project_visit_note', 'project_visitor_1_id'])));

        // The committee date, over a stored «not done» of before: it changes nothing any more.
        $committee = $this->step('اللجنة الأولى');
        DB::table('project_follow_steps')->insert(['city_id' => DB::table('projects')->where('id', $mine)->value('city_id'), 'project_id' => $mine, 'follow_step_id' => $committee, 'status' => 'open',
            'done_by_account_id' => $volunteer->id, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $page->call('toggle', $mine, $committee, false)->assertSeeHtml('data-proof="team_meeting"')->set('proofWin.data.date', '2026-12-20')->call('saveProof')->assertHasNoErrors()
            ->assertSeeHtml('data-step="'.$committee.'" data-mark="ask"')->call('confirmStep')->assertSeeHtml('data-step="'.$committee.'" data-mark="done"');
        $this->assertSame('2026-12-20', substr((string) DB::table('checklists')->where('project_id', $mine)->whereNull('deleted_at')->value('team_date'), 0, 10));

        // The pressed step is kept by the server only.
        try {
            $page->set('proofStep', ['project' => $mine, 'step' => $church, 'ask' => true]);
            $this->fail('the browser changed the pressed step');
        } catch (CannotUpdateLockedPropertyException) {
        }

        // A step proved elsewhere (the decision) is never a button.
        $page->assertDontSeeHtml('wire:click="toggle('.$mine.', '.$this->step('قرار المشروع').',');
    }

    private function church(int $project): void
    {
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        $position = DB::table('checklist_positions')->where('type', 'k')->value('id') ?? DB::table('checklist_positions')->insertGetId(['type' => 'k', 'name_ar' => 'كاهن', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('checklist_members')->insert(['city_id' => $city, 'checklist_position_id' => $position, 'name_ar' => FollowPath::CHURCH_MEMBER, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_step_without_its_record_is_never_done_on_the_page(): void
    {
        $file = $this->project('Accepted', 0, now()->subDays(1)->toDateString());
        $this->actingAs($this->account('role.administrator'));
        // The file still stands at the first study step: it is among the files of other phases.
        $page = Livewire::test(FollowBoardPage::class)->call('selectPhase', 'accepted')->call('showOthers', true);

        // A record with its own page: the window says it is missing and links to the page, in both languages.
        $quote = $this->step('عرض السعر');
        $page->call('toggle', $file, $quote, false)->assertSeeHtml('data-proof="price_quote"')->assertSee(__('follow.proof.intro_page', ['record' => __('agenda.proof.labels.price_quote')]))
            ->assertSeeHtml('data-proof-link')->assertDontSeeHtml('data-proof-save')->call('closeProof')->assertDontSeeHtml('data-proof=');
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $file)->exists());

        // The lawyer's check has no record: it is ticked by hand.
        $lawyer = $this->step('كشف المحامي');
        $page->call('toggle', $file, $lawyer, false)->assertSee(__('follow.saved'))->assertDontSeeHtml('data-proof=')->assertDontSee(__('follow.board.untick_no_record'));
        $this->assertSame('done', DB::table('project_follow_steps')->where(['project_id' => $file, 'follow_step_id' => $lawyer])->value('status'));

        // A tick of the old board without a record stays done, and undoing it asks first.
        $contract = $this->step('توقيع العقد');
        DB::table('project_follow_steps')->insert(['city_id' => DB::table('projects')->where('id', $file)->value('city_id'), 'project_id' => $file, 'follow_step_id' => $contract, 'status' => 'done', 'source' => 'seeded', 'created_at' => now(), 'updated_at' => now()]);
        $page->call('$refresh')->assertSeeHtml('data-step="'.$contract.'" data-mark="done"')->assertSee(__('follow.board.untick_no_record'));

        // Every step that has a record has its name in both languages, and a page or a form to fill it.
        foreach (DB::table('follow_steps')->whereNotIn('proof', ['manual', 'responsible', 'decision'])->pluck('proof') as $proof) {
            $this->assertTrue(trans()->has('agenda.proof.labels.'.$proof, 'ar') && trans()->has('agenda.proof.labels.'.$proof, 'en'), $proof);
            $this->assertTrue(in_array($proof, ActivityProof::INLINE, true) || isset(ActivityProof::PAGES[$proof]), $proof);
        }

        // Who may tick the step but not change the checklist sees the message, not the form.
        $lawyerAccount = $this->account('role.legal');
        DB::table('projects')->where('id', $file)->update(['responsible_account_id' => $lawyerAccount->id]);
        $this->actingAs($lawyerAccount);
        Livewire::test(FollowBoardPage::class)->call('toggle', $file, $this->step('اللجنة الأولى'), false)->assertSeeHtml('data-proof="team_meeting"')
            ->assertSee(__('follow.proof.no_right'))->assertDontSeeHtml('data-proof-save');
    }

    public function test_the_manager_sees_all_files_with_the_volunteers_and_the_conditions(): void
    {
        $volunteer = $this->account('role.data-entry');
        $study = $this->project('Under Review', 0, now()->subDays(2)->toDateString());
        $stuck = $this->project('Under Review', 1, now()->subDays(40)->toDateString());
        $rejected = $this->project('Rejected', 2, now()->subDays(1)->toDateString());
        $accepted = $this->project('Accepted', 3, now()->subDays(1)->toDateString());
        DB::table('projects')->whereIn('id', [$study, $stuck, $rejected])->update(['responsible_account_id' => $volunteer->id]);

        $manager = $this->account('role.administrator');
        $this->actingAs($manager);
        $board = app(FollowBoard::class);
        $files = $board->files($manager, []);
        $ids = array_column($files, 'id');
        foreach ([$study, $stuck, $rejected, $accepted] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertSame([$stuck], array_column(array_filter($board->inTab($files, 'stuck'), fn ($r) => in_array($r['id'], [$study, $stuck, $rejected], true)), 'id'));
        $this->assertContains($rejected, array_column($board->inTab($files, 'rejected'), 'id'));
        $this->assertTrue($files[0]['urgent'], 'a rejection waiting for its message comes first');
        // An old rejection nobody works on stays out; with a responsible volunteer it comes back.
        $old = $this->project('Rejected', 4, now()->subDays(FollowBoard::RECENT_DAYS + 30)->toDateString());
        $this->assertNotContains($old, array_column($board->files($manager, []), 'id'));
        DB::table('projects')->where('id', $old)->update(['responsible_account_id' => $volunteer->id]);
        $this->assertContains($old, array_column($board->files($manager, []), 'id'));
        DB::table('projects')->where('id', $old)->update(['responsible_account_id' => null]);

        $page = Livewire::test(FollowBoardPage::class)->assertSet('tab', 'team')
            ->assertSeeHtml('data-volunteer="'.$volunteer->id.'"')->assertSeeHtml('data-volunteer="0"')->assertSee($volunteer->username)
            ->set('state', ['Accepted'])->assertSeeHtml('data-file="'.$accepted.'"')->set('state', []);
        // Choosing the volunteer shows only their files, with a chip to take it back.
        $page->call('togglePick', 'responsible', (string) $volunteer->id)->assertSeeHtml('data-chip="responsible-'.$volunteer->id.'"')->assertSeeHtml('data-file="'.$study.'"')->assertDontSeeHtml('data-file="'.$accepted.'"');
        $page->call('selectTab', 'rejected')->assertSeeHtml('data-file="'.$rejected.'"')->assertDontSeeHtml('data-file="'.$study.'"')->assertSee(__('follow.board.told_tag'))->assertSeeHtml('data-chip="tab"');
        // The phase buttons change the columns: the accepted file shows its price quote step.
        Livewire::test(FollowBoardPage::class)->call('selectPhase', 'accepted')->call('showOthers', true)->assertSeeHtml('data-step="'.$this->step('عرض السعر').'"');

        // The Excel file holds the team's files with a column per step.
        $page = Livewire::test(FollowBoardPage::class)->call('exportTable', 'xlsx');
        $this->get($page->effects['redirect'])->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_an_account_without_the_follow_up_may_not_open_it_and_the_desk_links_to_it(): void
    {
        $this->actingAs($this->account('role.guest'));
        $this->get('/ar/follow')->assertForbidden();
        $this->get('/ar')->assertDontSeeHtml('/ar/follow"');

        $this->actingAs($this->account('role.administrator'));
        $this->get('/ar')->assertOk();
        $this->get('/en/follow')->assertOk()->assertSee('Project follow-up');
    }
}
