<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\View\View;

/** X7 T12c: the list of all executive files (Livewire ExecutiveFilesList); the list refuses an account that reads none (403). */
final class ExecutiveFilesListController
{
    public function index(): View
    {
        return view('executive.index');
    }
}
