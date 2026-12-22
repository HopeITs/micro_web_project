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
