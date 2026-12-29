<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\Project;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use Illuminate\Support\Facades\DB;

/**
 * What the account pinned to its home page, in its saved order (X11, table `desk_layouts`). A layout is an ordered list of
 * ['key' => ..., 'hidden' => bool]; a key is `saved:<id>` (the account's own saved view or report), `project:<id>` (a project the
 * account follows) or one of CARDS. Since X17.1.4 the page has one arrangement by role, so CARDS are no longer shown; they stay in the
 * stored layout, where the accounts arranged them. Whatever is stored or sent by the browser is checked against what the account
 * may see now on every read, so a layout never shows anything by itself. The row is written on the first change only.
 */
final class DeskArrangement
{
    /** The cards of the desk before X17.1.4, kept in the stored layouts; saved views and followed projects go after the first five. */
    public const CARDS = ['waiting', 'states', 'facts', 'files', 'agenda', 'cities', 'recent'];

    public const MAX_PINS = 6;

    public function __construct(private AccountAccess $access, private DeskSummary $desk) {}

    /** @return list<array{key: string, hidden: bool, added?: true}> */
    public function layout(WebAccount $account): array
    {
        $stored = $this->stored($account);
        $saved = $this->desk->savedItems($account)->map(fn ($item) => 'saved:'.$item->id)->all();
        $pinned = $this->readable($account, array_values(array_filter(array_column($stored, 'key'), fn ($key) => str_starts_with($key, 'project:'))));
        $available = [...array_slice(self::CARDS, 0, 5), ...$pinned, ...$saved, ...array_slice(self::CARDS, 5)];

        $out = [];
        foreach ($stored as $item) {
            if (in_array($item['key'], $available, true)) {
                $out[$item['key']] ??= $item;
            }
        }
        foreach ($available as $key) {
            $out[$key] ??= ['key' => $key, 'hidden' => false];
        }

        return array_values($out);
    }

    public function setHidden(WebAccount $account, string $key, bool $hidden): void
    {
        $this->save($account, array_map(fn ($item) => $item['key'] === $key ? ['hidden' => $hidden] + $item : $item, $this->layout($account)));
    }

    public function hasView(WebAccount $account, int $view): bool
    {
        return in_array(['saved:'.$view, false], array_map(fn ($item) => [$item['key'], $item['hidden']], $this->layout($account)), true);
    }

    /**
     * Puts one of the account's own saved views on the desk; it then stays even when it is past the first SAVED_LIMIT items.
     * False when it may not be added (not the account's own, or the desk already shows SAVED_LIMIT saved cards).
     */
    public function addView(WebAccount $account, int $view): bool
    {
        if ($this->hasView($account, $view)) {
            return true;
        }
        $shown = count(array_filter($this->layout($account), fn ($item) => ! $item['hidden'] && $this->kind($item['key']) === 'saved'));
        if ($shown >= DeskSummary::SAVED_LIMIT || ! SavedView::query()->where('account_id', $account->id)->whereKey($view)->exists()) {
            return false;
        }
        $key = 'saved:'.$view;
        $layout = $this->layout($account);
        $at = array_search($key, array_column($layout, 'key'), true);
        $item = ['key' => $key, 'hidden' => false, 'added' => true];
        // A card already in the arrangement keeps its place; a new one goes right after "waiting on me".
        $at === false ? array_splice($layout, min(1, count($layout)), 0, [$item]) : $layout[$at] = $item;
        $this->save($account, $layout);

        return true;
    }

    /** Takes a saved view off the desk (it stays saved, and waits among the hidden cards). */
    public function removeView(WebAccount $account, int $view): void
    {
        $this->setHidden($account, 'saved:'.$view, true);
    }

    public function isPinned(WebAccount $account, int $project): bool
    {
        return in_array('project:'.$project, array_column($this->stored($account), 'key'), true);
    }

    /** Follows or unfollows a project. False when it may not be followed (not readable, or the desk already holds MAX_PINS). */
    public function togglePin(WebAccount $account, int $project): bool
    {
        $key = 'project:'.$project;
        $layout = $this->layout($account);

        if ($this->isPinned($account, $project)) {
            $this->save($account, array_values(array_filter($layout, fn ($item) => $item['key'] !== $key)));

            return true;
        }
        $pins = count(array_filter($layout, fn ($item) => $this->kind($item['key']) === 'project'));
        if ($pins >= self::MAX_PINS || $this->readable($account, [$key]) === []) {
            return false;
        }
        // Right after "waiting on me", where the account will look for it.
        array_splice($layout, min(1, count($layout)), 0, [['key' => $key, 'hidden' => false]]);
        $this->save($account, $layout);

        return true;
    }

    public function kind(string $key): string
    {
        return explode(':', $key, 2)[0];
    }

    /** @return list<array{key: string, hidden: bool}> */
    private function stored(WebAccount $account): array
    {
        $json = DB::table('desk_layouts')->where('account_id', $account->id)->value('layout');
        $items = is_string($json) ? json_decode($json, true) : null;

        return array_values(array_filter(array_map(
            fn ($item) => is_array($item) && is_string($item['key'] ?? null)
                ? ['key' => $item['key'], 'hidden' => (bool) ($item['hidden'] ?? false)] + (($item['added'] ?? false) === true ? ['added' => true] : []) : null,
            is_array($items) ? $items : [],
        )));
    }

    /**
     * The `project:<id>` keys whose project the account may read now.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function readable(WebAccount $account, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $cities = $this->access->cities($account, 'projects.view')->pluck('id')->all();
        $ids = Project::query()->whereIn('city_id', $cities)->whereIn('id', array_map(fn ($key) => (int) substr($key, 8), $keys))->pluck('id')->map(fn ($id) => 'project:'.$id)->all();

        return array_values(array_intersect($keys, $ids));
    }

    /** @param list<array{key: string, hidden: bool}> $layout */
    private function save(WebAccount $account, array $layout): void
    {
        $now = now();
        DB::table('desk_layouts')->upsert(
            [['account_id' => $account->id, 'layout' => json_encode(array_values($layout)), 'created_at' => $now, 'updated_at' => $now]],
            ['account_id'], ['layout', 'updated_at'],
        );
    }
}
