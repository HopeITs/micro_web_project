<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Support\Facades\Route;

/**
 * X4 W2 (owner decision 28 Nov 2026: "merge the concepts in one page without missing ideas"): the analytics pages are tabs of ONE
 * "Data & reports" page with one menu item and one header. Each tab keeps its own permission rule (the same ones the sidebar used):
 *   explore    the workspace (list, pivot, chart over the datasets)      — at least one dataset readable
 *   reports    the Reports page (X6.3)                                    — at least one dataset readable
 * X5.5: the downloads are on the workspace itself (as shown, or a whole source), no longer a tab.
 */
final class DataHub
{
    public const TABS = [
        'explore' => ['route' => 'explore.index', 'icon' => 'spark', 'match' => 'explore.*'],
        // X4 W3c: the old Statistics, Search and Report builder pages were removed (their content is the workspace); their addresses redirect.
        // X6.3 R3: the Reports page (paged reports from a template or a question; ReportStore's rule: some dataset readable in some city).
        'reports' => ['route' => 'reports.documents', 'icon' => 'chart', 'match' => 'reports.documents'],
    ];

    /** Route patterns that belong to the hub (the sidebar marks its one item as current on any of them). */
    public const ROUTES = ['explore.*', 'projects.*', 'reports.*', 'data.*'];

    /** @return list<array{key: string, url: string, icon: string, current: bool}> the tabs the account may open, in order */
    public static function tabs(WebAccount $account): array
    {
        $out = [];
        foreach (self::TABS as $key => $tab) {
            if (! Route::has($tab['route']) || ! self::allows($account, $key)) {
                continue;
            }
            $out[] = [
                'key' => $key, 'icon' => $tab['icon'],
                'url' => route($tab['route'], ['locale' => app()->getLocale()]),
                'current' => request()->routeIs($tab['match']),
            ];
        }

        return $out;
    }

    public static function allows(WebAccount $account, string $key): bool
    {
        return match ($key) {
            'explore', 'reports' => DatasetRegistry::readableBy($account) !== [],
            default => false,
        };
    }

    /** The first tab the account may open (the sidebar item's target), or null when none. */
    public static function entry(WebAccount $account): ?string
    {
        foreach (array_keys(self::TABS) as $key) {
            if (self::allows($account, $key) && Route::has(self::TABS[$key]['route'])) {
                return route(self::TABS[$key]['route'], ['locale' => app()->getLocale()]);
            }
        }

        return null;
    }
}
