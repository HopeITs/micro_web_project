<?php

namespace Tests\Feature;

use App\Livewire\ProjectFinance;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Finance\FinanceService;
use App\Services\Finance\InstallmentActions;
use App\Services\Finance\PaymentScheduleService;
use App\Services\Lifecycle\LifecycleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * X15 scenarios: the financial user postpones, waives, cancels, part-pays, advance-pays, rebuilds and appends instalments of a loan
 * (1000 returned, 300 each: 300, 300, 300, 100, monthly from 10 February 2026). Waived and canceled rows are never late nor counted, and a
 * compensating instalment keeps what the beneficiary must still pay.
 */
class InstallmentActionsScenarioTest extends TestCase
{
    use RefreshDatabase;

    private object $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        $project = DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'projects.id'))->orderBy('id')->first();
        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        DB::table('project_tasks')->where('project_id', $project->id)->delete();
        DB::table('web_notices')->where('project_id', $project->id)->delete();
        DB::table('projects')->where('id', $project->id)->update(['donor_id' => DB::table('donors')->orderBy('id')->value('id'), 'donor_group_id' => null]);
        $this->project = DB::table('projects')->where('id', $project->id)->first();
        app(LifecycleService::class)->recordInitial($this->project, 'Accepted');
        app(LifecycleService::class)->assignTasks($this->project, 'f');
        Livewire::test(ProjectFinance::class, ['projectId' => $this->project->id])
            ->set('loanForm.currency', 'USD')->set('loanForm.amount', '1000')->set('loanForm.returned_amount', '1000')->set('loanForm.installment_amount', '300')
            ->set('loanForm.taken_on', '2026-01-10')->call('saveLoan')->assertHasNoErrors();
        Livewire::test(ProjectFinance::class, ['projectId' => $this->project->id])->call('generateSchedule')->assertHasNoErrors()->call('savePayments')->assertHasNoErrors();
    }

    private function actions(): InstallmentActions
    {
        return app(InstallmentActions::class);
    }

    private function version(): string
    {
        return app(FinanceService::class)->panel(auth()->user(), $this->project->id)['version'];
    }

    private function rows()
    {
        return DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->where('l.project_id', $this->project->id)
            ->whereNull('i.deleted_at')->orderBy('i.due_on')->orderBy('i.id')->get(['i.*']);
    }

    /** What the beneficiary still has to pay: the rows that are neither waived nor canceled. */
    private function payable(): string
    {
        return (string) $this->rows()->whereNull('adjustment')->sum(fn ($r) => (float) $r->amount);
    }

    public function test_postpone_moves_the_row_and_asks_to_shift_the_rest(): void
    {
        $id = $this->rows()[0]->id;
        $this->actions()->postpone(auth()->user(), $this->project->id, $id, '2026-03-10', true, $this->version());
        $this->assertSame(['2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10'], $this->rows()->pluck('due_on')->map(fn ($d) => substr($d, 0, 10))->all());
        $this->assertSame('2026-02-10', substr((string) $this->rows()[0]->original_due_on, 0, 10));

        $only = $this->rows()[1]->id;
        $this->actions()->postpone(auth()->user(), $this->project->id, $only, '2026-04-25', false, $this->version());
        $dates = $this->rows()->pluck('due_on')->map(fn ($d) => substr($d, 0, 10))->all();
        $this->assertContains('2026-04-25', $dates);
        $this->assertContains('2026-05-10', $dates);
    }

    public function test_waive_marks_the_row_and_adds_a_compensating_one_at_the_end(): void
    {
        $id = $this->rows()[1]->id;
        $this->actions()->waive(auth()->user(), $this->project->id, $id, 'Eid', $this->version());
        $rows = $this->rows();
        $this->assertSame('waived', $rows->firstWhere('id', $id)->adjustment);
        $makeup = $rows->firstWhere('kind', 'makeup');
        $this->assertNotNull($makeup);
        $this->assertSame($id, (int) $makeup->origin_id);
        $this->assertEquals(300, $makeup->amount);
        $this->assertSame($rows->whereNull('adjustment')->max('due_on'), $makeup->due_on);
        $this->assertSame('1000', $this->payable());
        $this->assertSame(0, DB::table('web_notices')->where('loan_installment_id', $id)->count());
    }

    public function test_without_the_waive_capability_the_button_is_hidden_and_a_direct_call_is_refused(): void
    {
        $account = auth()->user();
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'finance.waive')->update(['revoked_at' => now()]);
        app(AccountAccess::class)->forget();
        $id = $this->rows()[1]->id;
        Livewire::test(ProjectFinance::class, ['projectId' => $this->project->id])->assertDontSee(__('finance.installments.act_waive', [], 'ar'))->assertSee(__('finance.installments.act_postpone', [], 'ar'));
        try {
            $this->actions()->waive($account, $this->project->id, $id, null, $this->version());
            $this->fail('The waiver was allowed');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertNull($this->rows()->firstWhere('id', $id)->adjustment);
    }

    public function test_a_waived_row_is_not_late_and_not_counted(): void
    {
        $before = app(PaymentScheduleService::class)->viewCounts([(int) $this->project->city_id], []);
        $this->actions()->waive(auth()->user(), $this->project->id, $this->rows()[0]->id, null, $this->version());
        $after = app(PaymentScheduleService::class)->viewCounts([(int) $this->project->city_id], []);
        $this->assertSame($before['all'], $after['all']);
        $this->assertSame(4, DB::table('loan_installments')->where('loan_id', $this->rows()[0]->loan_id)->whereNull('deleted_at')->whereNull('adjustment')->count());
        $loan = DB::table('loans')->where('project_id', $this->project->id)->first();
        $model = app(FinanceService::class)->model($loan, app(FinanceService::class)->installments($loan));
        $this->assertEquals(0, $model['summary']['paid_amount']);
        $this->assertEquals(1000, $model['summary']['remaining']);
    }

    public function test_cancel_with_and_without_a_replacement(): void
    {
        $this->actions()->cancel(auth()->user(), $this->project->id, $this->rows()[0]->id, false, $this->version());
        $this->assertSame('700', $this->payable());
        $this->actions()->cancel(auth()->user(), $this->project->id, $this->rows()->whereNull('adjustment')->first()->id, true, $this->version());
        $this->assertSame('700', $this->payable());
        $this->assertSame(1, $this->rows()->where('kind', 'makeup')->count());
    }

    public function test_part_payment_splits_the_row(): void
    {
        $id = $this->rows()[0]->id;
        $this->actions()->split(auth()->user(), $this->project->id, $id, '100', '2026-02-12', $this->version());
        $row = $this->rows()->firstWhere('id', $id);
        $this->assertTrue((bool) $row->is_paid);
        $this->assertEquals(100, $row->amount);
        $rest = $this->rows()->firstWhere('kind', 'split');
        $this->assertEquals(200, $rest->amount);
        $this->assertFalse((bool) $rest->is_paid);
        $this->assertSame('1000', $this->payable());
        $this->expectException(ValidationException::class);
        $this->actions()->split(auth()->user(), $this->project->id, $rest->id, '200', '', $this->version());
    }

    public function test_advance_payment_settles_in_order_and_splits_the_last(): void
    {
        $this->actions()->payAdvance(auth()->user(), $this->project->id, '450', '2026-02-01', $this->version());
        $rows = $this->rows();
        $this->assertTrue((bool) $rows[0]->is_paid);
        $this->assertEquals(150, $rows[1]->amount);
        $this->assertTrue((bool) $rows[1]->is_paid);
        $this->assertSame(1, $rows->where('kind', 'split')->count());
        $this->assertSame('1000', $this->payable());
    }

    public function test_rebuild_keeps_what_is_paid_and_replaces_only_the_unpaid_rows(): void
    {
        $this->actions()->payAdvance(auth()->user(), $this->project->id, '300', '2026-02-10', $this->version());
        $plan = $this->actions()->previewRebuild(auth()->user(), $this->project->id, 2, '400', '2026-06-01');
        $this->assertSame('700', $plan['remaining']);
        $this->assertSame(3, $plan['replaces']);
        $this->actions()->rebuild(auth()->user(), $this->project->id, 2, '400', '2026-06-01', $this->version());
        $rows = $this->rows();
        $this->assertSame(3, $rows->count());
        $this->assertEquals([300, 400, 300], $rows->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame('1000', $this->payable());
    }

    public function test_append_adds_a_group_after_the_existing_rows(): void
    {
        $this->actions()->append(auth()->user(), $this->project->id, 2, '50', '2026-07-01', $this->version());
        $this->assertSame(6, $this->rows()->count());
        $this->assertSame('1100', $this->payable());
    }

    public function test_the_grid_runs_a_row_action_and_a_waived_row_stays_locked(): void
    {
        $id = $this->rows()[0]->id;
        $page = Livewire::test(ProjectFinance::class, ['projectId' => $this->project->id])->call('startAction', $id, 'waive')->assertSet('act.kind', 'waive')
            ->call('runAction')->assertHasNoErrors()->assertSet('act.kind', '')->assertSee(__('finance.installments.waived', [], 'ar'));
        $index = collect($page->get('rows'))->search(fn ($r) => $r['id'] === $id);
        $page->set('rows.'.$index.'.amount', '999')->call('savePayments')->assertHasNoErrors();
        $this->assertEquals(300, $this->rows()->firstWhere('id', $id)->amount);
        $this->assertSame('waived', $this->rows()->firstWhere('id', $id)->adjustment);
    }

    public function test_the_rebuild_tool_previews_before_it_saves(): void
    {
        $page = Livewire::test(ProjectFinance::class, ['projectId' => $this->project->id])->call('startTool', 'rebuild')->set('tool.count', '2')->set('tool.amount', '500')->set('tool.date', '2026-06-01')
            ->call('previewTool')->assertHasNoErrors();
        $this->assertSame(4, $this->rows()->count());
        $this->assertCount(2, $page->get('preview')['rows']);
        $page->call('runTool')->assertHasNoErrors()->assertSet('tool.kind', '');
        $this->assertSame(2, $this->rows()->count());
        $this->assertSame('1000', $this->payable());
    }

    public function test_a_stale_page_and_a_reader_are_refused(): void
    {
        $version = $this->version();
        $this->actions()->postpone(auth()->user(), $this->project->id, $this->rows()[0]->id, '2026-03-10', false, $version);
        try {
            $this->actions()->postpone(auth()->user(), $this->project->id, $this->rows()[1]->id, '2026-09-10', false, $version);
            $this->fail('a stale page must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('version', $e->errors());
        }
        $this->actingAs(WebAccount::where('username', 'role.guest')->firstOrFail());
        $this->expectException(HttpException::class);
        $this->actions()->waive(auth()->user(), $this->project->id, $this->rows()[0]->id, null, $this->version());
    }
}
