<?php

namespace App\Http\Controllers;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Reports\AllDataExport;
use App\Services\Reports\FullExtract;
use App\Services\Reports\TableExport;
use App\Services\Reports\WorkspaceListExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X4 W2 / X5.5: the full extracts and list files of "Data & reports", offered on the search page itself. */
class DataDownloadController
{
    /** X5.5: the former Downloads tab; its old address opens the search page. */
    public function index(Request $request, FullExtract $extracts): RedirectResponse
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);
        if ($extracts->available($account) === []) {
            app(AccountAuditTrail::class)->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return redirect()->route('explore.index', ['locale' => app()->getLocale()]);
    }

    public function download(Request $request, FullExtract $extracts, string $locale, string $extract): StreamedResponse
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);
        if (! $extracts->allowed($account, $extract)) {
            app(AccountAuditTrail::class)->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return $extracts->download($account, $extract, TableExport::format($request->input('format')));
    }

    /** X4 W2b: the workspace list of a search type (columns, conditions and sort as shown), by its single-use token. */
    public function listExport(Request $request, WorkspaceListExport $export, string $locale, string $token): StreamedResponse
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);

        return $export->download($account, $token);
    }

    /** X5.6: the "All data" file the page prepared, once. */
    public function allData(Request $request, AllDataExport $export, string $locale, string $token): StreamedResponse
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);

        return $export->download($account, $token);
    }
}
