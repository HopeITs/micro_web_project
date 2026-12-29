<?php

namespace App\Http\Controllers;

use App\Services\Desk\Today;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Home: "Today" (X17.1.4), what waits on the account and the numbers it follows; its pins are the Livewire component my-desk. */
class HomeController
{
    public function __invoke(Request $request, Today $today): View
    {
        return view('home', ['today' => $today->build($request->user())]);
    }
}
