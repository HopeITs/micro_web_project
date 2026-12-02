<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\Reports\Search\SearchService;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Support\Facades\Route;

/**
 * The sidebar, grouped like the desktop menu (Application, Financial, M&E, Tools). An item shows when the
 * account holds its capability in at least one city. Items whose page is not rebuilt yet carry the plan task
 * (M4.x) and are shown as "soon" instead of a link. X6.2: the groups are folded except the current one, and
 * the component catalogue (`design`, a developer page) has no item; the phone's bottom bar is built from the same list.
 */
final class Navigation
{
    public const GROUPS = [
        'main' => [
            ['key' => 'home', 'icon' => 'home', 'route' => 'home', 'capability' => 'projects.view'],
            // X5.4: the projects list is the first source of the search page, so it has no item of its own.
            // X4 W2: ONE item for the analytics pages (workspace, statistics, search reports, report builder belong to
            // one page, App\Support\DataHub). Shown when the account may open at least one tab; it opens the first of them.
            ['key' => 'data', 'icon' => 'pie', 'route' => 'explore.index', 'capability' => 'reports.view', 'gate' => 'hub'],
        ],
        'applications' => [
            ['key' => 'new_application', 'icon' => 'plus', 'route' => 'applications.create', 'capability' => 'applications.manage', 'gate' => 'write'],
            // Opens on the families view; the individuals view is its second tab.
            ['key' => 'people', 'icon' => 'users', 'route' => 'families.index', 'capability' => 'people.view'],
            ['key' => 'checklist', 'icon' => 'clipboard', 'route' => 'checklists.index', 'capability' => 'assessments.view'],
            ['key' => 'national_number', 'icon' => 'id', 'route' => 'people.national', 'capability' => 'people.manage'],
        ],
        'finance' => [
            // M4.9: loans are recorded from each project's finance page; the schedule lists every instalment.
            ['key' => 'payments', 'icon' => 'coins', 'route' => 'finance.payments', 'capability' => 'finance.view'],
            ['key' => 'attachments', 'icon' => 'file', 'route' => 'attachments.index', 'capability' => 'attachments.download'],
        ],
        'field' => [
            // The visits section (the Kobo forms entered on the website; owner, 1 Dec 2026: named "Visits", no sync wording).
            ['key' => 'kobo', 'icon' => 'map', 'route' => 'kobo.index', 'capability' => 'visits.manage'],
            // M4.12 / X4 W3b: ONE item; the schedule, the results report and the visitor statistics are its tabs (App\Support\VisitsHub).
            ['key' => 'visits', 'icon' => 'calendar', 'route' => 'visits.schedule', 'capability' => 'visits.view', 'gate' => 'visits_hub'],
            // M4.13: the list of all special cases (each project's cases open from its page).
            ['key' => 'special_cases', 'icon' => 'cases', 'route' => 'special-cases.index', 'capability' => 'special_cases.view'],
            ['key' => 'meetings', 'icon' => 'meeting', 'route' => 'meetings.index', 'capability' => 'profession_meetings.view'],
        ],
        'tools' => [
            ['key' => 'tasks', 'icon' => 'task', 'route' => 'tasks.board', 'capability' => 'tasks.view'],
            ['key' => 'notifications', 'icon' => 'bell', 'route' => 'notifications.index', 'capability' => 'notifications.view'],
            ['key' => 'papers', 'icon' => 'printer', 'route' => 'papers.index', 'capability' => 'projects.view'],
        ],
        'admin' => [
            ['key' => 'accounts', 'icon' => 'shield', 'route' => 'admin.accounts.index', 'capability' => 'accounts.manage'],
            ['key' => 'lookups', 'icon' => 'layers', 'route' => 'lookups.index', 'capability' => 'lookups.manage'],
            ['key' => 'audit', 'icon' => 'clock', 'route' => 'admin.audit', 'capability' => 'accounts.manage'],
        ],
    ];

