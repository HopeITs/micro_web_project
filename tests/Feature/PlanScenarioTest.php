<?php

namespace Tests\Feature;

use App\Livewire\PlanPage;
use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.3: the monthly plan (targets against the agenda) and the monthly report. */
class PlanScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $this->city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function kind(string $name): int
    {
        return (int) DB::table('activity_kinds')->where('name_ar', $name)->value('id');
    }

    /** Two meetings this month, one done, one canceled, for the volunteer. */
    private function activities(WebAccount $volunteer): void
    {
        $agenda = app(Agenda::class);
        $day = now()->startOfMonth()->addDays(2)->toDateString();
        $agenda->save($volunteer, ['kind_id' => $this->kind('اجتماع'), 'on_date' => $day, 'starts_at' => '09:00', 'ends_at' => '10:30', 'city_id' => $this->city, 'team' => [$volunteer->id], 'status' => 'done']);
        $agenda->save($volunteer, ['kind_id' => $this->kind('اجتماع'), 'on_date' => $day, 'city_id' => $this->city, 'team' => [$volunteer->id], 'status' => 'canceled']);
    }

    public function test_the_manager_sets_targets_and_sees_them_against_the_agenda(): void
    {
        $manager = $this->account('role.administrator');
        $this->activities($this->account('role.data-entry'));
        $this->actingAs($manager);
        $this->get('/ar/plan')->assertOk()->assertSee(__('plan.title'))->assertSeeLivewire(PlanPage::class);

        $meeting = $this->kind('اجتماع');
        $page = Livewire::test(PlanPage::class)->set('cities', [$this->city])->call('editTargets')
            ->set('targets.'.$meeting, '4')->set('targets.'.$this->kind('زيارة منزل'), 'abc')->call('saveTargets')
            ->assertHasErrors('targets.'.$this->kind('زيارة منزل'));
        $page->set('targets.'.$this->kind('زيارة منزل'), '10')->call('saveTargets')->assertHasNoErrors()->assertSee(__('plan.targets_saved'))
            ->assertSee(__('plan.of', ['done' => 1, 'target' => 4]).' · 25%');
        $this->assertSame(['4', '10'], DB::table('monthly_targets')->where('city_id', $this->city)->where('month', now()->format('Y-m'))->orderBy('target')->pluck('target')->map(fn ($t) => (string) $t)->all());
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'plan.targets_saved')->count());

        // Next month copies them; 0 removes one.
        $page->call('shiftMonth', 1)->call('copyPrevious')->assertSee(__('plan.copied', ['n' => 2]))
            ->call('editTargets')->set('targets.'.$meeting, '0')->call('saveTargets');
        $this->assertSame(1, DB::table('monthly_targets')->where('month', now()->addMonthNoOverflow()->format('Y-m'))->whereNull('deleted_at')->count());
    }

    public function test_the_report_and_the_notes(): void
    {
        $manager = $this->account('role.administrator');
        $volunteer = $this->account('role.data-entry');
        $this->activities($volunteer);
        $this->actingAs($manager);

        $page = Livewire::test(PlanPage::class)->set('cities', [$this->city])->call('selectTab', 'report')
            ->assertSeeHtml('data-section="people"')->assertSeeHtml('data-person="'.$volunteer->id.'"')->assertSee('1:30')
            ->assertSeeHtml('data-section="movement"')->assertSeeHtml('data-section="committees"')->assertSeeHtml('data-section="late"')->assertSeeHtml('data-section="monitoring"');
        $page->call('editNote')->set('note', 'شهر جيد رغم البرد.')->call('saveNote')->assertSee(__('plan.note_saved'))->assertSee('شهر جيد رغم البرد.');
        $this->assertSame('شهر جيد رغم البرد.', DB::table('monthly_report_notes')->where('city_id', $this->city)->value('body'));

        // The Excel file of the month.
        $page->call('export');
        $this->get($page->effects['redirect'])->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get('/en/plan')->assertOk()->assertSee('Monthly plan and report');
    }

    public function test_who_may_read_and_write(): void
    {
        // A volunteer reads the plan but writes no target or note.
        $this->actingAs($this->account('role.data-entry'));
        Livewire::test(PlanPage::class)->set('cities', [$this->city])->assertDontSeeHtml('data-edit-targets')->assertSee(__('plan.read_only'))
            ->call('editTargets')->assertForbidden();
        Livewire::test(PlanPage::class)->set('cities', [$this->city])->call('editNote')->assertForbidden();
        $this->assertSame(0, DB::table('monthly_targets')->count());

        // A guest has no plan.
        $this->actingAs($this->account('role.guest'));
        $this->get('/ar/plan')->assertForbidden();
    }

    public function test_the_title_says_the_month_and_the_cities(): void
    {
        $this->actingAs($this->account('role.administrator'));
        $month = now()->locale('ar_SY')->translatedFormat('F Y');
        $html = $this->get('/ar/plan')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        Livewire::test(PlanPage::class)->assertSee(__('plan.heading.plan', ['month' => $month, 'where' => __('plan.in_all')]))->assertDontSee('data-edit-targets', false)
            ->call('toggleCity', $this->city)->assertSee(__('plan.heading.plan', ['month' => $month, 'where' => __('plan.in', ['cities' => DB::table('cities')->where('id', $this->city)->value('name_ar')])]))
            ->assertSee('data-edit-targets', false)
            ->call('selectTab', 'report')->assertSee(__('plan.heading.report', ['month' => $month, 'where' => __('plan.in', ['cities' => DB::table('cities')->where('id', $this->city)->value('name_ar')])]));
    }
}
