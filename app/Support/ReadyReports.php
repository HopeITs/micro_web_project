<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;

/**
 * X16 M4: the ready reports of a section (finance, projects, visits, beneficiaries). No report of its own: each one is a ready view of
 * «البحث الذكي» (ExplorePresets), so it opens with the same numbers, permissions, "add to my report" and downloads.
 */
final class ReadyReports
{
    /** section => the sources whose ready views it lists. */
    public const SOURCES = [
        'requests' => ['projects'],
        'people' => ['people', 'family_members'],
        'finance' => ['installments', 'search_loans'],
        'visits' => ['search_visit_dates', 'search_me_visits'],
    ];

    /** The questions of a subject shown on the reports page; the rest are behind "all" (/ready/{section}). */
    public const SHOWN = 5;

    /** @return list<array{label: string, items: list<array{label: string, href: string, mode: string}>, more: int, href: string}> the ready questions of every subject the account reads */
    public static function bySubject(WebAccount $account): array
    {
        $out = [];
        foreach (array_keys(self::SOURCES) as $section) {
            $items = array_merge(...array_column(self::for($section, $account), 'items'), ...[[]]);
            if ($items !== []) {
                $out[] = ['label' => __(Sections::ALL[$section]['title']), 'items' => array_slice($items, 0, self::SHOWN), 'more' => max(0, count($items) - self::SHOWN),
                    'href' => route('ready-reports', ['locale' => app()->getLocale(), 'section' => $section])];
            }
        }

        return $out;
    }

    /** @return list<array{label: string, items: list<array{label: string, href: string, mode: string}>}> only the sources the account reads */
    public static function for(string $section, WebAccount $account): array
    {
        $readable = DatasetRegistry::readableBy($account);
        $groups = [];
        foreach (self::SOURCES[$section] ?? [] as $key) {
            if (! isset($readable[$key])) {
                continue;
            }
            $items = array_map(fn (array $p) => SmartSearch::preset($readable[$key], $p, __('explore.q.'.$key.'.'.$p['key'])), ExplorePresets::for($key));
            if ($items !== []) {
                $groups[] = ['label' => $readable[$key]->label(), 'items' => $items];
            }
        }

        return $groups;
    }
}
