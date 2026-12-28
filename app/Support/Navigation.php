<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\FollowUp\MySteps;
use App\Services\Search\GlobalSearch;
use App\Support\Datasets\ProjectsDataset;
use Illuminate\Support\Facades\Route;

/**
 * X17.1 (owner, 28 December 2026): the sidebar. Five daily items always visible, then six groups by kind of work. An item shows when the account
 * holds its capability in at least one city (or by its `gate`); `manage` is the capability that changes its records, and an account without it in
 * any city reads "view only" beside the item. `match` = the route patterns of its pages. `hidden` items have no line in the sidebar: their pages
 * are tabs of another item, inside the "New" menu or in the bell, and stay findable by name in the search box.
 */
final class Navigation
{
    /** Every group is open for an account with at most this many items. */
    public const OPEN_ALL = 16;

    public const GROUPS = [
        'main' => [
            ['key' => 'home', 'icon' => 'home', 'route' => 'home', 'capability' => 'projects.view'],
            // X13.1b: the team's files and their follow-up steps on one screen (it replaced the old task board, whose address now leads here).
            // Its `badge`: the files waiting for the account's own step (MySteps).
            ['key' => 'follow', 'icon' => 'path', 'route' => 'follow.index', 'capability' => 'tasks.view'],
            ['key' => 'agenda', 'icon' => 'calendar', 'route' => 'agenda.index', 'capability' => 'tasks.view'], // X13.2
            ['key' => 'plan', 'icon' => 'trend', 'route' => 'plan.index', 'capability' => 'tasks.view'], // X13.3
            // X6.4: «التقارير» summarises (App\Support\DataHub); shown when some dataset is readable, like the data page.
            ['key' => 'reports', 'icon' => 'chart', 'route' => 'reports.documents', 'capability' => 'reports.view', 'gate' => 'hub'],
            // Owner, 21 Dec 2026: the data page left the menus; its sources are tabs of their sections (Sections).
            ['key' => 'data', 'icon' => 'table', 'route' => 'explore.index', 'capability' => 'reports.view', 'gate' => 'hub', 'hidden' => true],
            // The notices are the bell of the top row (the same capability, NotificationInboxService::cities).
            ['key' => 'notifications', 'icon' => 'bell', 'route' => 'notifications.index', 'capability' => 'notifications.view', 'hidden' => true],
        ],
        'applications' => [
            // Owner, 21 Dec 2026: the requests list is the data page's projects source (its stage tabs are the application path).
            ['key' => 'requests', 'icon' => 'folder', 'route' => 'explore.index', 'capability' => 'projects.view', 'gate' => 'requests', 'match' => ['projects.*', 'applications.*']],
            // Opens on the families view; the individuals view is its second tab.
            ['key' => 'people', 'icon' => 'users', 'route' => 'families.index', 'capability' => 'people.view', 'manage' => 'people.manage',
                'match' => ['families.*', 'people.index', 'people.show', 'people.edit', 'people.create', 'people.identity']],
            ['key' => 'checklist', 'icon' => 'clipboard', 'route' => 'checklists.index', 'capability' => 'assessments.view', 'manage' => 'assessments.manage', 'match' => ['checklists.*']],
            // X9.5: the list of all project strength assessments (each row opens the project's assessment page).
            ['key' => 'strength', 'icon' => 'trend', 'route' => 'strength.index', 'capability' => 'projects.view', 'match' => ['strength.*']],
            ['key' => 'map', 'icon' => 'map', 'route' => 'map.index', 'capability' => 'projects.view'],
            ['key' => 'papers', 'icon' => 'printer', 'route' => 'papers.index', 'capability' => 'projects.view', 'match' => ['papers.*']],
            ['key' => 'attachments', 'icon' => 'clip', 'route' => 'attachments.index', 'capability' => 'attachments.download'],
            ['key' => 'national_number', 'icon' => 'id', 'route' => 'people.national', 'capability' => 'people.manage'],
            // In the "New" menu (App\Support\NewMenu), not in the sidebar.
            ['key' => 'new_application', 'icon' => 'plus', 'route' => 'applications.create', 'capability' => 'applications.manage', 'gate' => 'write', 'hidden' => true],
            ['key' => 'quick_add', 'icon' => 'plus', 'route' => 'quick-add', 'capability' => 'projects.view', 'gate' => 'add', 'hidden' => true], // X7 T6
        ],
        'finance' => [
            // M4.9: one item holds the loans, the instalment schedule and the analysis (tabs).
            ['key' => 'loans', 'icon' => 'wallet', 'route' => 'finance.loans', 'capability' => 'finance.view', 'manage' => 'finance.manage', 'match' => ['finance.loans', 'finance.payments', 'finance.show']],
            // X15: waive the instalments of a month for a whole city, a donor group or one project.
            ['key' => 'waivers', 'icon' => 'coins', 'route' => 'waivers.index', 'capability' => 'finance.waive'],
            ['key' => 'funding', 'icon' => 'bank', 'route' => 'funding.index', 'capability' => 'funding.manage'],
        ],
        'legal' => [
            // X13.4: the lawyer's queue and the logistics queue, each paper printed from its row.
            ['key' => 'legal_queue', 'icon' => 'scales', 'route' => 'legal-queue.index', 'capability' => 'legal_queue.manage'],
            ['key' => 'executive_files', 'icon' => 'folder', 'route' => 'executive.index', 'capability' => 'executive_files.view', 'manage' => 'executive_files.manage', 'match' => ['executive.*']],
        ],
        'logistics' => [
            ['key' => 'logistics_queue', 'icon' => 'truck', 'route' => 'logistics-queue.index', 'capability' => 'logistics_queue.manage'],
            ['key' => 'purchases', 'icon' => 'cart', 'route' => 'finance.purchases', 'capability' => 'purchasing.view', 'manage' => 'purchasing.manage', 'match' => ['finance.purchases', 'purchases.*', 'purchasing.*']],
            ['key' => 'restored', 'icon' => 'return', 'route' => 'restored.index', 'capability' => 'restored.view', 'manage' => 'restored.manage', 'match' => ['restored.*']],
        ],
        'field' => [
            // ONE item for the Kobo forms and the visit pages: each is a tab with its own rule, and the item opens the first tab allowed (App\Support\VisitsHub).
            ['key' => 'visits', 'icon' => 'calendar', 'route' => 'visits.schedule', 'capability' => 'visits.view', 'gate' => 'visits_hub', 'manage' => 'visits.manage'],
            ['key' => 'kobo', 'icon' => 'map', 'route' => 'kobo.index', 'capability' => 'visits.manage', 'hidden' => true],
            ['key' => 'visit_schedule', 'icon' => 'calendar', 'route' => 'visits.schedule', 'capability' => 'visits.view', 'gate' => 'visit_schedule', 'hidden' => true],
            ['key' => 'special_cases', 'icon' => 'star', 'route' => 'special-cases.index', 'capability' => 'special_cases.view', 'manage' => 'special_cases.manage', 'match' => ['special-cases.*']],
            // The meetings statistics are its second tab.
            ['key' => 'meetings', 'icon' => 'meeting', 'route' => 'meetings.index', 'capability' => 'profession_meetings.view', 'manage' => 'profession_meetings.manage', 'match' => ['meetings.*']],
            ['key' => 'meetings_report', 'icon' => 'chart', 'route' => 'meetings.report', 'capability' => 'profession_meetings.view', 'hidden' => true],
            ['key' => 'complaints', 'icon' => 'flag', 'route' => 'complaints.index', 'capability' => 'complaints.manage'],
        ],
        'admin' => [
            ['key' => 'accounts', 'icon' => 'shield', 'route' => 'admin.accounts.index', 'capability' => 'accounts.manage', 'match' => ['admin.accounts.*', 'admin.tasks', 'admin.staff']],
            ['key' => 'lookups', 'icon' => 'layers', 'route' => 'lookups.index', 'capability' => 'lookups.manage', 'match' => ['lookups.*']],
            ['key' => 'audit', 'icon' => 'clock', 'route' => 'admin.audit', 'capability' => 'accounts.manage', 'match' => ['admin.audit*']],
        ],
    ];

