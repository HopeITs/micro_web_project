<?php

namespace App\Livewire\Concerns;

use App\Models\WebAccount;
use Closure;
use Livewire\Attributes\Locked;

/**
 * X17.3.6: two helpers of every list drawn with the pieces of components/list.
 *
 * An empty list names the condition that emptied it: withoutOne() counts the list again without each of its conditions, through the list's own
 * query, so the city scope and the rights are the same. It runs only for an empty list, for at most MAX_TRIED conditions.
 *
 * The last conditions of each list are offered when it is opened again, never applied by themselves. They may hold a name or a number a person
 * typed, so they live only in the server session (signing out ends it), and are checked again against the account's rights before a word of them
 * is shown or used (cleanLast()).
 *
 * The list gives: lastProperties(), countMatching(), cleanLast(), lastCities() and lastWords(); HasListScreen and HasPlainListBar give what
 * their lists share.
 */
trait EasesSearching
{
    private const MAX_TRIED = 8;

    private const LAST_KEY = 'lists.last';

    /** Whether this visit may offer the last conditions; decided once, when the list opens. */
    #[Locked]
    public ?bool $lastOffered = null;

    /** @return list<string> the public properties that narrow the list (not its order, its columns or its page) */
    abstract protected function lastProperties(): array;

    /** The number of rows under the conditions as they are now. */
    abstract protected function countMatching(): int;

    /** Drops from the properties whatever the account may not use (any more). */
    abstract protected function cleanLast(): void;

    /** @return array<int|string, string> the cities of the list's own city menu */
    abstract protected function lastCities(): array;

    /** @return list<string> the conditions as they are now, in words */
    abstract protected function lastWords(): array;

    /** What a list worked out for its present conditions and keeps for the request. */
    protected function forgetWorkedOut(): void {}

    /** Which of the lists this component draws. */
    protected function lastName(): string
    {
        return static::class;
    }

    /** False while the list is narrowed by something that is not a condition to come back to (picked rows, one project). */
    protected function worthRemembering(): bool
    {
        return ! property_exists($this, 'file') || $this->file === null; // OnOneFile
    }

    // ---------------------------------------------------------------- an empty list

    /**
     * @param  list<array{key: string, label: string, summary: string, remove: string}>  $chips
     * @param  list<array{key: string, label: string, count: int, active: bool}>  $tabs
     * @return list<array{label: string, count: int, click: string}> at most three, the most rows first
     */
    protected function withoutOne(array $chips, array $tabs = []): array
    {
        $out = [];
        foreach (array_slice($chips, 0, self::MAX_TRIED) as $chip) {
            $count = $this->trying(function () use ($chip) {
                $this->dropCondition($chip['key']);

                return $this->countMatching();
            });
            $words = in_array($chip['summary'], ['', $chip['label']], true) ? $chip['label'] : $chip['label'].': '.$chip['summary'];
            $count > 0 && $out[] = ['label' => $words, 'count' => $count, 'click' => $chip['remove']];
        }
        $open = collect($tabs)->first(fn (array $t) => $t['active']);
        $all = collect($tabs)->firstWhere('key', 'all');
        if ($open !== null && $all !== null && $open['key'] !== 'all' && $all['count'] > 0 && ! in_array($this->tabCondition(), array_column($chips, 'key'), true)) {
            $out[] = ['label' => $open['label'], 'count' => $all['count'], 'click' => "selectTab('all')"];
        }

        return collect($out)->sortByDesc('count')->take(3)->values()->all();
    }

    /** The condition the tabs set, when they set one: its chip already stands for the tab. */
    protected function tabCondition(): ?string
    {
        return method_exists($this, 'listTabsField') ? $this->listTabsField() : null;
    }

