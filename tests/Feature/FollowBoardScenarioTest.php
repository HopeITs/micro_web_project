<?php

namespace Tests\Feature;

use App\Livewire\FollowBoardPage;
use App\Models\WebAccount;
use App\Services\FollowUp\FollowBoard;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        // A volunteer opens on their own files; the study steps are the columns and the next step is marked.
        $church = $this->step('رأي الطائفة');
        $page = Livewire::test(FollowBoardPage::class)->assertSet('tab', 'mine')->assertSeeHtml('data-file="'.$mine.'"')
            ->assertSeeHtml('data-step="'.$church.'" data-mark="next"');

        // A tick in the cell marks the step done and moves the next step on; a stale click (the page still showing "open") changes nothing.
        $page->call('toggle', $mine, $church, false)->assertSee(__('follow.saved'));
        $this->assertSame('done', DB::table('project_follow_steps')->where(['project_id' => $mine, 'follow_step_id' => $church])->value('status'));
        $page->assertSeeHtml('data-step="'.$church.'" data-mark="done"')->assertSeeHtml('data-step="'.$this->step('المفتاحيين').'" data-mark="next"');
        $page->call('toggle', $mine, $church, false)->assertSee(__('follow.board.stale'));
        $this->assertSame('done', DB::table('project_follow_steps')->where(['project_id' => $mine, 'follow_step_id' => $church])->value('status'));
        $page->call('toggle', $mine, $church, true);
        $this->assertSame('open', DB::table('project_follow_steps')->where(['project_id' => $mine, 'follow_step_id' => $church])->value('status'));

        // A step proved elsewhere (the decision) is never a button.
        $page->assertDontSeeHtml('wire:click="toggle('.$mine.', '.$this->step('قرار المشروع').',');
    }

    public function test_the_manager_sees_the_team_with_a_tile_per_volunteer_and_the_tabs(): void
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
        $this->assertSame([$stuck], array_column(array_filter($board->inTab($files, 'stuck', $manager->id), fn ($r) => in_array($r['id'], [$study, $stuck, $rejected], true)), 'id'));
        $this->assertContains($rejected, array_column($board->inTab($files, 'rejected', $manager->id), 'id'));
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
        // The volunteer's tile shows only their files.
        $page->call('pickVolunteer', (string) $volunteer->id)->assertSeeHtml('data-file="'.$study.'"')->assertDontSeeHtml('data-file="'.$accepted.'"');
        $page->call('selectTab', 'rejected')->assertSeeHtml('data-file="'.$rejected.'"')->assertDontSeeHtml('data-file="'.$study.'"')->assertSee(__('follow.desk.urgent'));
        // The phase buttons change the columns: the accepted file shows its price quote step.
        Livewire::test(FollowBoardPage::class)->call('selectPhase', 'accepted')->assertSeeHtml('data-step="'.$this->step('عرض السعر').'"');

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
