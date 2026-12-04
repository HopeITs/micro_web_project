<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Livewire\ChecklistList;
use App\Services\Reports\DatasetExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X7 T9a: Excel/CSV of the checklist list as shown (every row the filters match, the shown columns, sort), from the list's single-use export token. */
final class ChecklistsExportController
{
    public function __invoke(Request $request, string $locale, string $token, DatasetExport $export): StreamedResponse
    {
        return $export->fromToken($request->user(), $token, ChecklistList::class);
    }
}
