<?php

namespace App\Support;

use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Reports\Search\SearchModes;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;

/**
 * W4 (owner, Dec 2026): «البحث الذكي» — one place for search and analysis. Two Livewire components draw it over the same sources, filters,
 * search words and cities: App\Livewire\PivotWorkbench (/analyze: «جدول» and «رسم») and App\Livewire\ExplorePage (/explore: «سجلات»).
 * Both include the same head (resources/views/smart-search/head.blade.php), so each control is on screen once whatever the mode.
 *
 * «المحفوظة» (saved): the ready views (ExplorePresets: the presets and the 15 statistics axes, finance ones for loans and instalments)
 * grouped by section, and the saved views the account may open (its own and the ones colleagues shared). Only sources the account
 * reads are listed; every entry is an address with keys and ids only (the page rechecks everything when it opens).
 */
final class SmartSearch
{
    /** Route patterns of the screen (its menu item is current on any of them). */
    public const ROUTES = ['analyze', 'explore.*', 'projects.*', 'data.*'];

    /** The modes of the view switch: the workbench draws «جدول» and «رسم», the records list «سجلات». */
    public const MODES = ['table', 'chart'];

    /**
     * @return list<array{key: string, label: string, items: list<array{label: string, href: string, mode: string, hint: ?string}>}>
     */
    public static function saved(WebAccount $account): array
    {
        $locale = app()->getLocale();
        $readable = DatasetRegistry::readableBy($account);
        $groups = [];

        $views = SavedView::query()->with('account:id,username')->whereIn('dataset', array_keys($readable))
            ->where(fn ($q) => $q->where('kind', 'report')->orWhere(fn ($q) => $q->where('kind', 'view')->where('dataset', 'projects')))
            ->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('is_shared', true))
            ->orderByRaw('CASE WHEN account_id = ? THEN 0 ELSE 1 END', [$account->id])->orderBy('name')->limit(200)->get();
        if ($views->isNotEmpty()) {
            $groups[] = ['key' => 'mine', 'label' => __('smart.saved_mine'), 'items' => $views->map(fn (SavedView $v) => [
                'label' => $v->name,
                'href' => route('analyze', ['locale' => $locale, 'view' => $v->id]),
                'mode' => self::viewMode($v),
                'hint' => $readable[$v->dataset]->label().($v->account_id !== $account->id ? ' · '.__('hc.view_shared_by', ['name' => (string) $v->account?->username]) : ''),
            ])->values()->all()];
        }

        foreach ($readable as $key => $dataset) {
            $axes = ExplorePresets::axes($key);
            if ($axes !== []) {
                $groups[] = ['key' => $key.'-axes', 'label' => $dataset->label().' · '.__('data.axes_title'),
                    'items' => array_map(fn (array $p) => self::preset($dataset, $p, __('statistics.axes.'.$p['axis'])), $axes)];
            }
            $presets = ExplorePresets::for($key);
            if ($presets !== []) {
                $groups[] = ['key' => $key, 'label' => $dataset->label(),
                    'items' => array_map(fn (array $p) => self::preset($dataset, $p, __('explore.q.'.$key.'.'.$p['key'])), $presets)];
            }
        }

        return $groups;
    }

    /** A saved view's mode: a plain list (or one saved from the records) opens as records, a chart as a chart, the rest as a table. */
    public static function viewMode(SavedView $view): string
    {
        $spec = is_array($view->spec) ? $view->spec : [];
        if ($view->kind === 'view' || ($spec['explore_view'] ?? null) === 'list') {
            return 'records';
        }
        $chart = is_array($spec['analyze'] ?? null) ? ($spec['analyze']['chart'] ?? false) === true : ($spec['explore_view'] ?? null) === 'chart';

        return $chart ? 'chart' : 'table';
    }

    /** @return array{label: string, href: string, mode: string, hint: ?string} */
    private static function preset(Dataset $dataset, array $preset, string $label): array
    {
        $locale = app()->getLocale();
        if ($preset['view'] === 'list') {
            $filters = [];
            foreach ($preset['filters'] as $f) {
                $filters[$f['field']] = ['op' => $f['op'], 'values' => $f['values']];
            }

            return ['label' => $label, 'mode' => 'records', 'hint' => null,
                'href' => route('explore.index', ['locale' => $locale, 'ds' => $dataset->key(), 's' => Sections::sectionForSource($dataset->key()), ...($filters === [] ? [] : ['f' => $filters])])];
        }

        return ['label' => $label, 'mode' => $preset['view'] === 'chart' ? 'chart' : 'table', 'hint' => null,
            'href' => route('analyze', ['locale' => $locale, 'ds' => $dataset->key(), 'preset' => $preset['key']])];
    }

    /**
     * The source switch: the main sources, then the search types in their groups (the data page's own order). $withMoved also lists the
     * sources that moved to their own section (the loans: the workbench counts them).
     *
     * @param  array<string, Dataset>  $readable
     * @return array{datasets: array<string, string>, searchSources: array<string, array<string, string>>}
     */
    public static function sourceOptions(array $readable, string $current, bool $withMoved): array
    {
        $datasets = [];
        $groups = [];
        foreach ($readable as $key => $dataset) {
            $shown = (DatasetRegistry::listed($key) && ($withMoved || ! in_array($key, DatasetRegistry::MOVED, true))) || $key === $current;
            if (! $shown) {
                continue;
            }
            if ($dataset->group() === '') {
                $datasets[$key] = $dataset->label();
            } else {
                $groups[$dataset->group()][$key] = $dataset->label();
            }
        }
        $ordered = [];
        foreach (SearchModes::GROUPS as $group) {
            if (isset($groups[$group])) {
                $ordered[$group] = $groups[$group];
            }
        }

        return ['datasets' => $datasets, 'searchSources' => $ordered];
    }

    /** The «تحليل» button of a section's list: the Smart search on that source, when the account reads it (null: no button). */
    public static function analyzeUrl(?WebAccount $account, string $source): ?string
    {
        if ($account === null || ! isset(DatasetRegistry::readableBy($account)[$source])) {
            return null;
        }

        return route('analyze', ['locale' => app()->getLocale(), 'ds' => $source]);
    }
}
