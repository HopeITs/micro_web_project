<?php

namespace App\Livewire\Concerns;

use App\Support\Datasets\Dataset;
use App\Support\ProjectStatus;
use Illuminate\Support\Facades\DB;

/**
 * X17.2: the conditions in force in words, the same on the list (ExplorePage) and on the statistics (PivotWorkbench): one chip each for
 * <x-list.conditions>, and the line that says what "funded" means. The component uses HasSmartFilters and HasConditions, and has the public
 * properties `source` and `search`, dataset() and clearSearch().
 */
trait SaysConditions
{
    /**
     * Every condition in force as a chip (<x-list.conditions>): the search words, the filters, then the AND conditions one by one. Conditions
     * joined by "or" are one chip, because taking one out changes what the others mean.
     *
     * @return array{chips: list<array{key: string, label: string, summary: string, remove: string, edit: ?string}>, conditions: list<array{label: string, summary: string}>|null, count: int}
     */
    private function conditionChips(array $filterChips, array $builder): array
    {
        $chips = [];
        if (trim($this->search) !== '') {
            $chips[] = ['key' => 'search', 'label' => __('lists.search_chip'), 'summary' => $this->search, 'remove' => 'clearSearch', 'edit' => null];
        }
        foreach ($filterChips as $chip) {
            $chips[] = [...$chip, 'remove' => "removeFilter('{$chip['key']}')", 'edit' => $chip['key'] === Dataset::ROW ? null : "\$wire.openFilter('{$chip['key']}')"];
        }
        $groups = $builder['draft']['groups'];
        $items = array_merge(...array_column($groups, 'items'), ...[[]]);
        $or = (count($groups) > 1 && $builder['draft']['join'] === 'or') || array_filter($groups, fn (array $g) => $g['join'] === 'or' && count($g['items']) > 1) !== [];
        if ($or) {
            $names = array_values(array_unique(array_map(fn (array $i) => $builder['subjects'][$i['subject']]['label'] ?? '', $items)));
            $chips[] = ['key' => 'conditions', 'label' => __('lists.joined_or'), 'summary' => implode(app()->isLocale('en') ? ', ' : '، ', $names), 'remove' => 'clearConditions', 'edit' => ''];

            return ['chips' => $chips, 'conditions' => $this->whereTree() === null ? [] : null, 'count' => count($items)];
        }
        $said = [];
        foreach ($groups as $g => $group) {
            foreach ($group['items'] as $i => $item) {
                $subject = $builder['subjects'][$item['subject']] ?? ['label' => '', 'ops' => [], 'options' => [], 'type' => null];
                $complete = $this->conditionApplies($item);
                $words = $this->conditionSummary($item, $subject);
                $chips[] = ['key' => "c{$g}-{$i}", 'label' => $subject['label'], 'summary' => $complete ? $words : __('lists.incomplete'), 'remove' => "removeCondition({$g}, {$i})", 'edit' => ''];
                $complete && $said[] = ['label' => $subject['label'], 'summary' => $words];
            }
        }

        return ['chips' => $chips, 'conditions' => $said, 'count' => count($said)];
    }

    /** Whether one condition of the panel is complete, so it narrows the list. */
    private function conditionApplies(array $item): bool
    {
        $all = $this->conditions;
        $this->conditions = ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$item]]]];
        $applies = $this->whereTree() !== null;
        $this->conditions = $all;

        return $applies;
    }

    private function conditionSummary(array $item, array $subject): string
    {
        $names = array_map(fn ($v) => $subject['options'][$v] ?? $v, $item['values']);
        $what = count($names) > 2 ? implode('، ', array_slice($names, 0, 2)).' +'.(count($names) - 2) : implode('، ', $names);
        if ($item['from'] !== '' || $item['to'] !== '') {
            $what = trim($item['from'].($item['to'] !== '' ? ' – '.$item['to'] : ''));
        }

        return $item['op'] === 'in' ? $what : trim(($subject['ops'][$item['op']] ?? '').' '.$what);
    }

    /** Whether the list is narrowed to the funded projects (financed, finished, cancelled, closed): the page then says what that means. */
    private function saysFunded(): bool
    {
        return $this->source === 'projects' && ($this->filters['funded'] ?? null) === ['op' => 'in', 'values' => ['funded']];
    }

    /** One press of the "funded" line: only the projects whose state is Financed now, or all the funded ones again. */
    public function fundedStateOnly(bool $only = true): void
    {
        if ($this->saysFunded()) {
            $only ? $this->put($this->dataset()->field('state'), 'in', $this->stageStates()['financed'] ?? []) : $this->removeFilter('state');
        }
    }

    /** @return array<string, list<string>> stage group => ids of its states */
    private function stageStates(): array
    {
        $ids = DB::table('project_states')->pluck('id', 'name_en');

        return array_map(fn (array $names) => array_values(array_map('strval', array_filter(array_map(fn ($name) => $ids[$name] ?? null, $names)))),
            ProjectStatus::groups());
    }

    /** The stage the `state` filter stands for exactly, if any. */
    private function activeStage(): ?string
    {
        $filter = $this->filters['state'] ?? null;
        if (! is_array($filter) || ($filter['op'] ?? null) !== 'in') {
            return null;
        }
        $chosen = array_map('strval', (array) ($filter['values'] ?? []));
        sort($chosen);
        foreach ($this->stageStates() as $group => $ids) {
            sort($ids);
            if ($ids !== [] && $ids === $chosen) {
                return $group;
            }
        }

        return null;
    }

    /** What the "funded" line offers: 'all' (every funded project is shown), 'state' (only the state Financed), null: no line. */
    private function fundedLine(): ?string
    {
        return $this->saysFunded() ? ($this->activeStage() === 'financed' ? 'state' : 'all') : null;
    }
}
