<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\Agenda\MonthlyReport;
use App\Services\Reports\TableExport;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.3 the monthly plan and report: the page is the Livewire `PlanPage`; its Excel file (plan, volunteers, movement) is here. */
final class PlanController
{
    public function index(Request $request, MonthlyReport $report): View
    {
        abort_if($report->cities($request->user())->isEmpty(), 403);

        return view('plan.index');
    }

    /** The month of the cities chosen, only those where the account holds `reports.export`. */
    public function export(Request $request, string $locale, MonthlyReport $report, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'plan');
        abort_if($filters === null, 404);
        $cities = array_values(array_filter($report->scope($account, $filters['cities'] ?? []), fn ($c) => $access->check($account, $c, 'reports.export')));
        abort_if($cities === [], 403);
        $month = MonthlyReport::validMonth((string) ($filters['month'] ?? '')) ? $filters['month'] : now()->format('Y-m');

        $plan = $report->plan($account, $month, $cities);
        $people = $report->people($account, $month, $cities);
        $movement = $report->movement($month, $cities);
        $headings = [__('plan.xls.section'), __('plan.xls.item'), __('plan.cols.target'), __('plan.cols.scheduled'), __('plan.cols.done'),
            __('plan.cols.delayed'), __('plan.cols.canceled'), __('plan.cols.percent'), __('plan.report.hours')];
        $lines = (function () use ($plan, $people, $movement) {
            foreach ($plan['rows'] as $r) {
                yield [__('plan.tabs.plan').' — '.__('agenda.places.'.$r['place']), $r['name'], $r['target'], $r['scheduled'], $r['done'], $r['delayed'], $r['canceled'], $r['percent'], null];
            }
            foreach ($people as $p) {
                yield [__('plan.report.people'), $p['name'], null, $p['count'], $p['done'], null, null, null, $p['minutes'] === 0 ? null : round($p['minutes'] / 60, 2)];
            }
            yield [__('plan.report.movement'), __('plan.report.new'), null, null, $movement['new'], null, null, null, null];
            foreach ($movement['states'] as $s) {
                yield [__('plan.report.movement'), $s['name'], null, null, $s['count'], null, null, null, null];
                foreach ($s['reasons'] as $r) {
                    yield [__('plan.report.movement').' — '.$s['name'], $r['name'], null, null, $r['count'], null, null, null, null];
                }
            }
        })();

        return $export->stream(TableExport::format($request->query('format')), 'plan-'.$month, $headings, $lines, [2, 3, 4, 5, 6, 7, 8], app()->isLocale('ar'));
    }
}
