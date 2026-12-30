<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\People\FamilyService;
use App\Services\People\PeopleService;
use App\Services\Reports\TableExport;
use App\Support\TableTools\PickedRows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X7 T10a: Excel of the families list as shown (search, cities, tab, filters, sort): every household it matches, one row each, from the
 * list's single-use token. Limited to the cities where the account holds reports.export; the head's mobile column is written only when the
 * account holds people.manage in one of them (and blank per city otherwise). Audited as families.exported before the first byte.
 */
final class FamiliesExportController
{
    public function __invoke(Request $request, string $locale, string $token, FamilyService $families, AccountAccess $access, AccountAuditTrail $audit, TableExport $export, PeopleService $people): StreamedResponse
    {
        $account = $request->user();
        $payload = preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1 ? Cache::pull('families-export:'.$token) : null;
        abort_if(! is_array($payload) || ($payload['account'] ?? null) !== $account->id, 404);

        $state = (array) ($payload['state'] ?? []);
        $scope = $families->cityIds($account, (array) ($state['cities'] ?? []));
        $allowed = $access->cities($account, 'reports.export')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cities = array_values(array_intersect($scope, $allowed));
        if ($cities === []) {
            $audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $filters = ['search' => (string) ($state['search'] ?? ''), 'quick' => (string) ($state['quick'] ?? ''), 'size' => (array) ($state['size'] ?? []), 'extras' => (array) ($state['extras'] ?? []),
            'sort' => (string) ($state['sort'] ?? 'head'), 'dir' => (string) ($state['dir'] ?? '')] + array_intersect_key($state, [PickedRows::KEY => 1]);
        $withMobile = array_intersect($cities, $people->cityIds($account, 'people.manage')) !== [];
        $audit->record($account->id, 'families.exported', 'succeeded', decision: 'export:families/format:xlsx/rows:'.$families->countHouseholds($cities, $filters).($withMobile ? '/sensitive:mobile' : ''));

        $headings = [__('families.head'), __('hc.city'), __('people.fields.mobile'), __('people.family_number'), __('families.members'), __('families.residents'), __('families.working'), __('families.children')];
        $rows = $families->exportRows($cities, $filters);
        if (! $withMobile) {
            unset($headings[2]);
            $rows = (function () use ($rows) {
                foreach ($rows as $row) {
                    unset($row[2]);
                    yield array_values($row);
                }
            })();
        }

        return $export->stream('xlsx', 'families-'.now()->format('Ymd-His'), array_values($headings), $rows, $withMobile ? [4, 5, 6, 7] : [3, 4, 5, 6], app()->isLocale('ar'));
    }
}
