<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

/**
 * The old task board (M4.16) is hidden (owner): its addresses lead to the project follow-up page, which checks its own access.
 * The `TaskBoard` component, `TaskBoardService` and the `project_tasks` data are kept.
 */
final class TaskBoardController
{
    public function index(string $locale): RedirectResponse
    {
        return redirect()->route('follow.index', ['locale' => $locale]);
    }

    public function export(string $locale): RedirectResponse
    {
        return $this->index($locale);
    }
}
