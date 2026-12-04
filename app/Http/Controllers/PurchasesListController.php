<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\View\View;

/** X7 T12a: the Purchasing list page (the Livewire list refuses an account that reads purchasing in no city). */
final class PurchasesListController
{
    public function __invoke(): View
    {
        return view('finance.purchases');
    }
}