    /** @return array<string, list<array{key:string, icon:string, url:?string, current:bool, task:?string}>> */
    public static function for(WebAccount $account): array
    {
        $access = app(AccountAccess::class);
        $held = [];
        $searchable = null;
        $out = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $item) {
                if (($item['gate'] ?? null) === 'hub') {
                    $entry = DataHub::entry($account);
                    if ($entry !== null) {
                        $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null, 'url' => $entry, 'current' => request()->routeIs(DataHub::ROUTES)];
                    }

                    continue;
                }
                if (($item['gate'] ?? null) === 'visits_hub') {
                    $entry = VisitsHub::entry($account);
                    if ($entry !== null) {
                        $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null, 'url' => $entry, 'current' => request()->routeIs(VisitsHub::ROUTES)];
                    }

                    continue;
                }
                if (($item['gate'] ?? null) === 'write') {
                    // The application form needs applications.manage and people.manage in one city (ApplicationService::cities).
                    $writes ??= app(ApplicationService::class)->cities($account) !== [];
                    if (! $writes) {
                        continue;
                    }
                } elseif (($item['gate'] ?? null) === 'search') {
                    $searchable ??= app(SearchService::class)->available($account) !== [];
                    if (! $searchable) {
                        continue;
                    }
                } else {
                    $held[$item['capability']] ??= $item['capability'] === 'reports.view'
                        ? DatasetRegistry::readableBy($account) !== [] // not a grant: at least one dataset is readable
                        : $access->cities($account, $item['capability'])->isNotEmpty();
                    if (! $held[$item['capability']]) {
                        continue;
                    }
                }
                $route = $item['route'] ?? null;
                $out[$group][] = [
                    'key' => $item['key'], 'icon' => $item['icon'], 'task' => $item['task'] ?? null,
                    'url' => $route && Route::has($route) ? route($route, ['locale' => app()->getLocale()]) : null,
                    'current' => $route !== null && request()->routeIs(match ($route) {
                        'meetings.index' => 'meetings.*', 'admin.accounts.index' => ['admin.accounts.*', 'admin.tasks', 'admin.staff'], 'admin.audit' => 'admin.audit*', 'lookups.index' => 'lookups.*', 'families.index' => ['families.*', 'people.index', 'people.show', 'people.edit', 'people.create', 'people.identity'],'checklists.index' => ['checklists.index', 'checklists.show', 'checklists.print'], 'search.index' => 'search.*', 'statistics.index' => 'statistics.*', 'finance.payments' => ['finance.payments', 'finance.show'], default => $route
                    }),
                ];
            }
        }

        return $out;
    }

    /**
     * X6.2: the phone's bottom bar: home, data, a new application in the middle, then the Reports page (X6.3; it shares the data
     * item's rule), or else the task board, or else the notices; each only when the sidebar offers it. The fifth button ("more")
     * opens the sidebar and is drawn by the layout.
     *
     * @param  array<string, list<array{key:string, icon:string, url:?string, current:bool, task:?string}>>  $nav
     * @return list<array{key:string, icon:string, url:string, current:bool}>
     */
    public static function bottomBar(array $nav): array
    {
        $items = collect($nav)->flatten(1)->filter(fn (array $item) => $item['url'] !== null)->keyBy('key');
        $second = $items->has('tasks') ? 'tasks' : 'notifications';
        if ($items->has('data') && Route::has('reports.documents')) {
            $onReports = request()->routeIs('reports.documents', 'reports.saved.document', 'reports.document');
            $items->put('data', ['current' => $items['data']['current'] && ! $onReports] + $items['data']);
            $items->put($second = 'reports', ['key' => 'reports', 'icon' => 'chart', 'url' => route('reports.documents', ['locale' => app()->getLocale()]), 'current' => $onReports]);
        }

        return collect(['home', 'data', 'new_application', $second])->map(fn (string $key) => $items->get($key))->filter()->values()->all();
    }
}
