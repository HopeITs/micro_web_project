<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Support\Datasets\DatasetRegistry;

/**
 * Owner, 21 Dec 2026: the data page's sources live inside the section they belong to, as its tabs, and the data page leaves the menus.
 * A source tab is the data page with that source (`explore.index?s=<section>&ds=<source>`), so its totals, filters, columns and downloads
 * are the data page's own. A section's own pages come first. Only what the account may open is offered.
 * Sources without a tab already have their own page: installments (payment schedule), special cases.
 * X16: requests and people keep no detail tabs (they repeated the conditions and the other pages). Their detail lists (`more`)
 * are opened from «أعداد ومجاميع» by choosing the source; the open one shows as a tab while it is open.
 */
final class Sections
{
    /** title: the section's heading; item: the sidebar item it belongs to; pages: tab key => [route, label, capability]. */
    public const ALL = [
        'requests' => ['title' => 'hc.nav_requests', 'item' => 'requests', 'pages' => [],
            'sources' => ['projects'],
            'more' => ['search_materials', 'search_project_power', 'search_attachments', 'search_checklists', 'search_strength']],
        'people' => ['title' => 'people.title', 'item' => 'people',
            'pages' => ['families' => ['families.index', 'families.view_families', 'people.view']],
            'sources' => ['people'],
            'more' => ['family_members', 'search_educations', 'search_work_experiences', 'search_current_works', 'search_courses', 'search_goals',
                'search_assets', 'search_losses', 'search_illness', 'search_home_power', 'search_relief_aids', 'search_aid_sources']],
        'finance' => ['title' => 'hc.group_finance', 'item' => 'loans',
            'pages' => ['loans' => ['finance.loans', 'hc.tab_loans', 'finance.view'], 'payments' => ['finance.payments', 'hc.nav_payments', 'finance.manage']],
            'sources' => ['search_loans']],
        // Its pages are the tabs of VisitsHub: the Kobo forms, the schedule, the results and the statistics.
        'visits' => ['title' => 'hc.nav_visits', 'item' => 'visits', 'pages' => [],
            'sources' => ['search_kobo', 'search_visit_dates', 'search_me_visits']],
        // X17.1: the Kobo forms were a section of their own; its old addresses (`s=kobo`) open the visits section.
        'kobo' => ['title' => 'hc.nav_visits', 'item' => 'visits', 'pages' => [], 'sources' => [], 'as' => 'visits'],
        'meetings' => ['title' => 'hc.nav_meetings', 'item' => 'meetings', 'pages' => ['meetings' => ['meetings.index', 'hc.nav_meetings', 'profession_meetings.view'], 'statistics' => ['meetings.report', 'hc.nav_meetings_report', 'profession_meetings.view']],
            'sources' => ['search_meetings']],
    ];

    /** The owning section, including datasets whose section uses a dedicated list page. */
    public static function sectionForSource(string $source): ?string
    {
        if ($source === 'installments') {
            return 'finance';
        }
        foreach (self::ALL as $key => $section) {
            if (in_array($source, [...$section['sources'], ...$section['more'] ?? []], true)) {
                return $key;
            }
        }

        return null;
    }

    public static function has(mixed $section): bool
    {
        return is_string($section) && isset(self::ALL[$section]);
    }

    /** The sidebar item of a section, or null. */
    public static function item(mixed $section): ?string
    {
        return self::has($section) ? self::ALL[$section]['item'] : null;
    }

    /**
     * @param  string  $current  the open tab's key; a detail list of the section (`more`) is added while it is open
     * @return list<array{key: string, label: string, url: string}>
     */
    public static function tabs(string $section, WebAccount $account, string $current = ''): array
    {
        $section = self::ALL[$section]['as'] ?? $section;
        $readable = DatasetRegistry::readableBy($account);
        $locale = app()->getLocale();
        $out = [];
        if ($section === 'visits') {
            foreach (VisitsHub::tabs($account) as $tab) {
                $out[] = ['key' => $tab['key'], 'label' => $tab['label'], 'url' => $tab['url']];
            }
        }
        foreach (self::ALL[$section]['pages'] as $key => [$route, $label, $capability]) {
            if (app(AccountAccess::class)->cities($account, $capability)->isNotEmpty()) {
                $out[] = ['key' => $key, 'label' => __($label), 'url' => route($route, ['locale' => $locale])];
            }
        }
        $open = in_array($current, self::ALL[$section]['more'] ?? [], true) ? [$current] : [];
        foreach ([...self::ALL[$section]['sources'], ...$open] as $key) {
            if (isset($readable[$key])) {
                $out[] = ['key' => $key, 'label' => match ($key) {
                    'projects' => __('hc.nav_requests'),
                    'people' => __('families.view_individuals'),
                    'search_meetings' => __('hc.meeting_records'), // the meetings page holds the section's own name
                    default => $readable[$key]->label(),
                },
                    'url' => route('explore.index', ['locale' => $locale, 's' => $section, 'ds' => $key])];
            }
        }

        if (ReadyReports::for($section, $account) !== []) {
            $out[] = ['key' => 'ready', 'label' => __('hc.ready_reports'), 'url' => route('ready-reports', ['locale' => $locale, 'section' => $section])];
        }

        return $out;
    }
}
