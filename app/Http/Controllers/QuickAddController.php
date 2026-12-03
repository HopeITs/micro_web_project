<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Search\GlobalSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** X7 T6: "add on a project" (and its finance form, ?kind=finance). 403 for an account that may add nothing anywhere. */
final class QuickAddController
{
    public function show(Request $request, string $locale, GlobalSearch $search): View
    {
        $kind = $request->query('kind') === 'finance' ? 'finance' : '';
        abort_if($search->addCities($request->user(), $kind) === [], 403);

        return view('quick-add.index', ['kind' => $kind]);
    }
}
