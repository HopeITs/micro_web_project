<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAuditTrail;
use App\Services\Reports\TableExport;
use App\Services\Strength\StrengthListQuery;
use App\Support\TableTools\PickedRows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X9.5: Excel of the strength assessments list as shown (search, cities, tab, filters, sort): every assessment it matches, one row each, from
 * the list's single-use token. Limited to the cities where the account sees projects and holds reports.export. No national number or mobile
 * column. Audited as strength.exported before the first byte.
 */
final class StrengthExportController
{
    public function __invoke(Request $request, string $locale, string $token, StrengthListQuery $list, AccountAuditTrail $audit, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $payload = preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1 ? Cache::pull('strength-export:'.$token) : null;
        abort_if(! is_array($payload) || ($payload['account'] ?? null) !== $account->id, 404);

        $state = (array) ($payload['state'] ?? []);
        $cities = $list->exportCities($account, $list->cityIds($account, (array) ($state['cities'] ?? [])));
        if ($cities === []) {
            $audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $tab = in_array($state['tab'] ?? '', StrengthListQuery::STATUSES, true) ? (string) $state['tab'] : '';
        $rows = $list->narrow($list->all($cities, (string) ($state['search'] ?? ''), isset($state['file']) ? (int) $state['file'] : null), ['trade' => (array) ($state['trade'] ?? []),
            'neighbourhood' => (array) ($state['neighbourhood'] ?? []), 'currency' => (array) ($state['currency'] ?? [])]);
        $rows = $list->sorted($tab === '' ? $rows : $rows->where('status', $tab), (string) ($state['sort'] ?? 'number'), (string) ($state['dir'] ?? ''));
        $rows = $rows->filter(fn ($r) => PickedRows::has($state, $r->id))->values();
        $audit->record($account->id, 'strength.exported', 'succeeded', decision: 'export:strength/format:xlsx/rows:'.$rows->count());

        // X9.12: the columns shown on the list, in their order (every column when none was handed over).
        $columns = array_values(array_intersect((array) ($state['columns'] ?? []), StrengthListQuery::COLUMNS)) ?: StrengthListQuery::COLUMNS;
        $labels = StrengthListQuery::columnLabels();
        $headings = array_map(fn ($key) => $labels[$key], $columns);
        $numeric = array_keys(array_intersect($columns, StrengthListQuery::NUMERIC));
        $lines = (function () use ($rows, $columns) {
            foreach ($rows as $r) {
                $cells = StrengthListQuery::exportCells($r);
                yield array_map(fn ($key) => $cells[$key], $columns);
            }
        })();

        return $export->stream('xlsx', __('strength.list.export_name').'-'.now()->format('Ymd-His'), $headings, $lines, $numeric, app()->isLocale('ar'));
    }
}
