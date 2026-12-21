<?php

namespace App\Services\Reports\Saved;

use App\Models\Report;
use App\Models\WebAccount;
use Illuminate\Validation\ValidationException;

/**
 * X16 "my report" (the report basket): the account's newest own report whose template key is "basket", an ordinary saved report
 * (ReportStore: same checks, audit, lock_version; no new table). Its first page is a cover holding its name (the computer adds the
 * cities and years; the date is written in its subtitle on every save); every other page holds one result (table, chart or numbers)
 * and an optional one-line comment (a note item). "+ to the report" on the analysis and data pages appends a page here without leaving.
 */
final class ReportBasket
{
    public const KEY = 'basket';

    /** The kinds a result may take: the editor's (table, bar, hbar, pie) and "number" (one card per row). */
    public const KINDS = ['table', 'bar', 'hbar', 'pie', 'number'];

    public const MAX_COMMENT = 300;

    public function __construct(private ReportStore $store) {}

    public function current(WebAccount $account): ?Report
    {
        return Report::query()->where('account_id', $account->id)->where('template_key', self::KEY)->orderByDesc('id')->first();
    }

    /** The number of results in the account's basket (0 without one). */
    public function count(WebAccount $account): int
    {
        $basket = Report::query()->where('account_id', $account->id)->where('template_key', self::KEY)->orderByDesc('id')->first(['id', 'pages']);

        return $basket === null ? 0 : count(self::results((array) $basket->pages));
    }

    /** A new empty basket (an older one stays among the person's reports). */
    public function start(WebAccount $account): Report
    {
        $base = __('basket.name', ['date' => now()->locale(app()->getLocale())->translatedFormat('j F Y')]);
        $name = $base;
        for ($n = 2; Report::query()->where('account_id', $account->id)->where('name', $name)->exists(); $n++) {
            $name = $base.' ('.$n.')';
        }

        return $this->store->create($account, $name, self::KEY, [], [self::cover($name)]);
    }

    /**
     * Appends a result handed over by the analysis or data page ({item, page_title?, cities?}, see ExplorePage::addToReport) as a page
     * at the end. A first result may set the basket's cities (only those the account may name). Returns the new number of results.
     *
     * @throws ValidationException
     */
    public function add(WebAccount $account, array $incoming): int
    {
        $basket = $this->current($account) ?? $this->start($account);
        $pages = array_values((array) $basket->pages);
        if (count($pages) >= ReportDefinition::MAX_PAGES) {
            throw ValidationException::withMessages(['pages' => __('report_saved.errors.pages', ['max' => ReportDefinition::MAX_PAGES])]);
        }
        $item = (array) $incoming['item'];
        $title = trim((string) ($incoming['page_title'] ?? '')) !== '' ? (string) $incoming['page_title'] : (string) ($item['title'] ?? __('basket.result'));
        $params = (array) $basket->params;
        $changes = [];
        if (self::results($pages) === [] && is_array($incoming['cities'] ?? null) && $incoming['cities'] !== []) {
            $params['cities'] = array_values(array_intersect(array_map('intval', $incoming['cities']), $this->store->cities($account)));
            $changes['params'] = $params;
        }
        $pages[] = ['type' => 'page', 'title' => mb_substr($title, 0, ReportDefinition::MAX_TITLE), 'items' => [$item]];
        $this->store->update($account, (int) $basket->id, (int) $basket->lock_version, $changes + ['pages' => $pages]);

        return count(self::results($pages));
    }

    public static function cover(string $name): array
    {
        return ['type' => 'cover', 'title' => mb_substr($name, 0, ReportDefinition::MAX_TITLE),
            'subtitle' => now()->locale(app()->getLocale())->translatedFormat('j F Y')];
    }

    /** @return array<int, array> the pages holding a result, by their index in the report */
    public static function results(array $pages): array
    {
        return array_filter($pages, fn ($page) => is_array($page) && ($page['type'] ?? null) === 'page' && self::main($page) !== null);
    }

    /** The index of the page's result (its first table, chart or cards over data). */
    public static function main(array $page): ?int
    {
        foreach (array_values((array) ($page['items'] ?? [])) as $i => $item) {
            if (in_array($item['type'] ?? null, ['table', 'chart', 'cards'], true) && is_array($item['data'] ?? null)) {
                return $i;
            }
        }

        return null;
    }

    public static function kindOf(array $item): string
    {
        return match ($item['type'] ?? null) {
            'chart' => (string) $item['chart'],
            'cards' => 'number',
            default => 'table',
        };
    }

    /** The page's comment: its first note after the result. */
    public static function commentIndex(array $page): ?int
    {
        foreach (array_values((array) ($page['items'] ?? [])) as $i => $item) {
            if (($item['type'] ?? null) === 'note' && ! isset($item['numbers'])) {
                return $i;
            }
        }

        return null;
    }
}
