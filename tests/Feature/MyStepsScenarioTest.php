<?php

namespace Tests\Feature;

use App\Livewire\FollowBoardPage;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\MySteps;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** X17.1.5 (owner, 28 Dec 2026): "my steps" and "all files" of the project follow-up page — what waits for whom, and counts that equal what they open. */
class MyStepsScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $used = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        foreach (['checklists', 'skills_tests', 'price_quotes', 'disbursement_requests', 'equipment_receipts', 'partnership_contracts', 'visits', 'me_visits', 'website_stories', 'attachments', 'checklist_member_opinions'] as $table) {
            DB::table($table)->update(['deleted_at' => now()]);
        }
        // Only the files a test makes are followed.
        DB::table('projects')->update(['responsible_account_id' => null, 'project_subtype_id' => null]);
        DB::table('project_state_history')->update(['is_current' => false]);
        DB::table('project_follow_steps')->delete();
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function step(string $proof): int
    {
        return (int) DB::table('follow_steps')->where('proof', $proof)->value('id');
    }

    /** A file that stands at the step of the proof: every step before it is done. */
    private function fileAt(string $proof, ?int $responsible = null, int $days = 3, ?string $state = null, string $city = 'ALP'): int
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', $city)->whereNull('p.deleted_at')->orderBy('p.id')->skip($this->used++)->first(['p.id', 'p.city_id']);
        $steps = DB::table('follow_steps')->where('is_active', true)->orderBy('sort_order')->get();
        $state ??= ['study' => 'Under Review', 'accepted' => 'Accepted', 'financed' => 'Financed'][$steps->firstWhere('proof', $proof)->phase];
        $row = ['city_id' => $project->city_id, 'project_id' => $project->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('project_state_history')->insert($row + ['project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'), 'changed_on' => now()->subDays($days)->toDateString(), 'is_current' => true]);
        foreach ($steps as $s) {
            if ($s->proof === $proof) {
                break;
            }
            DB::table('project_follow_steps')->insert($row + ['follow_step_id' => $s->id, 'status' => 'done', 'source' => 'seeded']);
        }
        DB::table('projects')->where('id', $project->id)->update(['responsible_account_id' => $responsible]);

        return (int) $project->id;
    }

    /** @return list<int> */
    private function mine(string $name): array
    {
        AccountAccess::forget();
        $ids = array_column(app(MySteps::class)->rows($this->account($name)), 'id');
        sort($ids);

        return $ids;
    }

    /** Every file the page lists now, over all its pages. @return list<int> */
    private function listed(Testable $page): array
    {
        $ids = [];
        for ($n = 1; $n <= $page->viewData('pages'); $n++) {
            array_push($ids, ...array_column($page->call('gotoPage', $n)->viewData('rows'), 'id'));
        }
        sort($ids);

        return $ids;
    }

    public function test_each_role_sees_the_files_that_wait_for_it(): void
    {
        $church = $this->fileAt('church_opinion');
        $responsible = $this->fileAt('responsible');
        $decision = $this->fileAt('decision');
        $told = $this->fileAt('notified');
        $lawyer = $this->fileAt('manual');
        $quote = $this->fileAt('price_quote');
        $order = $this->fileAt('disbursement');
        $handover = $this->fileAt('equipment_receipt');
        $visit = $this->fileAt('visit_opening');
        $english = $this->fileAt('website_english', $this->account('role.data-entry')->id);

        $expected = [
            'role.administrator' => [$responsible, $decision, $told, $quote, $handover],
            // The steps without a role belong to whoever may write their record; what the website says waits for nobody, not even the volunteer.
            'role.data-entry' => [$church, $told, $quote, $handover],
            'role.legal' => [$lawyer, $quote, $handover],
            'role.logistics' => [$quote, $handover],
            'role.financial' => [$order],
            'role.monitoring' => [$visit],
            'role.communication' => [], 'role.media' => [], 'role.guest' => [], 'role.national_viewer' => [],
        ];
        foreach ($expected as $name => $files) {
            sort($files);
            $this->assertSame($files, $this->mine($name), $name);
        }
        $this->assertContains($english, array_column(app(FollowBoard::class)->files($this->account('role.data-entry'), []), 'id'), 'still followed');

        // The responsible volunteer carries out the steps of other roles too, but neither chooses the volunteer nor takes the decision.
        $volunteer = $this->account('role.communication')->id;
        DB::table('projects')->whereIn('id', [$church, $visit, $decision])->update(['responsible_account_id' => $volunteer]);
        $this->assertSame(collect([$church, $visit])->sort()->values()->all(), $this->mine('role.communication'));
        // A viewer named on a file still may not act.
        DB::table('projects')->where('id', $lawyer)->update(['responsible_account_id' => $this->account('role.national_viewer')->id]);
        $this->assertSame([], $this->mine('role.national_viewer'));
        $this->assertFalse(app(MySteps::class)->canAct($this->account('role.national_viewer')));
        $this->assertTrue(app(MySteps::class)->canAct($this->account('role.media')));
    }

    public function test_the_order_the_groups_and_the_action_of_each_file(): void
    {
        $old = $this->fileAt('checklist_shop_visit', days: 30);
        $new = $this->fileAt('checklist_shop_visit', days: 2);
        $church = $this->fileAt('church_opinion', days: 40);
        // A rejected file waits for its message whatever study step is open.
        $rejected = $this->fileAt('church_opinion', days: 1, state: 'Rejected');
        $entry = $this->account('role.data-entry');
        $my = app(MySteps::class);
        $rows = $my->rows($entry);
        $this->assertSame([$rejected, $church, $old, $new], array_column($rows, 'id'));
        $groups = $my->groups($rows);
        $this->assertSame([[$this->step('notified'), 1, 1], [$this->step('church_opinion'), 1, 40], [$this->step('checklist_shop_visit'), 2, 30]],
            array_map(fn ($g) => [$g['id'], count($g['rows']), $g['longest']], $groups));

        // The button says what is needed: nothing recorded, a partial record, a complete one, a step by hand, and the two set elsewhere.
        $person = fn (int $id) => DB::table('project_applicants')->where('project_id', $id)->orderBy('id')->value('person_id');
        DB::table('checklists')->updateOrInsert(['project_id' => $old], ['person_id' => $person($old), 'city_id' => $rows[0]['city_id'], 'project_visit_date' => now()->toDateString(), 'project_visitor_1_id' => null, 'deleted_at' => null]);
        $contract = $this->fileAt('contract');
        DB::table('partnership_contracts')->insert(['city_id' => $rows[0]['city_id'], 'project_id' => $contract, 'signed_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $at = [$new => 'fill', $old => 'complete', $contract => 'confirm', $this->fileAt('manual') => 'tick', $this->fileAt('responsible') => 'choose', $this->fileAt('decision') => 'decide'];
        $files = collect(app(FollowBoard::class)->files($entry, []))->keyBy('id');
        foreach ($at as $id => $key) {
            $this->assertSame(['key' => $key, 'label' => __('follow.board.act.'.$key)], $my->action($entry, $files[$id]));
            $this->assertTrue(trans()->has('follow.board.act.'.$key, 'en', false));
        }

        // On the page: the partial record says what it lacks, the button opens the same window, and a finished step leaves the list.
        $this->actingAs($entry);
        $page = Livewire::test(FollowBoardPage::class)->assertSet('tab', 'mine')->assertSee(__('follow.partial', ['missing' => __('follow.missing.visitor')]))
            ->assertSee(__('follow.board.longest', ['since' => 'منذ 40 يوماً']))->call('toggle', $new, $this->step('checklist_shop_visit'), false)->assertSeeHtml('data-proof="checklist_shop_visit"');
        $this->assertSame(0, DB::table('project_follow_steps')->where('follow_step_id', $this->step('checklist_shop_visit'))->where('project_id', $new)->count());
        $page->call('closeProof');
        $this->actingAs($this->account('role.legal'));
        Livewire::test(FollowBoardPage::class)->assertSeeHtml('data-act="confirm"')->call('toggle', $contract, $this->step('contract'), false)->assertSeeHtml('data-proof-ask="contract"')
            ->call('confirmStep')->assertSee(__('follow.saved'))->assertDontSeeHtml('data-act="confirm"');
    }

    public function test_every_role_starts_on_its_steps_but_the_manager_and_the_viewer(): void
    {
        $this->fileAt('responsible');
        $start = ['role.administrator' => 'team', 'role.national_viewer' => 'team', 'role.financial' => 'mine', 'role.legal' => 'mine', 'role.logistics' => 'mine', 'role.data-entry' => 'mine', 'role.monitoring' => 'mine', 'role.media' => 'mine'];
        foreach ($start as $name => $tab) {
            $this->actingAs($this->account($name));
            $page = Livewire::test(FollowBoardPage::class)->assertSet('tab', $tab);
            $tab === 'mine' && $page->assertSee(__('follow.board.empty.mine'));
        }

        // The viewer has no "my steps", also from an old address, and presses nothing.
        $viewer = $this->account('role.national_viewer');
        $file = $this->fileAt('manual');
        $this->actingAs($viewer);
        Livewire::withQueryParams(['tab' => 'mine', 'phase' => 'accepted'])->test(FollowBoardPage::class)->assertSet('tab', 'team')->assertDontSeeHtml('data-tab="mine"')
            ->assertSeeHtml('data-file="'.$file.'"')->assertDontSeeHtml('wire:click="toggle(')->call('selectTab', 'mine')->assertSet('tab', 'team')
            ->call('toggle', $file, $this->step('manual'), false)->assertForbidden();
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $file)->where('follow_step_id', $this->step('manual'))->exists());
    }

    public function test_every_count_opens_as_many_files(): void
    {
        $volunteer = $this->account('role.monitoring')->id;
        foreach (['church_opinion', 'church_opinion', 'decision', 'contract', 'manual', 'visit_opening', 'equipment_receipt', 'website_story'] as $i => $proof) {
            $this->fileAt($proof, $i % 2 ? $volunteer : null, $i * 5);
        }
        for ($i = 0; $i < 7; $i++) {
            $this->fileAt('responsible', null, 20);
        }
        $rejected = $this->fileAt('notified', $volunteer, 20, 'Rejected');
        $this->actingAs($this->account('role.administrator'));
        $page = Livewire::test(FollowBoardPage::class);
        $all = app(FollowBoard::class)->files($this->account('role.administrator'), []);
        $this->assertCount(16, $all);
        $this->assertSame(16, $page->viewData('tabs')['team']['count']);
        $this->assertSame(16, array_sum($page->viewData('phases')));

        foreach ($page->viewData('phases') as $phase => $count) {
            $page->call('selectPhase', $phase);
            $this->assertCount($count, $this->listed($page), $phase);
            $elsewhere = $page->viewData('elsewhere');
            $this->assertSame($count, array_sum(array_column($page->viewData('columns'), 'here')));
            foreach (array_filter($page->viewData('columns'), fn ($c) => $c->here > 0) as $column) {
                $page->call('pickStep', $column->id)->assertSet('step', (string) $column->id);
                $this->assertCount($column->here, $this->listed($page), $column->label);
                $page->call('pickStep', $column->id)->assertSet('step', '');
            }
            $page->call('showOthers', true);
            $this->assertCount($elsewhere, $this->listed($page));
            $page->call('showOthers', false);
        }
        foreach (['stuck', 'rejected'] as $tab) {
            $count = $page->call('selectTab', 'team')->viewData($tab);
            $this->assertGreaterThan(0, $count);
            $page->call('selectTab', $tab)->assertSeeHtml('data-chip="tab"');
            $this->assertSame($count, array_sum($page->viewData('phases')));
            $this->assertNotSame([], $page->viewData('rows'), 'the condition opens on its files');
        }
        $page->call('selectTab', 'team');
        foreach (['team', 'mine'] as $tab) {
            foreach ($page->call('selectTab', $tab)->viewData('volunteers') as $v) {
                $page->call('togglePick', 'responsible', $v['id'])->assertSeeHtml('data-chip="responsible-'.$v['id'].'"');
                $this->assertSame($v['files'], $page->viewData('tabs')[$tab]['count'], $v['name']);
                $page->call('togglePick', 'responsible', $v['id']);
            }
        }
        // My steps: five rows of a step, then the rest; the number beside the menu item is the number of the list.
        $group = fn () => collect($page->viewData('groups'))->firstWhere('id', $this->step('responsible'));
        $this->assertSame([7, 5], [$group()['total'], count($group()['rows'])]);
        $page->assertSee(__('follow.board.rest', ['n' => 2]))->call('openGroup', $this->step('responsible'));
        $this->assertCount(7, $group()['rows']);
        $admin = $this->account('role.administrator');
        $this->assertSame($page->viewData('tabs')['mine']['count'], app(MySteps::class)->cachedCount($admin));
        $this->assertSame(array_sum(array_column($page->viewData('groups'), 'total')), $page->viewData('tabs')['mine']['count']);

        // A filtered list does not change the remembered number; a change by the account forgets it.
        $page->call('togglePick', 'responsible', (string) $volunteer);
        $this->assertSame(10, app(MySteps::class)->cachedCount($admin));
        app(FollowPath::class)->assign($admin, $rejected, null);
        $this->assertNull(app(MySteps::class)->cachedCount($admin));
        app(MySteps::class)->remember($admin, 4);
        app(FollowPath::class)->set($admin, collect($all)->firstWhere('at.proof', 'manual')['id'], $this->step('manual'), 'done');
        $this->assertNull(app(MySteps::class)->cachedCount($admin));
    }

    public function test_old_addresses_keep_their_meaning_and_a_step_opens_its_phase(): void
    {
        $me = $this->account('role.data-entry');
        $mine = $this->fileAt('church_opinion', $me->id);
        $waiting = $this->fileAt('visit_opening', $me->id, 20);
        $other = $this->fileAt('contract', null, 20);
        $this->actingAs($me);
        $at = fn (array $query) => Livewire::withQueryParams($query)->test(FollowBoardPage::class);

        $at(['tab' => 'mine'])->assertSet('tab', 'mine')->assertSeeHtml('data-file="'.$mine.'"');
        $at(['tab' => 'team', 'phase' => 'accepted'])->assertSet('phase', 'accepted')->assertSeeHtml('data-file="'.$other.'"')->assertDontSeeHtml('data-file="'.$mine.'"');
        // Without a phase the condition opens where its files stand.
        $at(['tab' => 'stuck'])->assertSet('phase', 'accepted')->assertSeeHtml('data-file="'.$other.'"')->assertSeeHtml('data-chip="tab"');
        $at(['tab' => 'rejected'])->assertSee(__('follow.board.empty.files'));
        // "My files": also those that wait for someone else now.
        $page = $at(['tab' => 'team', 'responsible' => [(string) $me->id]])->assertSee(__('follow.board.my_files'));
        $this->assertSame(['study' => 1, 'accepted' => 0, 'financed' => 1], $page->viewData('phases'));
        $this->assertSame((string) $me->id, $page->viewData('volunteers')[0]['id']);
        $at(['tab' => 'team', 'state' => ['Financed']])->assertSeeHtml('data-file="'.$waiting.'"')->assertSeeHtml('data-chip="state-Financed"');

        $step = $this->step('contract');
        $at(['step' => (string) $step])->assertSet('tab', 'team')->assertSet('phase', 'accepted')->assertSeeHtml('data-file="'.$other.'"')->assertSeeHtml('data-chip="step"');
        $at(['step' => 'x', 'tab' => 'nothing', 'phase' => 'nothing'])->assertSet('tab', 'mine')->assertSet('step', '');
        $this->get('/en/follow?tab=team&step='.$step)->assertOk()->assertSee('Standing at')->assertSee('All files');
    }

    public function test_the_cities_and_the_excel_file_follow_the_view(): void
    {
        $here = $this->fileAt('disbursement');
        $church = $this->fileAt('church_opinion');
        $this->used = 0;
        $there = $this->fileAt('disbursement', city: 'HMS');
        $account = $this->account('role.financial');
        $homs = (int) DB::table('cities')->where('code', 'HMS')->value('id');
        $this->assertSame(collect([$here, $there])->sort()->values()->all(), $this->mine('role.financial'));
        app(AccessRoles::class)->revoke($account, $homs, 'financial', 'test');
        $this->assertSame([$here], $this->mine('role.financial'));

        $this->actingAs($account);
        $page = Livewire::test(FollowBoardPage::class)->assertDontSeeHtml('data-file="'.$there.'"')->call('toggleCity', $homs);
        $this->assertSame(1, $page->viewData('tabs')['mine']['count'], 'a city of others gives nothing');
        $number = fn (int $id) => (string) DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $id)->selectRaw("c.code || '-' || p.project_number as n")->value('n');
        $page = Livewire::test(FollowBoardPage::class);
        $this->assertSame(1, $page->viewData('exportCount'));
        $this->assertSame([$number($here)], $this->excel($page));
        $page->call('selectTab', 'team');
        $this->assertSame(2, $page->viewData('exportCount'));
        $this->assertEqualsCanonicalizing([$number($here), $number($church)], $this->excel($page));
        $this->assertSame([$number($church)], $this->excel($page->call('pickStep', $this->step('church_opinion'))));
    }

    /** @return list<string> the project numbers in the Excel file of the page as it is */
    private function excel(Testable $page): array
    {
        $path = tempnam(sys_get_temp_dir(), 'fw').'.xlsx';
        file_put_contents($path, $this->get($page->call('exportTable', 'xlsx')->effects['redirect'])->assertOk()->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = (string) $row->toArray()[0];
            }
            break;
        }
        $reader->close();
        unlink($path);

        return array_slice($rows, 1);
    }

    public function test_more_files_cost_no_more_queries(): void
    {
        $this->actingAs($this->account('role.administrator'));
        $count = function () {
            AccountAccess::forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(FollowBoardPage::class);

            return count(DB::getQueryLog());
        };
        $this->fileAt('responsible');
        $this->fileAt('church_opinion', $this->account('role.monitoring')->id);
        $count();
        $few = $count();
        for ($i = 0; $i < 12; $i++) {
            $this->fileAt('church_opinion', $this->account('role.monitoring')->id);
        }
        $this->assertSame($few, $count());
    }
}
