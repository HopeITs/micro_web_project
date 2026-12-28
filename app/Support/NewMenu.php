<?php

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\Complaints\Complaints;
use App\Services\Kobo\OfflinePack;
use App\Services\RestoredItems\RestoredItemsService;
use App\Services\Search\GlobalSearch;
use Illuminate\Support\Facades\Route;

/**
 * X17.1: the "New" menu of the frame: what the account may really start, in some city, its most usual work first. Every entry asks the rule its
 * page asks again (the page's own service, or GlobalSearch::ADD_ACTIONS for what is added on one project), so an entry never ends in a refusal.
 * `#new` opens the list page's own "add" window (resources/js/app.js): the project is chosen there, as with the page's button.
 */
final class NewMenu
{
    private const ENTRIES = [
        'application' => ['icon' => 'plus', 'route' => 'applications.create'],
        'project' => ['icon' => 'folder', 'route' => 'quick-add'],
        'visit' => ['icon' => 'map', 'route' => 'kobo.index', 'window' => true],
        'visit_offline' => ['icon' => 'phone', 'route' => 'offline.visits'],
        'payment' => ['icon' => 'wallet', 'route' => 'quick-add', 'query' => ['kind' => 'finance']],
        'paper' => ['icon' => 'printer', 'route' => 'papers.index'],
        'executive' => ['icon' => 'scales', 'route' => 'executive.index', 'window' => true],
        'purchase' => ['icon' => 'cart', 'route' => 'finance.purchases', 'window' => true],
        'restored' => ['icon' => 'return', 'route' => 'restored.create'],
        'special_case' => ['icon' => 'star', 'route' => 'special-cases.index', 'window' => true],
        'complaint' => ['icon' => 'flag', 'route' => 'complaints.index', 'window' => true],
        'meeting' => ['icon' => 'meeting', 'route' => 'meetings.create'],
    ];

    /** The usual first entries of each kind of work; the first kind the account does decides. The others follow in the order of ENTRIES. */
    private const FIRST = [
        'application' => ['application', 'project', 'visit', 'payment', 'paper'],
        'payment' => ['payment', 'paper'],
        'executive' => ['paper', 'executive'],
        'purchase' => ['purchase', 'restored', 'paper'],
        'visit' => ['visit', 'visit_offline', 'special_case', 'complaint', 'meeting'],
    ];

    /** The papers are prepared by those who write what they hold; an account that only reads has no paper to make. */
    private const PAPER_WRITERS = ['finance.manage', 'people.manage', 'purchasing.manage', 'executive_files.manage'];

    /** @return list<array{key: string, label: string, icon: string, url: string}> empty = the account has nothing to add, so no button is shown */
    public static function for(WebAccount $account): array
    {
        $allowed = array_filter(self::ENTRIES, fn (array $entry, string $key) => Route::has($entry['route']) && self::allows($account, $key), ARRAY_FILTER_USE_BOTH);
        $first = array_intersect_key(self::FIRST, $allowed);
        $order = array_unique([...array_values($first)[0] ?? [], ...array_keys(self::ENTRIES)]);
        $out = [];
        foreach ($order as $key) {
            if (isset($allowed[$key])) {
                $entry = $allowed[$key];
                $out[] = ['key' => $key, 'label' => __('hc.new.'.$key), 'icon' => $entry['icon'],
                    'url' => route($entry['route'], ['locale' => app()->getLocale()] + ($entry['query'] ?? [])).(($entry['window'] ?? false) ? '#new' : '')];
            }
        }

        return $out;
    }

    private static function allows(WebAccount $account, string $key): bool
    {
        return match ($key) {
            'application' => app(ApplicationService::class)->cities($account) !== [],
            'project' => array_filter(array_keys(GlobalSearch::ADD_ACTIONS), fn (string $action) => self::canAdd($account, $action)) !== [], // GlobalSearch::addCities
            'visit' => app(AccountAccess::class)->citiesWithAll($account, ['applications.view', 'visits.view', 'visits.manage'])->isNotEmpty(),
            'visit_offline' => app(OfflinePack::class)->cities($account)->isNotEmpty(),
            'payment' => self::canAdd($account, 'loan'),
            'paper' => array_filter(self::PAPER_WRITERS, fn (string $writer) => app(AccountAccess::class)->citiesWithAll($account, ['projects.view', $writer])->isNotEmpty()) !== [],
            'executive' => self::canAdd($account, 'executive'),
            'purchase' => self::canAdd($account, 'purchasing'),
            'restored' => app(RestoredItemsService::class)->cities($account, true)->isNotEmpty(),
            'special_case' => self::canAdd($account, 'special_case'),
            'complaint' => app(Complaints::class)->entryCities($account)->isNotEmpty(),
            'meeting' => app(AccountAccess::class)->citiesWithAll($account, ['profession_meetings.view', 'profession_meetings.manage'])->isNotEmpty(),
            default => false,
        };
    }

    /** The account holds, in one city, a capability of every group the action needs (the rule of GlobalSearch::addCities, read from the grants already loaded). */
    private static function canAdd(WebAccount $account, string $action): bool
    {
        $access = app(AccountAccess::class);
        $cities = null;
        foreach (GlobalSearch::ADD_ACTIONS[$action]['need'] as $anyOf) {
            $held = collect($anyOf)->flatMap(fn (string $capability) => $access->cities($account, $capability)->pluck('id'));
            $cities = $cities === null ? $held : $cities->intersect($held);
        }

        return $cities !== null && $cities->isNotEmpty();
    }
}
