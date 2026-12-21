<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Support\Datasets\DatasetRegistry;

/**
 * Owner, 21 Dec 2026: the data page's sources live inside the section they belong to, as its tabs (first step towards retiring the
 * general search page). A tab is the data page with that source (`explore.index?s=<section>&ds=<source>`), so its totals, filters,
 * columns and downloads are the data page's own. Only the sources the account may read are offered.
 */
final class Sections
{
    public const SOURCES = [
        'requests' => ['projects', 'search_materials', 'search_project_power', 'search_attachments', 'search_checklists', 'search_strength'],
        'people' => ['family_members', 'search_educations', 'search_work_experiences', 'search_current_works', 'search_courses', 'search_goals',
            'search_assets', 'search_losses', 'search_illness', 'search_home_power', 'search_relief_aids', 'search_aid_sources'],
    ];

    /** @return list<array{key: string, label: string, url: string}> */
    public static function tabs(string $section, WebAccount $account): array
    {
        $readable = DatasetRegistry::readableBy($account);
        $locale = app()->getLocale();
        $out = [];
        if ($section === 'people') { // the two lists the section already had
            foreach (['families' => 'families.index', 'individuals' => 'people.index'] as $key => $route) {
                $out[] = ['key' => $key, 'label' => __('families.view_'.$key), 'url' => route($route, ['locale' => $locale])];
            }
        }
        foreach (self::SOURCES[$section] ?? [] as $key) {
            if (isset($readable[$key])) {
                $out[] = ['key' => $key, 'label' => $key === 'projects' ? __('hc.nav_requests') : $readable[$key]->label(),
                    'url' => route('explore.index', ['locale' => $locale, 's' => $section, 'ds' => $key])];
            }
        }

        return $out;
    }
}
