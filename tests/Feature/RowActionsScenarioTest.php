<?php

namespace Tests\Feature;

use App\Livewire\AgendaPage;
use App\Livewire\Concerns\ActsOnRows;
use App\Livewire\PaymentSchedule;
use App\Livewire\PlanPage;
use App\Livewire\QueuePage;
use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use App\Services\Finance\PaymentScheduleService;
use App\Services\FollowUp\FollowPath;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** X17.3.6: one action on several rows with undo (agenda, lawyer's queue, logistics queue), and the calendar of the instalments and the lawyer's queue. */
class RowActionsScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    /** An accepted project of Aleppo without a contract. @return array{0: int, 1: string, 2: int} id, number, city */
    private function project(int $skip = 0): array
    {
        $p = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->skip($skip)->first(['p.id', 'p.project_number', 'p.city_id']);
        DB::table('partnership_contracts')->where('project_id', $p->id)->update(['deleted_at' => now()]);
        DB::table('disbursement_requests')->where('project_id', $p->id)->update(['deleted_at' => now()]);
        DB::table('project_follow_steps')->where('project_id', $p->id)->delete();
        DB::table('project_state_history')->where('project_id', $p->id)->update(['is_current' => false]);
        DB::table('project_state_history')->insert(['city_id' => $p->city_id, 'project_id' => $p->id, 'project_state_id' => DB::table('project_states')->where('name_en', 'Accepted')->value('id'),
            'changed_on' => now()->toDateString(), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);

        return [(int) $p->id, 'ALP-'.$p->project_number, (int) $p->city_id];
    }

    private function kind(string $name): int
    {
        return (int) DB::table('activity_kinds')->where('name_ar', $name)->value('id');
    }

    private function meeting(WebAccount $by, string $status = 'scheduled', array $more = []): int
    {
        return app(Agenda::class)->save($by, $more + ['kind_id' => $this->kind('اجتماع'), 'on_date' => now()->toDateString(), 'starts_at' => '09:00', 'place' => 'المكتب', 'result' => 'نتيجة سابقة',
            'city_id' => (int) DB::table('cities')->where('code', 'ALP')->value('id'), 'team' => [$by->id], 'status' => $status])['id'];
    }

    private function stepStatus(int $project, string $step): string
    {
        return collect(app(FollowPath::class)->paths(DB::table('projects')->where('id', $project)->get())[$project]['steps'])->firstWhere('name_ar', $step)['status'];
    }

    private function events(string $type): int
    {
        return DB::table('account_audit_events')->where('event_type', $type)->where('outcome', 'succeeded')->count();
    }

    /** @param  list<int>  $ids */
    private function pick(Testable $page, array $ids): Testable
    {
        return $page->set('picked', array_map('strval', $ids));
    }

    private function fits(Testable $page): array
    {
        return $page->call('pickedFigures')->effects['returns'][0];
    }

    public function test_meetings_are_marked_done_together_and_taken_back(): void
    {
        $me = $this->account('role.data-entry');
        $this->actingAs($me);
        [$project] = $this->project();
        $open = [$this->meeting($me), $this->meeting($me, 'in_progress'), $this->meeting($me, 'delayed')];
        $canceled = $this->meeting($me, 'canceled');
        $visit = $this->meeting($me, more: ['kind_id' => $this->kind('زيارة منزل'), 'project_id' => $project]);
        DB::table('checklists')->where('project_id', $project)->update(['deleted_at' => now()]);
        $check = $this->meeting($me, more: ['kind_id' => $this->kind('كشف محامي'), 'project_id' => $project]);
        $committee = $this->meeting($me, more: ['kind_id' => $this->kind('اللجنة الأولى'), 'project_id' => $project]);
        $saved = $this->events('agenda.saved');

        $page = Livewire::test(AgendaPage::class)->call('show', 'list')->assertSeeHtml('data-picked-action="done"');
        $this->pick($page, [...$open, $canceled, $visit, $check, $committee]);
        $this->assertSame(['done' => 3], $this->fits($page));
        $page->call('actOnPicked', 'done')->assertHasNoErrors()->assertSet('picked', [])->assertSeeHtml('data-undo')
            ->assertSee(__('row_actions.done', ['action' => __('agenda.mark_done'), 'n' => 3]))->assertSee(__('row_actions.left_n', ['n' => 4]))
            ->assertSee(__('row_actions.left.state'))->assertSee(__('row_actions.left.queue'))->assertSee(__('row_actions.left.committee'))
            ->assertSee(__('row_actions.left.record', ['record' => __('agenda.proof.labels.checklist_home_visit')]));
        $this->assertSame(['done', 'done', 'done'], DB::table('activities')->whereIn('id', $open)->orderBy('id')->pluck('status')->all());
        $this->assertSame(['canceled', 'scheduled', 'scheduled', 'scheduled'], DB::table('activities')->whereIn('id', [$canceled, $visit, $check, $committee])->orderBy('id')->pluck('status')->all());
        $this->assertSame($saved + 3, $this->events('agenda.saved'), 'one log line for each changed row');

        // Someone changes one of them before the undo: that one stays, the others go back to the state each had.
        $this->travel(1)->minutes();
        DB::table('activities')->where('id', $open[1])->update(['place' => 'قاعة أخرى', 'updated_at' => now()]);
        $page->call('undoActed')->assertSee(__('row_actions.undone', ['action' => __('agenda.mark_done'), 'n' => 2]))->assertSee(__('row_actions.changed_since'))->assertDontSeeHtml('data-undo');
        $this->assertSame(['scheduled', 'done', 'delayed'], DB::table('activities')->whereIn('id', $open)->orderBy('id')->pluck('status')->all());
        $this->assertSame('نتيجة سابقة', DB::table('activities')->where('id', $open[0])->value('result'));
        $this->assertSame([$me->id], DB::table('activity_assignees')->where('activity_id', $open[0])->pluck('account_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame($saved + 5, $this->events('agenda.saved'));
        $page->call('undoActed'); // once only
        $this->assertSame($saved + 5, $this->events('agenda.saved'));
        $page->call('dismissActed')->assertDontSeeHtml('data-acted');
    }

    public function test_only_who_may_change_an_activity_marks_it(): void
    {
        $me = $this->account('role.data-entry');
        $manager = $this->account('role.administrator');
        [$mine, $theirs] = [$this->meeting($me), $this->meeting($manager)];
        $this->actingAs($me);
        $page = Livewire::test(AgendaPage::class)->call('selectTab', 'team')->call('show', 'list');
        $this->pick($page, [$mine, $theirs])->call('actOnPicked', 'done')->assertSee(__('row_actions.left.no_right'));
        $this->assertSame(['done', 'scheduled'], DB::table('activities')->whereIn('id', [$mine, $theirs])->orderBy('id')->pluck('status')->all());

        // A reader may take the ticked rows to Excel, but has no action on them, and calling one is refused.
        $this->actingAs($this->account('role.national_viewer'));
        $reader = Livewire::test(AgendaPage::class)->call('selectTab', 'team')->call('show', 'list')->assertSeeHtml('data-picked-action="excel"')->assertDontSeeHtml('data-picked-action="done"');
        $this->pick($reader, [$theirs])->call('actOnPicked', 'done')->assertForbidden();
        $this->assertSame('scheduled', DB::table('activities')->where('id', $theirs)->value('status'));
    }

    public function test_an_activity_with_its_record_answers_the_step_and_the_undo_takes_the_answer_back(): void
    {
        $manager = $this->account('role.administrator');
        $this->actingAs($manager);
        [$project, , $city] = $this->project();
        DB::table('checklists')->where('project_id', $project)->update(['deleted_at' => now()]);
        $id = $this->meeting($manager, more: ['kind_id' => $this->kind('اللجنة الثانية'), 'project_id' => $project]);
        $visit = $this->meeting($manager, more: ['kind_id' => $this->kind('زيارة منزل'), 'project_id' => $project]);
        $page = Livewire::test(AgendaPage::class)->call('show', 'list');
        // The record is written elsewhere while the page is open.
        $member = DB::table('checklist_members')->where('city_id', $city)->value('id');
        DB::table('checklists')->insert(['city_id' => $city, 'project_id' => $project, 'person_id' => DB::table('project_applicants')->where('project_id', $project)->value('person_id'),
            'home_visit_date' => now()->toDateString(), 'home_visitor_1_id' => $member, 'committee_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->pick($page, [$id, $visit])->call('actOnPicked', 'done')->assertSee(__('row_actions.left.committee'));
        $this->assertSame(['scheduled', 'done'], DB::table('activities')->whereIn('id', [$id, $visit])->orderBy('id')->pluck('status')->all());
        $this->assertSame('done', $this->stepStatus($project, 'زيارة المنزل'));
        $page->call('undoActed');
        $this->assertSame('scheduled', DB::table('activities')->where('id', $visit)->value('status'));
        $this->assertSame('open', $this->stepStatus($project, 'زيارة المنزل'));
        // Opening the agenda or the plan again does not mark it by itself; another activity with a complete record still is.
        $other = $this->meeting($manager, more: ['kind_id' => $this->kind('زيارة منزل'), 'project_id' => $project]);
        DB::table('activities')->where('id', $other)->update(['status' => 'scheduled']);
        Livewire::test(AgendaPage::class);
        Livewire::test(PlanPage::class);
        $this->assertSame(['scheduled', 'done'], DB::table('activities')->whereIn('id', [$visit, $other])->orderBy('id')->pluck('status')->all());
        // A person may still mark it done.
        $this->pick(Livewire::test(AgendaPage::class)->call('show', 'list'), [$visit])->call('actOnPicked', 'done');
        $this->assertSame('done', DB::table('activities')->where('id', $visit)->value('status'));
    }

    public function test_the_lawyer_marks_rows_done_and_takes_them_back_with_their_activity_and_step(): void
    {
        $manager = $this->account('role.administrator');
        [$first, , $city] = $this->project(0);
        [$second, $secondNumber] = $this->project(1);
        [$third, $thirdNumber] = $this->project(2);
        // A signed contract planned in the agenda, a contract without its record, a check whose step someone had marked, a clearance.
        $activity = $this->meeting($manager, more: ['kind_id' => $this->kind('توقيع العقد'), 'project_id' => $first]);
        $contract = (int) DB::table('legal_queue_items')->where('project_id', $first)->value('id');
        DB::table('partnership_contracts')->insert(['city_id' => $city, 'project_id' => $first, 'signed_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $lawyer = $this->account('role.legal');
        $queue = app(LegalQueue::class);
        $unsigned = $queue->add($lawyer, $second, 'contract', now()->toDateString(), null, null);
        $clearance = $queue->add($lawyer, $second, 'clearance', now()->toDateString(), null, null);
        $check = $queue->add($lawyer, $third, 'inspection', null, null, null);
        $done = $queue->add($lawyer, $third, 'booking', now()->toDateString(), null, null);
        $step = (int) DB::table('follow_steps')->where('name_ar', 'كشف المحامي')->value('id');
        $before = ['status' => 'done', 'done_on' => '2026-01-05', 'done_by_account_id' => $manager->id, 'source' => 'manual', 'note' => 'سجله المدير', 'deleted_at' => null];
        DB::table('project_follow_steps')->insert($before + ['city_id' => $city, 'project_id' => $third, 'follow_step_id' => $step, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($lawyer);
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal']);
        $this->pick($page, [$contract, $unsigned, $clearance, $check, $done]);
        $this->assertSame(['done' => 4], $this->fits($page));
        // One of them is done by a colleague between the tick and the press.
        $queue->done($manager, $done);
        $events = $this->events('legal_queue.done');
        $page->call('actOnPicked', 'done')->assertSee(__('row_actions.done', ['action' => __('queues.legal.done'), 'n' => 3]))->assertSee(__('row_actions.left_n', ['n' => 2]))
            ->assertSee($secondNumber)->assertSee(__('row_actions.left.record', ['record' => __('agenda.proof.labels.contract')]))->assertSee($thirdNumber)->assertSee(__('row_actions.left.state'));
        $this->assertSame($events + 3, $this->events('legal_queue.done'));
        $this->assertNull(DB::table('legal_queue_items')->where('id', $unsigned)->value('done_on'));
        $this->assertSame('done', DB::table('activities')->where('id', $activity)->value('status'));
        $this->assertSame('done', $this->stepStatus($first, 'توقيع العقد'));

        $page->call('undoActed')->assertSee(__('row_actions.undone', ['action' => __('queues.legal.done'), 'n' => 3]))->assertDontSeeHtml('data-acted-left');
        $this->assertSame(0, DB::table('legal_queue_items')->whereIn('id', [$contract, $clearance, $check])->whereNotNull('done_on')->count());
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $done)->value('done_on'), 'the colleague’s row stays done');
        $this->assertSame(['scheduled', 'نتيجة سابقة'], array_values((array) DB::table('activities')->where('id', $activity)->first(['status', 'result'])));
        $this->assertSame('open', $this->stepStatus($first, 'توقيع العقد'));
        $this->assertEquals($before, (array) DB::table('project_follow_steps')->where('project_id', $third)->where('follow_step_id', $step)->first(array_keys($before)), 'the answer that was there is back as it was');
        $this->assertSame(3, $this->events('legal_queue.undone'));
        $this->assertSame(5, DB::table('legal_queue_items')->whereNull('deleted_at')->count(), 'no second row');
    }

    public function test_an_activity_changed_after_done_keeps_its_row_done(): void
    {
        $manager = $this->account('role.administrator');
        [$project] = $this->project();
        $activity = $this->meeting($manager, more: ['kind_id' => $this->kind('كشف محامي'), 'project_id' => $project]);
        $row = (int) DB::table('legal_queue_items')->where('project_id', $project)->value('id');
        $this->actingAs($this->account('role.legal'));
        $page = $this->pick(Livewire::test(QueuePage::class, ['queue' => 'legal']), [$row])->call('actOnPicked', 'done');
        DB::table('activities')->where('id', $activity)->update(['result' => 'كتبها غيره']);
        $page->call('undoActed')->assertSee(__('queues.legal.undo_changed'));
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $row)->value('done_on'));
        $this->assertSame(['done', 'كتبها غيره'], array_values((array) DB::table('activities')->where('id', $activity)->first(['status', 'result'])));
        $this->assertSame(0, $this->events('legal_queue.undone'));
    }

    public function test_logistics_gives_the_first_tick_together_and_takes_it_back_until_the_manager_decides(): void
    {
        $manager = $this->account('role.administrator');
        $queue = app(LogisticsQueue::class);
        [$a, $b, $c] = array_map(fn ($i) => $queue->add($manager, $this->project($i)[0]), [0, 1, 2]);
        $logistics = $this->account('role.logistics');
        $queue->tickLogistics($logistics, $c);
        $this->actingAs($logistics);
        $page = Livewire::test(QueuePage::class, ['queue' => 'logistics'])->assertSeeHtml('data-picked-action="tick1"')->assertDontSeeHtml('data-look=');
        $this->pick($page, [$a, $b, $c]);
        $this->assertSame(['tick1' => 2], $this->fits($page));
        $page->call('actOnPicked', 'tick1')->assertSee(__('row_actions.done', ['action' => __('queues.logistics.tick1_do'), 'n' => 2]))->assertSee(__('row_actions.left.state'));
        $this->assertSame(3, $this->events('logistics_queue.ticked'));
        // The manager's decision on one of them stands: only the other goes back.
        DB::table('logistics_queue_items')->where('id', $b)->update(['team_done_on' => now()->toDateString(), 'team_done_by_account_id' => $manager->id]);
        $page->call('undoActed')->assertSee(__('row_actions.undone', ['action' => __('queues.logistics.tick1_do'), 'n' => 1]))->assertSee(__('row_actions.changed_since'));
        $this->assertSame([null, now()->toDateString(), now()->toDateString()], DB::table('logistics_queue_items')->whereIn('id', [$a, $b, $c])->orderBy('id')->pluck('logistics_done_on')->map(fn ($d) => $d === null ? null : substr($d, 0, 10))->all());
        $this->assertSame(1, $this->events('logistics_queue.unticked'));
        $this->assertThrows(fn () => $queue->untickLogistics($logistics, $b), HttpException::class);
        $this->assertThrows(fn () => $queue->tickTeam($manager, $a, ['final_amount' => '10', 'currency' => 'USD']));
    }

    public function test_a_right_taken_away_leaves_the_rows_and_logs_the_refusal(): void
    {
        [$project, , $city] = $this->project();
        $lawyer = $this->account('role.legal');
        $row = app(LegalQueue::class)->add($lawyer, $project, 'clearance', null, null, null);
        $this->actingAs($lawyer);
        $page = $this->pick(Livewire::test(QueuePage::class, ['queue' => 'legal']), [$row]);
        $page->call('actOnPicked', 'done');
        DB::table('account_city_capabilities')->where('account_id', $lawyer->id)->where('capability', 'legal_queue.manage')->where('city_id', $city)->delete();
        app()->forgetScopedInstances();
        $page->call('undoActed')->assertSee(__('row_actions.left.no_right'));
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $row)->value('done_on'));
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'access.denied')->count());
        $this->assertSame(0, $this->events('legal_queue.undone'));
    }

    public function test_undo_is_for_the_same_person_and_a_short_time(): void
    {
        $manager = $this->account('role.administrator');
        $lawyer = $this->account('role.legal');
        $rows = array_map(fn ($i) => app(LegalQueue::class)->add($lawyer, $this->project($i)[0], 'clearance', null, null, null), [0, 1]);
        $this->actingAs($lawyer);
        $page = $this->pick(Livewire::test(QueuePage::class, ['queue' => 'legal']), [$rows[0]])->call('actOnPicked', 'done');
        $this->actingAs($manager);
        $page->call('undoActed')->assertHasErrors('picked')->assertSee(__('row_actions.undo_late'));
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $rows[0])->value('done_on'));

        $this->actingAs($lawyer);
        $page = $this->pick(Livewire::test(QueuePage::class, ['queue' => 'legal']), [$rows[1]])->call('actOnPicked', 'done');
        $this->travel(QueuePage::UNDO_MINUTES + 1)->minutes();
        $page->call('undoActed')->assertHasErrors('picked');
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $rows[1])->value('done_on'));
    }

    public function test_at_most_a_hundred_rows_and_the_ticks_belong_to_their_conditions(): void
    {
        [$project, , $city] = $this->project();
        $row = ['city_id' => $city, 'project_id' => $project, 'kind' => 'booking', 'scheduled_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('legal_queue_items')->insert(array_fill(0, 101, $row));
        $ids = DB::table('legal_queue_items')->pluck('id')->all();
        $this->assertSame(100, QueuePage::MAX_ACTED);
        $this->assertContains(ActsOnRows::class, class_uses(QueuePage::class));
        $this->actingAs($this->account('role.legal'));
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->call('pickAllRows')->assertSet('picked', []);
        $this->pick($page, $ids)->call('actOnPicked', 'done')->assertHasErrors('picked')->assertSee(__('row_actions.too_many', ['max' => 100]));
        $this->assertSame(0, DB::table('legal_queue_items')->whereNotNull('done_on')->count());

        DB::table('legal_queue_items')->where('id', $ids[0])->update(['kind' => 'clearance']);
        $page->call('togglePick', 'kind', 'booking')->assertSet('picked', [])->call('pickAllRows');
        $this->assertCount(100, $page->get('picked'));
        $page->set('q', 'x')->assertSet('picked', []);
        $page->set('q', '')->call('pickAllRows')->call('actOnPicked', 'done')->assertSee(__('row_actions.done', ['action' => __('queues.legal.done'), 'n' => 100]));
        $this->assertSame(100, DB::table('legal_queue_items')->whereNotNull('done_on')->count());
        // What is not a row id is ignored, and nothing picked does nothing.
        $this->pick($page, [])->set('picked', ['1 or 1=1', '-4'])->call('actOnPicked', 'done');
        $this->assertSame(100, DB::table('legal_queue_items')->whereNotNull('done_on')->count());
    }

    public function test_the_lawyers_queue_on_a_calendar_equals_its_list(): void
    {
        $lawyer = $this->account('role.legal');
        $queue = app(LegalQueue::class);
        $day = now()->toDateString();
        $next = now()->addMonthNoOverflow()->startOfMonth()->toDateString();
        foreach ([[0, 'booking', $day], [1, 'clearance', $day], [2, 'booking', now()->endOfMonth()->toDateString()], [3, 'booking', $next], [4, 'booking', null]] as [$i, $kind, $date]) {
            $queue->add($lawyer, $this->project($i)[0], $kind, $date, null, null);
        }
        $this->actingAs($lawyer);
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->assertSeeHtml('data-look="cal"')->assertDontSeeHtml('data-day=')->call('setLook', 'cal')
            ->assertSeeHtml('data-month-count="3"')->assertSeeHtml('data-undated');
        $listed = fn (string $month) => count(array_filter($page->viewData('rows'), fn ($r) => str_starts_with((string) $r['scheduled_on'], $month)));
        $this->assertSame($listed(now()->format('Y-m')), $page->viewData('calendar')['total']);
        $this->assertCount(2, $page->viewData('shown'));
        $page->call('pickDay', now()->endOfMonth()->toDateString())->assertSet('calDay', now()->endOfMonth()->toDateString());
        $this->assertCount(1, $page->viewData('shown'));
        $page->call('pickAllRows');
        $this->assertCount(1, $page->get('picked'));
        $page->call('pickDay', $day)->assertSet('picked', [])->call('togglePick', 'kind', 'booking')->assertSeeHtml('data-month-count="2"');
        // Another month: the first day that has rows opens by itself; the address keeps the look and the month.
        $page->call('shiftMonth', 1)->assertSet('calMonth', substr($next, 0, 7))->assertSeeHtml('data-month-count="1"')->assertSeeHtml('data-day-sheet="'.$next.'"');
        $this->assertCount(1, $page->viewData('shown'));
        $html = $this->get('/ar/legal-queue?look=cal&cal='.substr($next, 0, 7).'&day='.$next)->assertOk()->getContent();
        $this->assertStringContainsString('data-day-sheet="'.$next.'"', $html);
        $this->get('/ar/legal-queue?look=cal&cal=2026-99&day=x')->assertOk()->assertSee('data-month="'.now()->format('Y-m').'"', false);
    }

    public function test_the_instalments_on_a_calendar_equal_their_list(): void
    {
        $finance = $this->account('role.financial');
        $this->actingAs($finance);
        $cities = app(PaymentScheduleService::class)->cities($finance)->pluck('id');
        app(CityContext::class)->restrictTo($cities);
        $project = DB::table('projects')->whereNull('deleted_at')->whereIn('city_id', $cities)->orderBy('id')->first();
        $loan = DB::table('loans')->insertGetId(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $last = now()->endOfMonth()->toDateString();
        foreach ([[now()->subDays(2)->toDateString(), 0], [now()->subDays(2)->toDateString(), 1], [now()->toDateString(), 0], [$last, 0], [now()->addMonthNoOverflow()->toDateString(), 0]] as [$due, $paid]) {
            DB::table('loan_installments')->insert(['city_id' => $project->city_id, 'loan_id' => $loan, 'amount' => 100, 'due_on' => $due, 'is_paid' => $paid, 'received_on' => $paid ? $due : null, 'created_at' => now(), 'updated_at' => now()]);
        }
        $page = Livewire::test(PaymentSchedule::class)->assertSeeHtml('data-look="cal"')->assertDontSeeHtml('data-day-sheet');
        foreach (['due', 'overdue', 'month', 'paid_month', 'all'] as $tab) {
            foreach ([-1, 0, 1] as $shift) {
                $month = now()->startOfMonth()->addMonthsNoOverflow($shift)->format('Y-m');
                $page->call('setLook', 'list')->call('selectTab', $tab);
                $title = [$page->viewData('found'), $page->viewData('screen')['count']];
                $list = $page->instance()->exportQuery()->where('loan_installments.due_on', 'like', $month.'%')->count();
                $page->set('calMonth', $month)->call('setLook', 'cal');
                $this->assertSame($list, $page->viewData('calendar')['total'], "$tab $month");
                $this->assertSame($title, [$page->viewData('found'), $page->viewData('screen')['count']], 'the title says the same number in both looks');
                foreach ($page->viewData('calendar')['days'] as $day => $cell) {
                    $page->call('pickDay', $day);
                    $this->assertSame($cell['count'], $page->viewData('rows')->total(), "$tab $day");
                }
            }
        }
        // A condition of the list narrows the calendar too, and a day without instalments says so.
        $page->call('selectTab', 'all')->call('thisMonth')->set('search', DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $project->id)->selectRaw("c.code || '-' || p.project_number as n")->value('n'));
        $this->assertSame(4, array_sum(array_column(array_intersect_key($page->viewData('calendar')['days'], array_flip([now()->subDays(2)->toDateString(), now()->toDateString(), $last])), 'count')));
        $page->call('pickDay', now()->addDay()->toDateString())->assertSee(__('finance.payments.calendar.none_day'))->assertDontSeeHtml('data-pick');
        $this->get('/ar/payments?look=cal&cal='.now()->format('Y-m'))->assertOk();
    }

    public function test_the_instalment_calendar_asks_for_one_month_only_and_keeps_its_rights(): void
    {
        $this->actingAs($finance = $this->account('role.financial'));
        app(CityContext::class)->restrictTo(app(PaymentScheduleService::class)->cities($finance)->pluck('id'));
        DB::enableQueryLog();
        Livewire::withQueryParams(['look' => 'cal', 'view' => 'all'])->test(PaymentSchedule::class)->assertSeeHtml('data-month-count');
        $byDay = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'group by "loan_installments"."due_on"'));
        $this->assertCount(1, $byDay);
        $this->assertStringContainsString('"loan_installments"."due_on" >=', reset($byDay)['query']);
        foreach (['role.legal', 'role.national_viewer', 'role.monitoring'] as $name) {
            $this->actingAs($this->account($name));
            $this->get('/ar/payments?look=cal')->assertForbidden();
        }
    }
}
