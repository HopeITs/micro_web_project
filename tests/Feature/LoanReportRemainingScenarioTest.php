<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Finance\FinanceService;
use App\Services\Reports\ReportQuery;
use App\Support\Datasets\LoansSearchDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoanReportRemainingScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_remaining_matches_finance_after_payments_refunds_and_adjustments_without_mixing_currencies(): void
    {
        $this->seed(DatabaseSeeder::class);
        $account = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($account);
        $projects = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(3)->get();
        $ids = [];
        $dataset = new LoansSearchDataset;
        $finance = app(FinanceService::class);

        // The last loan is overpaid: clamp each loan before adding the report total.
        foreach ([['SYP', 1000, 250, -50, 800], ['USD', 200, 80, -10, 130], ['SYP', 100, 150, 0, 0]] as $index => [$currency, $returned, $payment, $refund, $expected]) {
            $project = $projects[$index];
            $id = DB::table('loans')->insertGetId([
                'project_id' => $project->id, 'city_id' => $project->city_id, 'currency' => $currency,
                'amount' => $returned, 'returned_amount' => $returned, 'installment_amount' => 100,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $ids[] = $id;
            foreach ([[$payment, true, null, false], [$refund, true, null, false], [75, false, null, false],
                [500, true, 'waived', false], [500, true, 'canceled', false], [500, true, null, true]] as [$amount, $paid, $adjustment, $deleted]) {
                DB::table('loan_installments')->insert([
                    'loan_id' => $id, 'city_id' => $project->city_id, 'amount' => $amount, 'is_paid' => $paid,
                    'due_on' => '2026-01-15', 'received_on' => $paid ? '2026-01-15' : null,
                    'adjustment' => $adjustment, 'deleted_at' => $deleted ? now() : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $loan = DB::table('loans')->find($id);
            $model = $finance->model($loan, $finance->installments($loan));
            $this->assertEquals($payment + $refund, $model['summary']['paid_amount']);
            $this->assertEquals($expected, $model['summary']['remaining_clamped']);

            // These are the same field expressions used by the loans list and its totals.
            $row = $dataset->query()->where('loans.id', $id)->selectRaw(
                $dataset->field('paid')->sql.' AS report_paid, '.$dataset->field('remaining')->sql.' AS report_remaining'
            )->firstOrFail();
            $this->assertEquals($model['summary']['paid_amount'], $row->report_paid);
            $this->assertEquals($model['summary']['remaining_clamped'], $row->report_remaining);
        }

        $table = app(ReportQuery::class)->table($account, $dataset, ReportSpec::fromArray([
            'rows' => ['field' => 'city'],
            'measures' => [['key' => 'remaining', 'type' => 'sum', 'field' => 'remaining']],
        ]), narrow: fn ($query) => $query->whereIn('loans.id', $ids));
        $actual = [];
        foreach ($table->slices as $index => $slice) {
            $actual[$slice['currency']] = (float) $table->pivot($index)['grand']['remaining']['value'];
        }
        ksort($actual);
        $this->assertSame(['SYP' => 800.0, 'USD' => 130.0], $actual);
    }
}
