<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\Field\VisitorStatisticsService;
use App\Services\Field\VisitResultsService;
use App\Services\Field\VisitScheduleService;
use App\Services\Kobo\KoboReadService;
use Illuminate\Support\Facades\Route;

/**
 * X17.1: the Kobo visit forms are its first tab, for the holders of visits.manage (KoboReadService::cities); the menu item opens the first tab allowed,
 * so an account that holds only one of the two rules still has its page.
 * X4 W3b: the visit schedule, the visit results and the visitor statistics are tabs of ONE "Visits" page with one menu item
 * (same pattern as DataHub). A tab is offered only where its page opens: the rule is the page's own service (`cities()`), so
 * the menu never offers a page that answers 403 (the old items asked for one capability while the pages need several).
 */
final class VisitsHub
{
    public const TABS = [
        'kobo' => ['route' => 'kobo.index', 'icon' => 'clipboard', 'service' => KoboReadService::class, 'label' => 'hc.nav_kobo'],
        'schedule' => ['route' => 'visits.schedule', 'icon' => 'calendar', 'service' => VisitScheduleService::class, 'label' => 'hc.nav_visit_schedule'],
        'results' => ['route' => 'visits.results', 'icon' => 'route', 'service' => VisitResultsService::class, 'label' => 'hc.nav_visit_results'],
        'statistics' => ['route' => 'visits.statistics', 'icon' => 'chart', 'service' => VisitorStatisticsService::class, 'label' => 'hc.nav_visitor_statistics'],
    ];

    /** Route patterns that belong to the hub (the sidebar marks its one item as current on any of them). */
    public const ROUTES = ['visits.*', 'kobo.*'];

    /** @return list<array{key: string, url: string, icon: string, label: string, current: bool}> the tabs the account may open, in order */
    public static function tabs(WebAccount $account): array
    {
        $out = [];
        foreach (self::TABS as $key => $tab) {
            if (! Route::has($tab['route']) || ! self::allows($account, $key)) {
                continue;
            }
            $out[] = [
                'key' => $key, 'icon' => $tab['icon'], 'label' => __($tab['label']),
                'url' => route($tab['route'], ['locale' => app()->getLocale()]),
                'current' => request()->routeIs($tab['route']),
            ];
        }

        return $out;
    }

    public static function allows(WebAccount $account, string $key): bool
    {
        return isset(self::TABS[$key]) && app(self::TABS[$key]['service'])->cities($account)->isNotEmpty();
    }

    /** The first tab the account may open (the sidebar item's target), or null when none. */
    public static function entry(WebAccount $account): ?string
    {
        return self::tabs($account)[0]['url'] ?? null;
    }
}
