<?php

namespace App\Http\Controllers;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Reports\FullExtract;
use App\Services\Reports\TableExport;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X4 W2: the Downloads tab of "Data & reports" — one card per full extract the account may download. */
class DataDownloadController
{
    public function index(Request $request, FullExtract $extracts): View
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);
        $available = $extracts->available($account);
        if ($available === []) {
            app(AccountAuditTrail::class)->record($account->id, 'access.denied', 'denied');
            abort(403);
        }

        return view('data.downloads', [
            'extracts' => array_map(fn (string $key) => ['key' => $key, 'rows' => $extracts->size($account, $key)], $available),
        ]);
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
    public function listExport(Request $request, \App\Services\Reports\WorkspaceListExport $export, string $locale, string $token): StreamedResponse
    {
        $account = $request->user();
        abort_unless($account instanceof WebAccount, 403);

        return $export->download($account, $token);
    }
}
