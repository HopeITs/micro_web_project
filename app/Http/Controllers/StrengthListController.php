<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\View\View;

/** X9.5: the list of all strength assessments (Livewire StrengthList); the list refuses an account that may see projects in no city (403). */
final class StrengthListController
{
    public function index(): View
    {
        return view('strength.index');
    }
}
