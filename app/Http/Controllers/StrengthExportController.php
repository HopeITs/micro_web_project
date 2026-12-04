<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAuditTrail;
use App\Services\Reports\TableExport;
use App\Services\Strength\StrengthListQuery;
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
        $rows = $list->narrow($list->all($cities, (string) ($state['search'] ?? '')), ['trade' => (array) ($state['trade'] ?? []),
            'neighbourhood' => (array) ($state['neighbourhood'] ?? []), 'currency' => (array) ($state['currency'] ?? [])]);
        $rows = $list->sorted($tab === '' ? $rows : $rows->where('status', $tab), (string) ($state['sort'] ?? 'number'), (string) ($state['dir'] ?? ''));
        $audit->record($account->id, 'strength.exported', 'succeeded', decision: 'export:strength/format:xlsx/rows:'.$rows->count());

        $en = app()->isLocale('en');
        $headings = [__('strength.list.number'), __('strength.list.owner'), __('strength.list.trade'), __('strength.list.neighbourhood'), __('hc.city'), __('strength.list.score'),
            __('strength.list.status'), __('strength.list.profit'), __('strength.list.currency'), __('strength.list.version'), __('strength.list.updated'), __('strength.list.by')];
        $lines = (function () use ($rows, $en) {
            foreach ($rows as $r) {
                yield [$r->number, $r->owner, $r->trade, $r->neighbourhood, $en ? $r->city_en : $r->city_ar, $r->score, $r->status === null ? '' : __('strength.status.'.$r->status),
                    $r->profit === null ? null : round((float) $r->profit, 2), (string) $r->currency, (string) $r->rules_version, $r->updated_on, $r->updated_by];
            }
        })();

        return $export->stream('xlsx', __('strength.list.export_name').'-'.now()->format('Ymd-His'), $headings, $lines, [5, 7], app()->isLocale('ar'));
    }
}
