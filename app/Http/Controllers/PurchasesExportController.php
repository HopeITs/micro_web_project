<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Livewire\PurchasesList;
use App\Services\Reports\DatasetExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Excel/CSV of the purchasing list as shown (columns, filters, search, tab, cities, sort), from the list's single-use export token. */
final class PurchasesExportController
{
    public function __invoke(Request $request, string $locale, string $token, DatasetExport $export): StreamedResponse
    {
        return $export->fromToken($request->user(), $token, PurchasesList::class);
    }
}
