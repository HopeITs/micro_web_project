<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\Search\GlobalSearch;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ProjectsDataset;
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
            // X6.4 (owner, 3 Dec 2026): two places. "Data" searches, filters and downloads; "Reports" summarises (quick summary and
            // report documents, App\Support\DataHub). Both keep the single rule of the former "Data & reports" item: a dataset readable.
            ['key' => 'data', 'icon' => 'table', 'route' => 'explore.index', 'capability' => 'reports.view', 'gate' => 'hub'],
            // W4: «البيانات» is «البحث الذكي» (records, table and chart in one screen); «التقارير» keeps the report documents.
            ['key' => 'reports', 'icon' => 'chart', 'route' => 'reports.documents', 'capability' => 'reports.view', 'gate' => 'hub'],
        ],
        'applications' => [
            // Owner, 21 Dec 2026: the requests list is the data page's projects source (its stage tabs are the application path).
            ['key' => 'requests', 'icon' => 'folder', 'route' => 'explore.index', 'capability' => 'projects.view', 'gate' => 'requests'],
            ['key' => 'new_application', 'icon' => 'plus', 'route' => 'applications.create', 'capability' => 'applications.manage', 'gate' => 'write', 'hidden' => true],
            // X7 T6: the general "add on a project" shortcut (search a project, then add loan, legal file, special case, checklist, purchasing, visit, files).
            ['key' => 'quick_add', 'icon' => 'plus', 'route' => 'quick-add', 'capability' => 'projects.view', 'gate' => 'add', 'kind' => ''],
            // Opens on the families view; the individuals view is its second tab.
            ['key' => 'people', 'icon' => 'users', 'route' => 'families.index', 'capability' => 'people.view'],
            ['key' => 'checklist', 'icon' => 'clipboard', 'route' => 'checklists.index', 'capability' => 'assessments.view'],
            // X9.5: the list of all project strength assessments (each row opens the project's assessment page).
            ['key' => 'strength', 'icon' => 'chart', 'route' => 'strength.index', 'capability' => 'projects.view'],
            ['key' => 'map', 'icon' => 'map', 'route' => 'map.index', 'capability' => 'projects.view'],
            ['key' => 'national_number', 'icon' => 'id', 'route' => 'people.national', 'capability' => 'people.manage'],
        ],
        'finance' => [
            // M4.9: loans are recorded from each project's finance page; one item holds the loans, the instalment schedule and the analysis (tabs).
            // X7 T7c: the list of all loans and funding; its head carries the add (+) button (search a project, then its finance page), like special cases.
            ['key' => 'loans', 'icon' => 'wallet', 'route' => 'finance.loans', 'capability' => 'finance.view'],
            // X7 T12: the lists of all purchases and of all executive (legal) files; each project's own page opens from its row.
            ['key' => 'purchases', 'icon' => 'cart', 'route' => 'finance.purchases', 'capability' => 'purchasing.view'],
            ['key' => 'restored', 'icon' => 'layers', 'route' => 'restored.index', 'capability' => 'restored.view'],
            ['key' => 'executive_files', 'icon' => 'folder', 'route' => 'executive.index', 'capability' => 'executive_files.view'],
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
            ['key' => 'meetings_report', 'icon' => 'chart', 'route' => 'meetings.report', 'capability' => 'profession_meetings.view'],
        ],
        'tools' => [
            // X13.1b: the team's files and their follow-up steps on one screen (replaces the task board once approved).
            ['key' => 'follow', 'icon' => 'task', 'route' => 'follow.index', 'capability' => 'tasks.view'],
            // X13.2: the team agenda.
            ['key' => 'agenda', 'icon' => 'calendar', 'route' => 'agenda.index', 'capability' => 'tasks.view'],
            // X13.3: the monthly plan and report.
            ['key' => 'plan', 'icon' => 'chart', 'route' => 'plan.index', 'capability' => 'tasks.view'],
            // X13.4: the lawyer's queue and the logistics queue, each paper printed from its row.
            ['key' => 'legal_queue', 'icon' => 'folder', 'route' => 'legal-queue.index', 'capability' => 'legal_queue.manage'],
            ['key' => 'logistics_queue', 'icon' => 'cart', 'route' => 'logistics-queue.index', 'capability' => 'logistics_queue.manage'],
            ['key' => 'funding', 'icon' => 'wallet', 'route' => 'funding.index', 'capability' => 'funding.manage'],
            // X15: waive the instalments of a month for a whole city, a donor group or one project.
            ['key' => 'waivers', 'icon' => 'coins', 'route' => 'waivers.index', 'capability' => 'finance.waive'],
            ['key' => 'complaints', 'icon' => 'bell', 'route' => 'complaints.index', 'capability' => 'complaints.manage'],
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
        $out = [];
        // A section's tabs and the data page share a route: `s=` says which menu item is current.
        $section = request()->routeIs('explore.index') ? request()->query('s') : null;
        $sectionItem = Sections::item($section);
        $onRequests = request()->routeIs('projects.*') || $sectionItem === 'requests';
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $item) {
                if (($item['gate'] ?? null) === 'requests') {
                    if ($access->citiesWithAll($account, (new ProjectsDataset)->viewCapabilities())->isNotEmpty() && Route::has($item['route'])) {
                        $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null,
                            'url' => route($item['route'], ['locale' => app()->getLocale(), 's' => 'requests', 'ds' => 'projects']), 'current' => $onRequests];
                    }

                    continue;
                }
                if (($item['gate'] ?? null) === 'hub') {
                    $entry = $item['key'] === 'reports' ? DataHub::entry($account)
                        : (DataHub::allows($account, 'data') && Route::has($item['route']) ? route($item['route'], ['locale' => app()->getLocale()]) : null);
                    if ($entry !== null) {
                        $routes = $item['key'] === 'reports' ? DataHub::REPORT_ROUTES : DataHub::DATA_ROUTES;
                        // The data page left the menus (owner, 21 Dec 2026): its sources are tabs of their sections (Sections).
                        $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null, 'url' => $entry, 'hidden' => $item['key'] === 'data',
                            'current' => request()->routeIs($routes) && ! ($item['key'] === 'data' && ($onRequests || $sectionItem !== null))];
                    }

                    continue;
                }
                if (($item['gate'] ?? null) === 'visits_hub') {
                    $entry = VisitsHub::entry($account);
                    if ($entry !== null) {
                        $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null, 'url' => $entry, 'current' => request()->routeIs(VisitsHub::ROUTES) || $sectionItem === 'visits'];
                    }

                    continue;
                }
                if (($item['gate'] ?? null) === 'add') {
                    // Shown when some city allows at least one add action (GlobalSearch::ADD_ACTIONS); both items open the same page.
                    if (app(GlobalSearch::class)->addCities($account, $item['kind']) === []) {
                        continue;
                    }
                    $out[$group][] = ['key' => $item['key'], 'icon' => $item['icon'], 'task' => null,
                        'url' => Route::has($item['route']) ? route($item['route'], ['locale' => app()->getLocale()] + ($item['kind'] !== '' ? ['kind' => $item['kind']] : [])) : null,
                        'current' => request()->routeIs($item['route']) && (request()->query('kind') === 'finance') === ($item['kind'] === 'finance')];

                    continue;
                }
                if (($item['gate'] ?? null) === 'write') {
                    // The application form needs applications.manage and people.manage in one city (ApplicationService::cities).
                    $writes ??= app(ApplicationService::class)->cities($account) !== [];
                    if (! $writes) {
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
                $inSection = $item['key'] === $sectionItem;
                $out[$group][] = [
                    'key' => $item['key'], 'icon' => $item['icon'], 'task' => $item['task'] ?? null,
                    'url' => $route && Route::has($route) ? route($route, ['locale' => app()->getLocale()]) : null,
                    'hidden' => $item['hidden'] ?? false,
                    'current' => $inSection || $route !== null && ! ($route === 'meetings.index' && request()->routeIs('meetings.report*')) && request()->routeIs(match ($route) {
                        'meetings.index' => 'meetings.*', 'meetings.report' => 'meetings.report*', 'finance.purchases' => ['finance.purchases', 'purchases.*'], 'executive.index' => ['executive.index', 'executive.export'], 'strength.index' => ['strength.index', 'strength.export'], 'admin.accounts.index' => ['admin.accounts.*', 'admin.tasks', 'admin.staff'], 'admin.audit' => 'admin.audit*', 'lookups.index' => 'lookups.*', 'families.index' => ['families.*', 'people.index', 'people.show', 'people.edit', 'people.create', 'people.identity'],'checklists.index' => ['checklists.index', 'checklists.show', 'checklists.print'], 'finance.loans' => ['finance.loans', 'finance.payments', 'finance.show'], default => $route
                    }),
                ];
            }
        }

        return $out;
    }

    /**
     * X6.2: the phone's bottom bar: home, the requests list, a new application in the middle, then Reports (X6.4: a menu item of its own with the
     * data item's rule), or else the task board, or else the notices; each only when the sidebar offers it. The fifth button ("more")
     * opens the sidebar and is drawn by the layout.
     *
     * @param  array<string, list<array{key:string, icon:string, url:?string, current:bool, task:?string}>>  $nav
     * @return list<array{key:string, icon:string, url:string, current:bool}>
     */
    public static function bottomBar(array $nav): array
    {
        $items = collect($nav)->flatten(1)->filter(fn (array $item) => $item['url'] !== null)->keyBy('key');
        $second = $items->has('reports') ? 'reports' : ($items->has('tasks') ? 'tasks' : 'notifications');

        return collect(['home', 'requests', 'new_application', $second])->map(fn (string $key) => $items->get($key))->filter()->values()->all();
    }
}
