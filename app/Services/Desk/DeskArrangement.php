<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\Project;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use Illuminate\Support\Facades\DB;

/**
 * Which cards "My desk" shows and in what order (X11, table `desk_layouts`). A layout is an ordered list of
 * ['key' => ..., 'hidden' => bool]; a key is one of CARDS, `saved:<id>` (the account's own saved view or report) or
 * `project:<id>` (a project the account follows). Whatever is stored or sent by the browser is checked against what the account
 * may see now on every read, so a layout never shows anything by itself. The row is written on the first change only.
 */
final class DeskArrangement
{
    /** The fixed cards, in their default order; saved views and followed projects go after the first five. */
    public const CARDS = ['waiting', 'states', 'facts', 'files', 'agenda', 'cities', 'recent'];

    /** Ready arrangements: the kinds each one shows. */
    public const PRESETS = [
        'essentials' => ['waiting', 'states', 'facts', 'files', 'agenda', 'saved', 'project', 'cities', 'recent'],
        'work' => ['waiting', 'states', 'files', 'agenda', 'project', 'saved'],
        'numbers' => ['facts', 'cities', 'saved'],
    ];

    public const MAX_PINS = 6;

    public function __construct(private AccountAccess $access, private DeskSummary $desk) {}

    /** @return list<array{key: string, hidden: bool}> */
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

    /** The shown cards take the order of `$keys`; hidden ones stay after them. Unknown keys are ignored. */
    public function reorder(WebAccount $account, array $keys): void
    {
        $layout = array_column($this->layout($account), null, 'key');
        $ordered = [];
        foreach ($keys as $key) {
            if (is_string($key) && isset($layout[$key])) {
                $ordered[$key] = $layout[$key];
            }
        }

        $this->save($account, array_values($ordered + $layout));
    }

    /** Moves a shown card one place up (-1) or down (+1) among the shown cards. */
    public function move(WebAccount $account, string $key, int $step): void
    {
        $shown = array_column(array_filter($this->layout($account), fn ($item) => ! $item['hidden']), 'key');
        $from = array_search($key, $shown, true);
        $to = $from === false ? false : $from + ($step < 0 ? -1 : 1);
        if ($to === false || ! isset($shown[$to])) {
            return;
        }
        [$shown[$from], $shown[$to]] = [$shown[$to], $shown[$from]];
        $this->reorder($account, $shown);
    }

    public function setHidden(WebAccount $account, string $key, bool $hidden): void
    {
        $this->save($account, array_map(fn ($item) => $item['key'] === $key ? ['key' => $key, 'hidden' => $hidden] : $item, $this->layout($account)));
    }

    public function preset(WebAccount $account, string $name): void
    {
        $kinds = self::PRESETS[$name] ?? null;
        if ($kinds === null) {
            return;
        }
        $rank = fn (array $item) => array_search($this->kind($item['key']), $kinds, true);
        $layout = array_map(fn ($item) => ['key' => $item['key'], 'hidden' => $rank($item) === false], $this->layout($account));
        usort($layout, fn ($a, $b) => [$a['hidden'], (int) $rank($a)] <=> [$b['hidden'], (int) $rank($b)]);

        $this->save($account, $layout);
    }

    /** Back to the default arrangement. Followed projects stay followed. */
    public function reset(WebAccount $account): void
    {
        $pins = array_values(array_filter($this->layout($account), fn ($item) => $this->kind($item['key']) === 'project'));
        DB::table('desk_layouts')->where('account_id', $account->id)->delete();
        if ($pins !== []) {
            $this->save($account, [...$this->layout($account), ...array_map(fn ($item) => ['key' => $item['key'], 'hidden' => false], $pins)]);
        }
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
            fn ($item) => is_array($item) && is_string($item['key'] ?? null) ? ['key' => $item['key'], 'hidden' => (bool) ($item['hidden'] ?? false)] : null,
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
