<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/** Home: "My desk"; its cards read their own numbers (App\Services\Desk\DeskFacts). */
class HomeController
{
    public function __invoke(): View
    {
        return view('home');
    }
}
