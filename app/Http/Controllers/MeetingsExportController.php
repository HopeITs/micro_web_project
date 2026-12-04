<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Livewire\ProfessionMeetingList;
use App\Services\Reports\DatasetExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X7 T9a: Excel/CSV of the meetings list as shown (every row the filters match, the shown columns, sort), from the list's single-use export token. */
final class MeetingsExportController
{
    public function __invoke(Request $request, string $locale, string $token, DatasetExport $export): StreamedResponse
    {
        return $export->fromToken($request->user(), $token, ProfessionMeetingList::class);
    }
}
