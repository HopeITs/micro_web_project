<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAuditTrail;
use App\Services\Finance\InstallmentWaivers;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** X15: the instalment waivers page (Livewire `WaiversPage`) and the Excel list of one waiver; both recheck `finance.waive` in the waiver's city. */
final class WaiverController
{
    public function index(Request $request, InstallmentWaivers $waivers): View
    {
        abort_if($waivers->cities($request->user())->isEmpty(), 403);

        return view('finance.waivers');
    }

    public function export(Request $request, string $locale, int $waiver, InstallmentWaivers $waivers, AccountAuditTrail $audit): Response
    {
        [$name, $bytes, $data] = $waivers->workbook($request->user(), $waiver);
        $audit->record($request->user()->id, 'finance.waiver_exported', 'succeeded', (int) $data['waiver']->city_id);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