    private function dropCondition(string $key): void
    {
        if ($key === 'search') {
            $this->{property_exists($this, 'search') ? 'search' : 'q'} = '';
        } elseif ($key === 'city' && property_exists($this, 'cities')) {
            $this->cities = [];
        } elseif ($key === 'conditions') {
            $this->conditions = ['join' => 'and', 'groups' => []];
        } elseif (preg_match('/\Ac(\d+)-(\d+)\z/', $key, $m) === 1) {
            unset($this->conditions['groups'][(int) $m[1]]['items'][(int) $m[2]]);
        } elseif (in_array($key, ['project', 'file'], true) && property_exists($this, $key)) {
            $this->{$key} = null; // the list of one project file
        } elseif (property_exists($this, 'filters')) {
            unset($this->filters[$key], $this->textFilters[$key]);
        } else {
            $this->plainSet($key, []);
        }
    }

    /** Runs $work on changed conditions and puts everything back. */
    private function trying(Closure $work): mixed
    {
        $before = $this->all();
        $this->forgetWorkedOut();
        try {
            return $work();
        } finally {
            foreach ($before as $property => $value) {
                $this->{$property} = $value;
            }
            $this->forgetWorkedOut();
        }
    }

    // ---------------------------------------------------------------- the last conditions

    /** Runs after the page read its address and its default view. */
    public function bootedEasesSearching(): void
    {
        $this->lastOffered ??= $this->offersLast();
    }

    public function dehydrateEasesSearching(): void
    {
        $state = $this->narrowedBy();
        if ($state === [] || ! $this->worthRemembering()) {
            return;
        }
        $this->lastOffered = false;
        $kept = session(self::LAST_KEY, []);
        $now = ['account' => auth()->id(), 'state' => $state];
        if (($kept[$this->lastName()] ?? null) !== $now) {
            session([self::LAST_KEY => [...$kept, $this->lastName() => $now]]);
        }
    }

    protected function offersLast(): bool
    {
        return $this->narrowedBy() === [] && $this->worthRemembering() && ($this->activeViewId ?? null) === null
            && isset(session(self::LAST_KEY, [])[$this->lastName()]);
    }

    /** @return list<string> the words of the line that offers them; none when there is nothing (left) to offer */
    protected function lastLine(): array
    {
        $state = $this->lastOffered === true && $this->narrowedBy() === [] ? $this->checkedLast() : [];

        return $state === [] ? [] : $this->trying(function () use ($state) {
            $this->putLast($state);

            return $this->lastWords();
        });
    }

    public function restoreLast(): void
    {
        $state = $this->lastOffered === true ? $this->checkedLast() : [];
        $this->lastOffered = false;
        if ($state !== []) {
            $this->putLast($state);
            $this->forgetWorkedOut();
            method_exists($this, 'resetPage') && $this->resetPage();
        }
    }

    /** @return array<string, mixed> the properties that differ from an untouched list */
    private function narrowedBy(): array
    {
        $plain = get_class_vars(static::class);
        $out = [];
        foreach ($this->lastProperties() as $property) {
            $value = is_string($this->{$property}) ? trim($this->{$property}) : $this->{$property};
            if ($value !== $plain[$property] && $value !== [] && $value !== '') {
                $out[$property] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the kept conditions of this account, without what it may not use now */
    private function checkedLast(): array
    {
        $kept = session(self::LAST_KEY, [])[$this->lastName()] ?? null;
        $account = auth()->user();
        if (! is_array($kept) || ! $account instanceof WebAccount || ($kept['account'] ?? null) !== $account->id) {
            return [];
        }

        return $this->trying(function () use ($kept) {
            $this->putLast($kept['state']);
            if (property_exists($this, 'cities')) {
                $menu = array_map('strval', array_keys($this->lastCities()));
                $this->cities = array_values(array_filter($this->cities, fn ($id) => in_array((string) $id, $menu, true)));
            }
            $this->cleanLast();

            return $this->narrowedBy();
        });
    }

    /** @param  array<string, mixed>  $state */
    private function putLast(array $state): void
    {
        foreach (array_intersect_key($state, array_flip($this->lastProperties())) as $property => $value) {
            $this->{$property} = $value;
        }
    }
}
