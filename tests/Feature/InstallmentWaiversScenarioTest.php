<?php

namespace Tests\Feature;

use App\Livewire\ProjectFinance;
use App\Livewire\WaiversPage;
use App\Mail\WaiverListMail;
use App\Models\WebAccount;
use App\Services\Finance\InstallmentWaivers;
use App\Services\Lifecycle\LifecycleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * X15 scenarios: a holiday month is waived for a whole city, a donor group or one project; the waived instalments are neither late nor counted,
 * every loan gets compensating instalments at its end and keeps its sum; the waiver can be undone while nothing compensating is paid; the
 * beneficiaries are exported (mobile numbers only for those who manage people) and e-mailed to the address typed for IT. No real mail is sent.
 */
class InstallmentWaiversScenarioTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<object> two projects of one city, each with a loan of 1000 (300, 300, 300, 100 monthly from 10 February 2026) */
    private array $projects = [];

    private int $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $financial = WebAccount::where('username', 'role.financial')->firstOrFail();
        $this->actingAs($financial);
        $pool = DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'projects.id'))->orderBy('id')->get();
        $byCity = $pool->groupBy('city_id')->first(fn ($set) => $set->count() >= 2);
        $byCity === null && $this->markTestSkipped('the seed has no city with two projects');
        $donor = DB::table('donors')->orderBy('id')->value('id');
        foreach ($byCity->take(2) as $project) {
            DB::table('project_state_history')->where('project_id', $project->id)->delete();
            DB::table('project_tasks')->where('project_id', $project->id)->delete();
            DB::table('web_notices')->where('project_id', $project->id)->delete();
            DB::table('projects')->where('id', $project->id)->update(['donor_id' => $donor, 'donor_group_id' => null]);
            $fresh = DB::table('projects')->where('id', $project->id)->first();
            app(LifecycleService::class)->recordInitial($fresh, 'Accepted');
            app(LifecycleService::class)->assignTasks($fresh, 'f');
            Livewire::test(ProjectFinance::class, ['projectId' => $fresh->id])
                ->set('loanForm.currency', 'USD')->set('loanForm.amount', '1000')->set('loanForm.returned_amount', '1000')->set('loanForm.installment_amount', '300')
                ->set('loanForm.taken_on', '2026-01-10')->call('saveLoan')->assertHasNoErrors();
            Livewire::test(ProjectFinance::class, ['projectId' => $fresh->id])->call('generateSchedule')->assertHasNoErrors()->call('savePayments')->assertHasNoErrors();
            $this->projects[] = $fresh;
        }
        $this->city = (int) $this->projects[0]->city_id;
    }

    private function waivers(): InstallmentWaivers
    {
        return app(InstallmentWaivers::class);
    }

    private function input(array $over = []): array
    {
        return $over + ['city' => $this->city, 'scope' => 'city', 'from' => '2026-03-01', 'to' => '2026-03-31', 'reason' => 'Eid', 'message' => 'No instalment this month.', 'email' => ''];
    }

    private function rows(object $project)
    {
        return DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->where('l.project_id', $project->id)->whereNull('i.deleted_at')
            ->orderBy('i.due_on')->orderBy('i.id')->get(['i.*']);
    }

    private function payable(object $project): float
    {
        return (float) $this->rows($project)->whereNull('adjustment')->sum(fn ($r) => (float) $r->amount);
    }

    public function test_a_holiday_month_is_waived_for_the_whole_city_and_compensated_at_the_end(): void
    {
        $preview = $this->waivers()->preview(auth()->user(), $this->input());
        $this->assertGreaterThanOrEqual(2, $preview['projects']);
        $this->assertGreaterThanOrEqual(2, $preview['installments']);
        $this->assertGreaterThanOrEqual(600, (float) ($preview['totals']['USD'] ?? 0));

        $id = $this->waivers()->apply(auth()->user(), $this->input());
        foreach ($this->projects as $project) {
            $rows = $this->rows($project);
            $this->assertSame(1, $rows->where('adjustment', 'waived')->count());
            $this->assertSame($id, (int) $rows->firstWhere('adjustment', 'waived')->waiver_id);
            $makeup = $rows->firstWhere('kind', 'makeup');
            $this->assertEquals(300, $makeup->amount);
            $this->assertSame('2026-06-10', substr((string) $makeup->due_on, 0, 10));
            $this->assertEquals(1000, $this->payable($project));
            $this->assertSame(0, DB::table('web_notices')->where('loan_installment_id', $rows->firstWhere('adjustment', 'waived')->id)->count());
        }
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'finance.waiver_applied')->count());
    }

    public function test_several_months_keep_the_number_of_instalments(): void
    {
        $this->waivers()->apply(auth()->user(), $this->input(['from' => '2026-02-01', 'to' => '2026-04-30']));
        $rows = $this->rows($this->projects[0]);
        $this->assertSame(3, $rows->where('adjustment', 'waived')->count());
        $this->assertSame(['2026-06-10', '2026-07-10', '2026-08-10'], $rows->where('kind', 'makeup')->pluck('due_on')->map(fn ($d) => substr((string) $d, 0, 10))->values()->all());
        $this->assertSame(4, $rows->whereNull('adjustment')->count());
        $this->assertEquals(1000, $this->payable($this->projects[0]));
    }

    public function test_one_project_and_one_donor_group_can_be_waived_alone(): void
    {
        $code = DB::table('cities')->where('id', $this->city)->value('code');
        $this->waivers()->apply(auth()->user(), $this->input(['scope' => 'project', 'project' => $code.'-'.$this->projects[0]->project_number]));
        $this->assertSame(1, $this->rows($this->projects[0])->where('adjustment', 'waived')->count());
        $this->assertSame(0, $this->rows($this->projects[1])->where('adjustment', 'waived')->count());

        $group = DB::table('donor_groups')->first();
        DB::table('projects')->where('id', $this->projects[1]->id)->update(['donor_group_id' => $group->id]);
        $this->waivers()->apply(auth()->user(), $this->input(['scope' => 'group', 'group_id' => $group->id, 'from' => '2026-04-01', 'to' => '2026-04-30']));
        $this->assertSame(1, $this->rows($this->projects[1])->where('adjustment', 'waived')->count());
        $this->assertSame(0, $this->rows($this->projects[0])->where('due_on', '2026-04-10')->where('adjustment', 'waived')->count());
    }

    public function test_the_waiver_is_undone_unless_a_compensating_instalment_is_paid(): void
    {
        $id = $this->waivers()->apply(auth()->user(), $this->input());
        $this->waivers()->revert(auth()->user(), $id);
        foreach ($this->projects as $project) {
            $rows = $this->rows($project);
            $this->assertSame(4, $rows->count());
            $this->assertSame(0, $rows->whereNotNull('adjustment')->count());
        }
        $this->assertNotNull(DB::table('installment_waivers')->where('id', $id)->value('reverted_at'));

        $second = $this->waivers()->apply(auth()->user(), $this->input());
        DB::table('loan_installments')->where('waiver_id', $second)->where('kind', 'makeup')->limit(1)->update(['is_paid' => true]);
        try {
            $this->waivers()->revert(auth()->user(), $second);
            $this->fail('a paid compensating instalment must block the undo');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('waiver', $e->errors());
        }
    }

    public function test_the_list_keeps_the_leading_zero_one_number_per_line_and_hides_phones_from_those_who_may_not_see_them(): void
    {
        foreach ($this->projects as $i => $project) {
            $person = DB::table('project_applicants')->where('project_id', $project->id)->value('person_id');
            DB::table('people')->where('id', $person)->update(['mobile' => '0933 123 45'.$i, 'mobile_2' => $i === 0 ? '0944000111' : null]);
        }
        $id = $this->waivers()->apply(auth()->user(), $this->input());

        $none = $this->waivers()->list(auth()->user(), $id);
        $this->assertFalse($none['withPhones']);
        $this->assertSame([''], array_values(array_unique(array_column($none['lines'], 'phone'))));

        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        $data = $this->waivers()->list(auth()->user(), $id);
        $this->assertTrue($data['withPhones']);
        $phones = array_column($data['lines'], 'phone');
        $this->assertContains('09331234'.'50', $phones);
        $this->assertContains('0944000111', $phones);
        $mine = array_map(fn ($p) => strtoupper((string) DB::table('cities')->where('id', $this->city)->value('code')).'-'.$p->project_number, $this->projects);
        $lines = array_values(array_filter($data['lines'], fn ($l) => in_array($l['project'], $mine, true)));
        $this->assertCount(3, $lines);
        [$name, $bytes] = $this->waivers()->workbook(auth()->user(), $id);
        $this->assertStringEndsWith('.xlsx', $name);
        $this->assertSame('PK', substr($bytes, 0, 2));
    }

    public function test_the_list_is_mailed_to_the_address_typed_for_it(): void
    {
        Mail::fake();
        $id = $this->waivers()->apply(auth()->user(), $this->input());
        try {
            $this->waivers()->mail(auth()->user(), $id, 'not-an-address');
            $this->fail('an invalid address must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }
        Mail::assertNothingSent();
        $this->waivers()->mail(auth()->user(), $id, 'it@example.org');
        Mail::assertSent(WaiverListMail::class, fn ($m) => $m->hasTo('it@example.org') && str_starts_with($m->bytes, 'PK'));
        $row = DB::table('installment_waivers')->where('id', $id)->first();
        $this->assertSame('it@example.org', $row->notify_email);
        $this->assertNotNull($row->notified_at);
    }

    public function test_only_the_roles_with_the_waive_capability_may_open_it(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.data-entry')->firstOrFail());
        $this->get('/ar/waivers')->assertForbidden();
        $this->expectException(HttpException::class);
        $this->waivers()->preview(auth()->user(), $this->input());
    }

    public function test_the_page_previews_applies_and_lists_the_waiver(): void
    {
        $this->get('/ar/waivers')->assertOk()->assertSeeLivewire(WaiversPage::class);
        Livewire::test(WaiversPage::class)->set('city', (string) $this->city)->set('from', '2026-03-01')->set('to', '2026-03-31')->set('reason', 'Eid')
            ->call('previewWaiver')->assertHasNoErrors()->call('applyWaiver')->assertHasNoErrors()->assertSee(__('finance.waivers.done_apply', [], 'ar'))->assertSee('Eid');
        $this->assertSame(1, DB::table('installment_waivers')->count());
        Livewire::test(WaiversPage::class)->set('city', (string) $this->city)->set('reason', '')->call('applyWaiver')->assertHasErrors(['reason']);
    }

    /** X17.3.2: the history is one list with its count in the title; a new waiver and a waiver of the list open in a window. */
    public function test_the_history_is_one_list_whose_rows_open_their_waiver(): void
    {
        $id = $this->waivers()->apply(WebAccount::where('username', 'role.administrator')->firstOrFail(), $this->input(['reason' => 'Eid', 'email' => 'it@example.org']))['id'] ?? (int) DB::table('installment_waivers')->value('id');
        DB::table('installment_waivers')->where('id', $id)->update(['notified_at' => null]);
        $this->waivers()->apply(WebAccount::where('username', 'role.administrator')->firstOrFail(), $this->input(['reason' => 'Adha', 'from' => '2026-05-01', 'to' => '2026-05-31']));
        $page = Livewire::test(WaiversPage::class)->assertSee('إعفاءان')->assertDontSeeHtml('data-waiver-window')->assertDontSeeHtml('id="w-city"')->assertDontSeeHtml('data-conditions-panel');
        $this->assertSame(1, substr_count($page->html(), '<h1'));

        $page->call('sortTo', 'reason');
        $this->assertSame(['Adha', 'Eid'], array_column(json_decode(json_encode($page->viewData('history')), true), 'reason'));
        $page->call('sortTo', '-reason');
        $this->assertSame(['Eid', 'Adha'], array_column(json_decode(json_encode($page->viewData('history')), true), 'reason'));
        $page->call('sortTo', 'nothing')->assertSet('sort', '');

        // The address typed with the waiver is offered again; undoing it closes the window, and the row then has no next step.
        $page->call('openWaiver', $id)->assertSeeHtml('data-waiver-window')->assertSet('emails.'.$id, 'it@example.org')->assertSeeHtml('data-waiver-revert')
            ->call('revertWaiver', $id)->assertHasNoErrors()->assertSet('opened', null)->assertSee(__('finance.waivers.done_revert'));
        $page->call('openWaiver', $id)->assertDontSeeHtml('data-waiver-revert');
        $page->call('openForm')->assertSet('opened', null)->set('reason', 'Kept')->call('closeWindows')->call('openForm')->assertSet('reason', 'Kept');
    }
}
