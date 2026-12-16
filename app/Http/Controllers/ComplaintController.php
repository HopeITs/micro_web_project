<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\Complaints\Complaints;
use App\Services\Reports\TableExport;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.6 the complaints page (Livewire `ComplaintsPage`) and its Excel file; both recheck the account's duty (and `reports.export`) per city. */
final class ComplaintController
{
    public function index(Request $request, Complaints $complaints): View
    {
        abort_if($complaints->cities($request->user())->isEmpty(), 403);

        return view('complaints.index');
    }

    public function export(Request $request, string $locale, Complaints $complaints, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'complaints');
        abort_if($filters === null, 404);
        $cities = $complaints->cities($account)->filter(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))->pluck('id')->map(fn ($i) => (int) $i)->all();
        abort_if($cities === [], 403);
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $cities));
        $rows = $complaints->rows($account, $chosen === [] ? $cities : $chosen, $filters);
        $headings = array_map(fn ($k) => __('complaints.'.$k), ['date', 'city', 'project', 'area', 'text', 'state', 'by', 'answer']);
        $lines = array_map(fn ($r) => [$r['date'], $r['city'], $r['project'], $r['area'], $r['body'], __('complaints.status.'.$r['status']), $r['by'],
            $r['replies'] === [] ? '' : __('complaints.outcomes.'.end($r['replies'])['outcome']).' — '.(string) end($r['replies'])['body']], $rows);

        return $export->stream(TableExport::format($request->query('format')), 'complaints-'.now()->format('Y-m-d'), $headings, $lines, [], app()->isLocale('ar'));
    }
}
