<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\AccountEmails;
use App\Services\AccountPasswords;
use App\Services\Kobo\OfflinePack;
use App\Services\Kobo\OfflineVisitSend;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * X10 offline Kobo visits (plan `docs/planning/x10-offline-visits/plan.md`): the session check the phone makes before sending, one city's
 * pack and the form definitions. All JSON; the pack is never stored by the browser's cache.
 */
final class OfflineVisitController
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * Who is signed in, the token for the sends, the cities and the forms version. Outside the `auth` group on purpose: a phone that is
     * signed out (or whose account must first change its password or add its e-mail) gets a JSON 401, never a redirect to a page.
     */
    public function session(Request $request, OfflinePack $pack, AccountAccess $access, AccountPasswords $passwords, AccountEmails $emails): JsonResponse
    {
        $account = $request->user();
        if (! $account instanceof WebAccount || ! $access->active($account) || $passwords->mustChange($account) || $emails->missing($account)) {
            return response()->json(['error' => 'signed_out', 'message' => __('offline.signed_out')], 401, ['Cache-Control' => 'no-store, private']);
        }

        return response()->json([
            'account' => ['id' => (int) $account->id, 'username' => (string) $account->username],
            'csrf' => csrf_token(),
            'cities' => $pack->cities($account)->map(fn ($c) => (array) $c)->values()->all(),
            'forms_version' => $pack->formsVersion($account),
        ], 200, ['Cache-Control' => 'no-store, private'], self::JSON);
    }

    /** One city's pack (403 and audited for a city without the capabilities); the download is audited with its size. */
    public function pack(Request $request, string $locale, int $city, OfflinePack $pack, AccountAuditTrail $audit): Response
    {
        $account = $request->user();
        $data = $pack->pack($account, $city);
        $json = json_encode($data, self::JSON);
        $audit->record($account->id, 'offline.pack_downloaded', 'succeeded', $city, details: [
            ['field' => 'projects', 'after' => count($data['projects'])], ['field' => 'bytes', 'after' => strlen($json)],
        ]);

        return response($json, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, private']);
    }

    /** The form definitions of the account's offline cities; ETag = forms_version, so an unchanged set answers 304. */
    public function forms(Request $request, OfflinePack $pack): Response
    {
        $account = $request->user();
        $version = $pack->formsVersion($account);
        $etag = '"'.$version.'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
        if (in_array($etag, $request->getETags(), true) || in_array($version, $request->getETags(), true)) {
            return response('', 304, $headers);
        }

        return response(json_encode(['forms_version' => $version, 'forms' => $pack->forms($account) ?: new \stdClass], self::JSON), 200, ['Content-Type' => 'application/json'] + $headers);
    }

    /**
     * X10 T3: one visit filled offline. Every outcome is a 200 JSON `{result, ...}` ({@see OfflineVisitSend}); signed out stays a 401 and a
     * stale CSRF token a 419 (the middleware's own answers).
     */
    public function send(Request $request, OfflineVisitSend $send): JsonResponse
    {
        $body = $request->isJson() ? $request->json()->all() : $request->post();

        return response()->json($send->send($request->user(), $body), 200, ['Cache-Control' => 'no-store, private'], self::JSON);
    }
}
