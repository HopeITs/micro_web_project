<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\AccountAccess;
use App\Support\ProjectListAddress;
use App\Support\ProjectWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The old address of the projects list, and the project page (ProjectWorkspace). Other cities are invisible through CityScope (404). */
class ProjectController
{
    /** X5.4: the projects list is the first source of the search page; the old address (links, drill-downs) opens it with its filters. */
    public function index(Request $request, AccountAccess $access, ProjectListAddress $address): RedirectResponse
    {
        abort_unless($access->cities($request->user(), 'projects.view')->isNotEmpty(), 403);

        return redirect()->route('explore.index', ['locale' => app()->getLocale(), ...$address->toSearchPage($request->query())]);
    }

    public function show(Request $request, string $locale, int $project, ProjectWorkspace $workspace): View
    {
        $project = Project::with([
            'city', 'career', 'projectCategory', 'projectType', 'donor',
            'projectApplicants' => fn ($q) => $q->orderBy('id'), 'projectApplicants.person',
            'projectStateHistory' => fn ($q) => $q->with('projectState')->orderBy('changed_on')->orderBy('id'),
            'loans' => fn ($q) => $q->orderBy('id'), 'loans.loanInstallments' => fn ($q) => $q->orderBy('due_on')->orderBy('id'),
        ])->findOrFail($project);

        return view('projects.show', ['project' => $project, 'page' => $workspace->build($request->user(), $project)]);
    }
}
