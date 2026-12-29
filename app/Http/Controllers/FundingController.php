<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\Queues\FundingTranches;
use App\Services\Reports\TableExport;
use App\Support\RowOrder;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.5 the funding tranches page (Livewire `FundingPage`) and its Excel file; both recheck `funding.manage` (and `reports.export`) per city. */
final class FundingController
{
    public function index(Request $request, FundingTranches $tranches): View
    {
        abort_if($tranches->cities($request->user())->isEmpty(), 403);

        return view('funding.index');
    }

    public function export(Request $request, string $locale, FundingTranches $tranches, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'funding');
        abort_if($filters === null, 404);
        $cities = $tranches->cities($account)->filter(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))->pluck('id')->map(fn ($i) => (int) $i)->all();
        abort_if($cities === [], 403);
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $cities));
        $rows = RowOrder::apply($tranches->rows($account, $chosen === [] ? $cities : $chosen, $filters), (string) ($filters['sort'] ?? ''), FundingTranches::ORDERS);
        $headings = array_map(fn ($k) => __('funding.'.$k), ['city', 'donor', 'group', 'number', 'amount', 'currency', 'committed', 'balance', 'state', 'from', 'to', 'note']);
        $lines = array_map(fn ($r) => [$r['city'], $r['donor'], $r['group'], $r['number'], $r['amount'], $r['currency'], $r['spent'], $r['balance'], __('funding.status.'.$r['status']), $r['from'], $r['to'], $r['note']], $rows);

        return $export->stream(TableExport::format($request->query('format')), 'funding-tranches-'.now()->format('Y-m-d'), $headings, $lines, [], app()->isLocale('ar'));
    }
}
