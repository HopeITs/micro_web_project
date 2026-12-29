<?php

namespace Tests\Feature;

use App\Livewire\AgendaPage;
use App\Livewire\QueuePage;
use App\Models\WebAccount;
use App\Services\Queues\LogisticsQueue;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** X13.4: the lawyer's queue and the logistics queue, through the people who use them. */
class QueueScenarioTest extends TestCase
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

    /** @return array{0: int, 1: string, 2: int} id, number as typed, city */
    private function project(int $skip = 0): array
    {
        $p = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->skip($skip)->first(['p.id', 'p.project_number', 'p.city_id']);
        DB::table('partnership_contracts')->where('project_id', $p->id)->update(['deleted_at' => now()]);
        DB::table('disbursement_requests')->where('project_id', $p->id)->update(['deleted_at' => now()]);

        return [(int) $p->id, 'ALP-'.$p->project_number, (int) $p->city_id];
    }

    private function kind(string $name): int
    {
        return (int) DB::table('activity_kinds')->where('name_ar', $name)->value('id');
    }

    public function test_planning_a_contract_signing_puts_a_row_for_the_lawyer_who_prints_and_does_it(): void
    {
        [$project, $number, $city] = $this->project();
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($volunteer);
        $date = now()->addDays(3)->toDateString();
        Livewire::test(AgendaPage::class)->call('add')
            ->set('form.kind_id', (string) $this->kind('توقيع العقد'))->set('form.project', $number)->set('form.on_date', $date)->set('form.starts_at', '10:00')
            ->set('form.team', [$volunteer->id])->call('save')->assertHasNoErrors()->assertSee(__('queues.legal.added_auto'));
        $row = DB::table('legal_queue_items')->where('project_id', $project)->first();
        $this->assertSame('contract', $row->kind);
        $this->assertSame($date, substr((string) $row->scheduled_on, 0, 10));

        // Data entry has no lawyer's queue; the menu does not show it.
        $this->get('/ar/legal-queue')->assertForbidden();

        $lawyer = $this->account('role.legal');
        $this->actingAs($lawyer);
        $this->get('/ar/legal-queue')->assertOk()->assertSee(__('hc.nav_legal_queue'))->assertSee($number);
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->assertSee($number)->assertSee(__('queues.from_agenda'))
            ->call('openPrint', $row->id)->assertSee(__('queues.papers.partnership-contract'))->assertSee(__('queues.papers.promissory-note'))->assertSee(__('queues.papers.deeds'));

        // Printing from the row records it, then opens the existing paper.
        $this->get('/ar/legal-queue/'.$row->id.'/print/promissory-note')->assertRedirect('/ar/applications/'.$project.'/finance-papers/promissory-note');
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $row->id)->value('printed_at'));
        // The deed opens straight on the kind its project signs: tools, then agricultural, solar and vehicles.
        foreach ([['مشاريع صغيرة', 'مشروع جديد', 'tools'], ['مشاريع زراعية', 'مشروع جديد', 'tools_agri'], ['مشاريع صغيرة', 'مشروع جديد مع طاقة شمسية', 'solar'], ['مشاريع زراعية', 'مشروع جديد مع طاقة شمسية', 'solar_agri']] as [$type, $sub, $kind]) {
            DB::table('projects')->where('id', $project)->update(['project_type_id' => DB::table('project_types')->where('name_ar', $type)->value('id'),
                'project_subtype_id' => DB::table('project_subtypes')->where('name_ar', $sub)->where('project_type_id', DB::table('project_types')->where('name_ar', $type)->value('id'))->value('id')]);
            $this->get('/ar/legal-queue/'.$row->id.'/print/deeds')->assertRedirect('/ar/applications/'.$project.'/deeds/'.$kind.'/print');
        }
        DB::table('projects')->where('id', $project)->update(['project_category_id' => DB::table('project_categories')->where('name_ar', 'Vehicles')->value('id'), 'project_type_id' => DB::table('project_types')->where('name_ar', 'مشاريع صغيرة')->value('id'), 'project_subtype_id' => null]);
        $this->get('/ar/legal-queue/'.$row->id.'/print/deeds')->assertRedirect('/ar/applications/'.$project.'/deeds/vehicles/print');
        $this->get('/ar/legal-queue/'.$row->id.'/print/clearance')->assertNotFound();

        // Done needs the signed contract; printing is not doing.
        $page->call('markDone', $row->id)->assertHasErrors('done')->assertSee(__('queues.legal.needs_record', ['record' => __('agenda.proof.labels.contract')]));
        $this->assertNull(DB::table('legal_queue_items')->where('id', $row->id)->value('done_on'));
        DB::table('partnership_contracts')->insert(['city_id' => $city, 'project_id' => $project, 'signed_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('project_state_history')->where('project_id', $project)->update(['is_current' => false]);
        DB::table('project_state_history')->insert(['city_id' => $city, 'project_id' => $project, 'project_state_id' => DB::table('project_states')->where('name_en', 'Accepted')->value('id'),
            'changed_on' => now()->toDateString(), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
        $page->call('markDone', $row->id)->assertHasNoErrors()->assertSee(__('queues.legal.done_saved'));
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $row->id)->value('done_on'));
        $this->assertSame('done', DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('توقيع العقد'))->value('status'));
        // The lawyer's "done" over the signed contract is the answer that the step is done.
        $this->assertSame(['done', 'auto'], array_values((array) DB::table('project_follow_steps')->where('project_id', $project)
            ->where('follow_step_id', DB::table('follow_steps')->where('proof', 'contract')->value('id'))->first(['status', 'source'])));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'legal_queue.done')->exists());
    }

    public function test_a_project_is_chosen_by_bare_number_or_name_and_picked_from_the_list(): void
    {
        [$project, $number] = $this->project(1);
        $bare = (string) DB::table('projects')->where('id', $project)->value('project_number');
        $first = (string) DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $project)->value('pe.first_name');
        $this->actingAs($this->account('role.legal'));
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->call('openAdd')->set('projectQ', $bare);
        $page->assertSeeHtml('data-pick="'.$project.'"')->assertDontSeeHtml('placeholder="ALP-444"');
        $page->call('pickProjectResult', $project)->assertSeeHtml('data-picked-project')->assertSee($number)
            ->set('add.kind', 'clearance')->call('saveAdd')->assertHasNoErrors();
        $this->assertSame(1, DB::table('legal_queue_items')->where('project_id', $project)->count());
        if ($first !== '') {
            Livewire::test(QueuePage::class, ['queue' => 'legal'])->call('openAdd')->set('projectQ', $first)->assertSeeHtml('data-pick=');
        }
    }

    public function test_suggestions_are_only_from_the_cities_the_account_holds_the_queue_in(): void
    {
        [$project, $number, $city] = $this->project(1);
        $digits = (string) DB::table('projects')->where('id', $project)->value('project_number');
        // The same number exists in another city: the lawyer of one city never sees it.
        $other = (int) DB::table('cities')->where('id', '<>', $city)->value('id');
        $twin = (int) DB::table('projects')->where('id', $project)->first()->id;
        $clone = (array) DB::table('projects')->where('id', $project)->first();
        unset($clone['id']);
        $clone['city_id'] = $other;
        DB::table('projects')->where('city_id', $other)->where('project_number', $clone['project_number'])->doesntExist() && DB::table('projects')->insert($clone);
        $lawyer = $this->account('role.legal');
        DB::table('account_city_capabilities')->where('account_id', $lawyer->id)->where('capability', 'legal_queue.manage')->where('city_id', '<>', $city)->delete();
        $this->actingAs($lawyer->fresh());
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->call('openAdd')->set('projectQ', $digits);
        $page->assertSeeHtml('data-pick="'.$twin.'"');
        $foreign = DB::table('projects')->where('city_id', $other)->where('project_number', $digits)->value('id');
        $foreign !== null && $page->assertDontSeeHtml('data-pick="'.$foreign.'"');
        $foreign !== null && $page->call('pickProjectResult', (int) $foreign)->assertHasErrors('projectPick');
    }

    public function test_the_lawyer_adds_a_clearance_and_a_check_by_hand(): void
    {
        [$project, $number] = $this->project(1);
        $this->actingAs($this->account('role.legal'));
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal'])->call('openAdd')
            ->set('projectQ', 'XYZ-99999')->call('saveAdd')->assertHasErrors('projectPick')
            ->set('projectQ', $number)->set('add.kind', 'clearance')->set('add.date', now()->toDateString())->call('saveAdd')->assertHasNoErrors()->assertSee($number);
        $id = (int) DB::table('legal_queue_items')->where('project_id', $project)->value('id');
        $page->call('openPrint', $id)->assertSee(__('queues.papers.clearance'));
        $page->call('markDone', $id)->assertHasNoErrors();
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $id)->value('done_on'));

        // A check has no paper and no record: done is enough.
        $page->call('openAdd')->set('projectQ', $number)->set('add.kind', 'inspection')->call('saveAdd')->assertHasNoErrors();
        $check = (int) DB::table('legal_queue_items')->where('project_id', $project)->where('kind', 'inspection')->value('id');
        $page->call('openPrint', $check)->assertSee(__('queues.legal.no_paper'))->call('delete', $check)->assertSee(__('queues.deleted'));
        $this->assertNotNull(DB::table('legal_queue_items')->where('id', $check)->value('deleted_at'));
    }

    public function test_logistics_and_the_team_give_the_two_ticks(): void
    {
        [$project, $number] = $this->project(2);
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($volunteer);
        Livewire::test(AgendaPage::class)->call('add')
            ->set('form.kind_id', (string) $this->kind('أمر صرف'))->set('form.project', $number)->set('form.on_date', now()->toDateString())->set('form.starts_at', '09:00')
            ->set('form.team', [$volunteer->id])->call('save')->assertHasNoErrors()->assertSee(__('queues.logistics.added_auto'));
        $id = (int) DB::table('logistics_queue_items')->where('project_id', $project)->value('id');
        $this->assertGreaterThan(0, $id);

        // The data team has no access to the queue; the city manager cannot tick before logistics.
        $this->get('/ar/logistics-queue')->assertForbidden();
        $this->assertThrows(fn () => app(LogisticsQueue::class)->tickTeam($this->account('role.administrator'), $id, ['final_amount' => '100', 'currency' => 'USD']),
            ValidationException::class);

        $logistics = $this->account('role.logistics');
        $this->actingAs($logistics);
        $this->get('/ar/logistics-queue')->assertOk()->assertSee(__('hc.nav_logistics_queue'));
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->assertSeeHtml('data-tick1')->call('tickLogistics', $id)->assertSee(__('queues.logistics.tick1_saved'))
            ->assertDontSeeHtml('data-tick2');
        $this->get('/ar/legal-queue')->assertForbidden();

        // The ordinary data team has no say in the final decision: it is the city manager's.
        $this->actingAs($volunteer);
        $this->assertThrows(fn () => app(LogisticsQueue::class)->tickTeam($volunteer, $id, ['final_amount' => '100', 'currency' => 'USD']), HttpException::class);

        // X13.5: the final tick needs a funding tranche of the city, in the amount's currency.
        $tranche = (int) DB::table('funding_tranches')->insertGetId(['city_id' => DB::table('logistics_queue_items')->where('id', $id)->value('city_id'), 'donor_id' => DB::table('donors')->value('id'),
            'tranche_number' => 'QT-1', 'amount' => '5000', 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->account('role.administrator'));
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->set('tab', 'team')->call('openTeam', $id)
            ->set('team.final_amount', 'abc')->call('saveTeam')->assertHasErrors('team.final_amount')
            ->set('team.final_amount', '1,250')->set('team.hold_amount', '150')->set('team.currency', 'USD')->call('saveTeam')->assertHasErrors('team.tranche')
            ->set('team.tranche', (string) $tranche)->call('saveTeam')->assertHasNoErrors()->assertSee(__('queues.logistics.tick2_saved'));
        $row = DB::table('logistics_queue_items')->where('id', $id)->first();
        $this->assertNotNull($row->team_done_on);
        $this->assertEquals(1250, (float) $row->final_amount);
        $this->assertEquals(150, (float) $row->hold_amount);
    }

    public function test_a_saved_disbursement_request_adds_a_row_and_says_so(): void
    {
        [$project, $number, $city] = $this->project(3);
        DB::table('disbursement_requests')->insert(['city_id' => $city, 'project_id' => $project, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->account('role.logistics'));
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->assertSeeHtml('data-queue-synced')->assertSee($number);
        $this->assertSame(1, DB::table('logistics_queue_items')->where('project_id', $project)->count());
        // The second visit adds nothing.
        Livewire::test(QueuePage::class, ['queue' => 'logistics'])->assertDontSeeHtml('data-queue-synced');
    }

    /** X17.3.2: a row carries its next step only, its window has every action, and the order comes from the names of the columns. */
    public function test_a_queue_is_one_list_with_one_button_a_row(): void
    {
        $legal = $this->account('role.legal');
        $this->actingAs($legal);
        $page = Livewire::test(QueuePage::class, ['queue' => 'legal']);
        foreach ([['clearance', 3, 2], ['inspection', 4, 1]] as [$kind, $skip, $days]) {
            [, $number] = $this->project($skip);
            $page->call('openAdd')->set('projectQ', $number)->set('add.kind', $kind)->set('add.date', now()->addDays($days)->toDateString())->call('saveAdd')->assertHasNoErrors();
        }
        $page->set('tab', 'all')->assertSee(__('queues.legal.all_title'))->assertSee('عملان');
        $this->assertSame(1, substr_count($page->html(), '<h1'));
        // A clearance has its paper first; a check has no paper, so it is done at once.
        $this->assertSame([1, 1], [substr_count($page->html(), 'data-queue-print="'), substr_count($page->html(), 'data-queue-done="')]);

        $kinds = fn () => array_column($page->viewData('rows'), 'kind');
        $page->call('sortTo', 'date');
        $this->assertSame(['inspection', 'clearance'], $kinds());
        $page->call('sortTo', '-date');
        $this->assertSame(['clearance', 'inspection'], $kinds());
        $page->call('togglePick', 'kind', 'clearance')->assertSee("removeFilter('kind')");
        $this->assertSame(['clearance'], $kinds());
        $page->call('removeFilter', 'kind');

        $id = (int) $page->viewData('rows')[0]['id'];
        $page->call('openPrint', $id)->assertSeeHtml('data-window-done')->assertSeeHtml('data-queue-delete')->call('markDone', $id)->assertDontSeeHtml('data-print-window');
        $page->call('openPrint', $id)->assertDontSeeHtml('data-window-done')->assertDontSeeHtml('data-queue-delete');

        // Logistics: the button of a row shows only to who may give that tick.
        [$project] = $this->project(5);
        $row = app(LogisticsQueue::class)->add($this->account('role.administrator'), $project);
        $this->actingAs($this->account('role.logistics'));
        $page = Livewire::test(QueuePage::class, ['queue' => 'logistics'])->assertSeeHtml('data-tick1')->call('openPrint', $row)->assertSeeHtml('data-window-tick1')
            ->call('tickLogistics', $row)->assertDontSeeHtml('data-print-window')->assertDontSeeHtml('data-tick2');
        $page->call('openPrint', $row)->assertDontSeeHtml('data-window-tick2');
    }
}