    /**
     * Every item the account may open, the hidden ones included. `readonly` = it changes nothing there in any city; `badge` = a count drawn beside the item.
     *
     * @return array<string, list<array{key: string, icon: string, url: ?string, current: bool, hidden: bool, readonly: bool, badge: ?int}>>
     */
    public static function for(WebAccount $account): array
    {
        $access = app(AccountAccess::class);
        $held = [];
        $holds = function (string $capability) use ($access, $account, &$held): bool {
            return $held[$capability] ??= $access->cities($account, $capability)->isNotEmpty();
        };
        // A section's tabs and the data page share a route: `s=` says which menu item is current.
        $sectionItem = request()->routeIs('explore.index') ? Sections::item(request()->query('s')) : null;
        $sectionItem ??= request()->routeIs('ready-reports') ? Sections::item(request()->route('section')) : null;
        $locale = ['locale' => app()->getLocale()];
        $out = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $item) {
                $route = $item['route'];
                $match = $item['match'] ?? [$route];
                if (! Route::has($route)) {
                    continue;
                }
                $url = match ($item['gate'] ?? null) {
                    'requests' => $access->citiesWithAll($account, (new ProjectsDataset)->viewCapabilities())->isNotEmpty() ? route($route, $locale + ['s' => 'requests', 'ds' => 'projects']) : null,
                    'hub' => $item['key'] === 'reports' ? DataHub::entry($account) : (DataHub::allows($account, 'data') ? route($route, $locale) : null),
                    'visits_hub' => VisitsHub::entry($account),
                    'visit_schedule' => VisitsHub::allows($account, 'schedule') ? route($route, $locale) : null,
                    // Shown when some city allows at least one add action (GlobalSearch::ADD_ACTIONS).
                    'add' => app(GlobalSearch::class)->addCities($account) !== [] ? route($route, $locale) : null,
                    // The application form needs applications.manage and people.manage in one city (ApplicationService::cities).
                    'write' => app(ApplicationService::class)->cities($account) !== [] ? route($route, $locale) : null,
                    default => $holds($item['capability']) ? route($route, $locale) : null,
                };
                if ($url === null) {
                    continue;
                }
                $hidden = $item['hidden'] ?? false;
                $out[$group][] = [
                    'key' => $item['key'], 'icon' => $item['icon'], 'url' => $url, 'hidden' => $hidden,
                    // The last count that Today or the follow-up page worked out; nothing is computed for the menu.
                    'badge' => $item['key'] === 'follow' ? app(MySteps::class)->cachedCount($account) : null,
                    'readonly' => isset($item['manage']) && ! $holds($item['manage']),
                    'current' => $item['key'] === $sectionItem || match ($item['key']) {
                        'data' => request()->routeIs(...DataHub::DATA_ROUTES) && ! request()->routeIs('projects.*') && $sectionItem === null,
                        'reports' => request()->routeIs(...DataHub::REPORT_ROUTES),
                        'visits' => request()->routeIs(...VisitsHub::ROUTES),
                        default => ! $hidden && request()->routeIs(...$match),
                    },
                ];
            }
        }

        return $out;
    }

    /**
     * The groups as the sidebar draws them, without the hidden items. All are open for an account with few items (OPEN_ALL); otherwise only the group
     * of the current page, and for an account administrator the requests when no group holds it.
     *
     * @param  array<string, list<array<string, mixed>>>  $nav
     * @return array<string, array{items: list<array<string, mixed>>, open: bool}>
     */
    public static function sidebar(array $nav): array
    {
        $shown = array_filter(array_map(fn (array $items) => array_values(array_filter($items, fn (array $item) => ! $item['hidden'])), $nav));
        $all = array_merge(...array_values($shown ?: [[]]));
        $few = count($all) <= self::OPEN_ALL;
        $groups = array_diff_key($shown, ['main' => true]);
        $here = array_filter($groups, fn (array $items) => in_array(true, array_column($items, 'current'), true));
        $fallback = $here === [] && in_array('accounts', array_column($all, 'key'), true) ? 'applications' : null;
        $out = [];
        foreach ($shown as $group => $items) {
            $out[$group] = ['items' => $items, 'open' => $group === 'main' || $few || isset($here[$group]) || $group === $fallback];
        }

        return $out;
    }

    /**
     * The phone's bottom bar: Today, the follow-up (or else the requests), "New" in the middle for an account with something to add, then Reports
     * (or else the agenda, or else the requests). The last button ("more") opens the drawer with every item and is drawn by the layout.
     *
     * @param  array<string, list<array<string, mixed>>>  $nav
     * @return list<array{key: string, icon: string, url: ?string, current: bool}> the key `new` opens the "New" panel and has no address
     */
    public static function bottomBar(array $nav, bool $new = false): array
    {
        $items = collect($nav)->flatten(1)->reject(fn (array $item) => $item['hidden'])->keyBy('key');
        $first = fn (string ...$keys) => collect($keys)->map(fn (string $key) => $items->get($key))->filter()->first();

        return collect([
            $items->get('home'),
            $first('follow', 'requests'),
            $new ? ['key' => 'new', 'icon' => 'plus', 'url' => null, 'current' => false] : null,
            $first('reports', 'agenda', 'requests'),
        ])->filter()->unique('key')->values()->all();
    }
}
