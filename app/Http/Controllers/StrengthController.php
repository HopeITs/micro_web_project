<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Strength\StrengthService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** X9.3/X9.4: the strength assessment page (Livewire StrengthForm), its A4 report and the appendix that explains the rules. */
final class StrengthController
{
    public function show(Request $request, string $locale, int $project, StrengthService $strength): View
    {
        $row = $strength->project($request->user(), $project);

        return view('strength.show', ['project' => $row, 'header' => $strength->header($row)]);
    }

    public function print(Request $request, string $locale, int $project, StrengthService $strength): View
    {
        return view('strength.print', $strength->printable($request->user(), $project));
    }

    public function appendix(Request $request, string $locale, int $project, StrengthService $strength): View
    {
        $row = $strength->project($request->user(), $project);

        return view('strength.appendix', ['project' => $row, 'header' => $strength->header($row)]);
    }
}
