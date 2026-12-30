<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAuditTrail;
use App\Services\Finance\ExecutiveFilesList;
use App\Services\Reports\TableExport;
use App\Support\TableTools\PickedRows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X7 T12c: Excel of the executive files list as shown (search, cities, tab, filters, sort): every file it matches, one row each, from the
 * list's single-use token. Limited to the cities where the account reads executive files and holds reports.export. No national number or
 * mobile column. Audited as executive_files.exported before the first byte.
 */
final class ExecutiveFilesExportController
{
    public function __invoke(Request $request, string $locale, string $token, ExecutiveFilesList $files, AccountAuditTrail $audit, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $payload = preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1 ? Cache::pull('executive-files-export:'.$token) : null;
        abort_if(! is_array($payload) || ($payload['account'] ?? null) !== $account->id, 404);

        $state = (array) ($payload['state'] ?? []);
        $cities = $files->exportCities($account, $files->cityIds($account, (array) ($state['cities'] ?? [])));
        if ($cities === []) {
            $audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $tab = in_array($state['tab'] ?? '', ExecutiveFilesList::STATUSES, true) ? (string) $state['tab'] : '';
        $rows = $files->narrow($files->all($cities, (string) ($state['search'] ?? ''), isset($state['file']) ? (int) $state['file'] : null), ['impound' => (array) ($state['impound'] ?? []), 'year' => (array) ($state['year'] ?? [])]);
        $rows = $files->sorted($tab === '' ? $rows : $rows->where('status', $tab), (string) ($state['sort'] ?? 'number'), (string) ($state['dir'] ?? ''));
        $rows = $rows->filter(fn ($r) => PickedRows::has($state, $r->id))->values();
        $audit->record($account->id, 'executive_files.exported', 'succeeded', decision: 'export:executive_files/format:xlsx/rows:'.$rows->count());

        $en = app()->isLocale('en');
        $headings = [__('executive.project_number'), __('executive.beneficiary'), __('hc.city'), __('executive.number'), __('executive.impound_type'), __('executive.impound_date'),
            __('executive.begin'), __('executive.current'), __('executive.months'), __('executive.expires'), __('executive.state')];
        $lines = (function () use ($rows, $en) {
            foreach ($rows as $r) {
                yield [$r->number, $r->beneficiary, $en ? $r->city_en : $r->city_ar, (string) $r->file_number, $r->impound_type, $r->impound_on, $r->begin_on, $r->current_on,
                    $r->months, (string) $r->expiry, __('executive_list.tabs.'.$r->status)];
            }
        })();

        return $export->stream('xlsx', __('executive_list.export_name').'-'.now()->format('Ymd-His'), $headings, $lines, [8], app()->isLocale('ar'));
    }
}
