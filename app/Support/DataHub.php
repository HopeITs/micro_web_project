<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Support\Facades\Route;

/**
 * X6.4 (owner, 3 Dec 2026: "move the reports to a place separate from search and filtering"): two places, two menu items.
 *   data      the data page (explore.index): search, filter, saved views, columns, table, download   — at least one dataset readable
 *   reports   the Reports area, whose header and tabs this class gives:
 *               summary   the quick summary (pivot, chart, statistics axes, ready questions)       — at least one dataset readable
 *               reports   the report documents (X6.3: templates, pages, PowerPoint / Word / PDF)   — at least one dataset readable
 * Every entry keeps the one rule the single "Data & reports" page had (DatasetRegistry::readableBy), so no role gains or loses access.
 */
final class DataHub
{
    /** The tabs of the Reports area, in order. */
    public const TABS = [
        'analysis' => ['route' => 'analyze', 'icon' => 'chart', 'match' => 'analyze'],
        // W4: the quick summary became «البحث الذكي» (App\Support\SmartSearch); its old address redirects there.
        // X6.3 R3: the report documents (paged reports from a template or a question; ReportStore's rule: some dataset readable in some city).
        'reports' => ['route' => 'reports.documents', 'icon' => 'file', 'match' => 'reports.documents'],
    ];

    /** Route patterns of the data page (its menu item is current on any of them). */
    public const DATA_ROUTES = ['explore.*', 'projects.*', 'data.*'];

    /** Route patterns of the Reports area. */
    public const REPORT_ROUTES = ['reports.*', 'analyze'];

    /** @return list<array{key: string, url: string, icon: string, current: bool}> the Reports tabs the account may open, in order */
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
            'data', 'summary', 'reports', 'analysis' => DatasetRegistry::readableBy($account) !== [],
            default => false,
        };
    }

    /** The first Reports tab the account may open (the Reports menu item's target), or null when none. */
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
