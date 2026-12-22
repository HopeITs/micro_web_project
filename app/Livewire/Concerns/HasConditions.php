<?php

namespace App\Livewire\Concerns;

use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\QuerySpec;

/**
 * The AND / OR conditions of a Livewire screen (W1, shared with the records in X16): the one builder of the analysis (PivotWorkbench) and
 * of the records (ExplorePage), drawn by livewire/partials/pivot-conditions from conditionBuilder(). The screen applies whereTree() to its
 * query and covers only the cities where relationCapabilities() are held, so both show the same rows.
 */
trait HasConditions
{
    /**
     * The conditions as the panel edits them (ReportItemEditor's draft shape: subject = field key or "@relation"; who = 'family' on a
     * relation of a project's people); only the complete, allowed ones apply (whereTree()).
     *
     * @var array{join: string, groups: list<array{join: string, items: list<array{subject: string, op: string, values: list<string>, from: string, to: string, who?: string}>}>}
     */
    public array $conditions = ['join' => 'and', 'groups' => []];

    abstract protected function dataset(): Dataset;

    /** After any change of the conditions: puts them back inside the rules (and whatever else the screen checks). */
    abstract protected function conditionsChanged(): void;

    private function conditionAccount(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }

    /** @return array<string, array{label: string, type: string, ops: list<string>, options: array<string, string>, group: string}> */
    private function conditionFields(): array
    {
        // Without the choice lists (each is a query): only a condition in use needs its own (conditionBuilder()).
        return app(ReportItemEditor::class)->conditionFields($this->dataset(), false);
    }

    /** @return array<string, string> the relations "has / has not" may test for this account */
    private function conditionRelations(): array
    {
        return app(ReportItemEditor::class)->relations($this->conditionAccount(), $this->dataset());
    }

    public function clearConditions(): void
    {
        $this->conditions = ['join' => 'and', 'groups' => []];
        $this->conditionsChanged();
    }

    /** The conditions draft in its shape, with subjects the account may use only (anything else is dropped). */
    private function cleanConditions(mixed $draft): array
    {
        if (($draft['groups'] ?? []) === []) {
            return ['join' => 'and', 'groups' => []];
        }
        $fields = $this->conditionFields();
        $relations = null;
        $groups = [];
        foreach (array_slice(array_values(is_array($draft['groups'] ?? null) ? $draft['groups'] : []), 0, Conditions::MAX_GROUPS) as $group) {
            $items = [];
            foreach (array_slice(array_values(is_array($group['items'] ?? null) ? $group['items'] : []), 0, Conditions::MAX_ITEMS) as $item) {
                $subject = is_array($item) && is_string($item['subject'] ?? null) ? $item['subject'] : '';
                $op = is_string($item['op'] ?? null) ? $item['op'] : '';
                $choices = null;
                if (str_starts_with($subject, '@')) {
                    $relations ??= $this->conditionRelations();
                    if (! isset($relations[substr($subject, 1)]) || ! in_array($op, Conditions::RELATION_OPS, true)) {
                        continue;
                    }
                    $choices = app(ReportItemEditor::class)->relationChoices($this->dataset(), substr($subject, 1));
                } elseif (! isset($fields[$subject]) || ! in_array($op, $fields[$subject]['ops'], true)) {
                    continue;
                }
                $text = fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 40) : '';
                $range = $choices === null || $choices['type'] === 'number';
                $items[] = ['subject' => $subject, 'op' => $op,
                    'values' => $choices !== null && $range ? [] : array_values(array_slice(array_map('strval', array_filter((array) ($item['values'] ?? []), 'is_scalar')), 0, QuerySpec::MAX_VALUES)),
                    'from' => $range ? $text($item['from'] ?? '') : '', 'to' => $range ? $text($item['to'] ?? '') : '',
                    ...(($choices['who'] ?? false) && ($item['who'] ?? null) === 'family' ? ['who' => 'family'] : [])];
            }
            if ($items !== []) {
                $groups[] = ['join' => ($group['join'] ?? 'and') === 'or' ? 'or' : 'and', 'items' => $items];
            }
        }

        return ['join' => ($draft['join'] ?? 'and') === 'or' ? 'or' : 'and', 'groups' => $groups];
    }

    /** The complete conditions as a condition tree (null: none); a condition still waiting for its value is left out. */
    private function whereTree(): ?array
    {
        $dataset = $this->dataset();
        $groups = [];
        foreach ($this->conditions['groups'] ?? [] as $group) {
            $items = [];
            foreach ($group['items'] ?? [] as $item) {
                $subject = (string) ($item['subject'] ?? '');
                $op = (string) ($item['op'] ?? '');
                if (str_starts_with($subject, '@')) {
                    $one = Conditions::relationItem($dataset, $item);
                } else {
                    $values = match ($op) {
                        'in', 'not_in' => array_values((array) ($item['values'] ?? [])),
                        'between' => [($item['from'] ?? '') === '' ? null : $item['from'], ($item['to'] ?? '') === '' ? null : $item['to']],
                        'gt', 'lt' => ($item['from'] ?? '') === '' ? [] : [$item['from']],
                        default => [],
                    };
                    $one = ['field' => $subject, 'op' => $op, 'values' => $values];
                }
                if (Conditions::errors($dataset, ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$one]]]]) === []) {
                    $items[] = $one;
                }
            }
            if ($items !== []) {
                $groups[] = ['join' => ($group['join'] ?? 'and') === 'or' ? 'or' : 'and', 'items' => $items];
            }
        }

        return $groups === [] ? null : ['join' => ($this->conditions['join'] ?? 'and') === 'or' ? 'or' : 'and', 'groups' => $groups];
    }

    /** @return list<string> the per-city capabilities the relations in force need: the rows cover only the cities where they are held */
    private function relationCapabilities(): array
    {
        return Conditions::capabilities($this->dataset(), $this->whereTree());
    }

    /** "+ Group": a new group of conditions (the first condition is chosen in it). */
    public function addConditionGroup(string $subject = ''): void
    {
        $this->conditionsChanged();
        if (count($this->conditions['groups']) >= Conditions::MAX_GROUPS) {
            return;
        }
        $this->conditions['groups'][] = ['join' => 'and', 'items' => []];
        if ($subject !== '') {
            $this->addCondition(count($this->conditions['groups']) - 1, $subject);
        }
    }

    public function addCondition(int $group, string $subject): void
    {
        if (! isset($this->conditions['groups'][$group]) || count($this->conditions['groups'][$group]['items']) >= Conditions::MAX_ITEMS) {
            return;
        }
        $op = str_starts_with($subject, '@') ? 'has' : ($this->conditionFields()[$subject]['ops'][0] ?? '');
        $this->conditions['groups'][$group]['items'][] = ['subject' => $subject, 'op' => $op, 'values' => [], 'from' => '', 'to' => ''];
        $before = count($this->conditions['groups'][$group]['items']);
        $this->conditionsChanged();
        if (count($this->conditions['groups'][$group]['items'] ?? []) < $before) {
            $this->error = __('pivot.field_refused');
        }
    }

    public function removeCondition(int $group, int $index): void
    {
        if (isset($this->conditions['groups'][$group]['items'][$index])) {
            array_splice($this->conditions['groups'][$group]['items'], $index, 1);
        }
        $this->conditionsChanged();
    }

    /** The join of one group (all / any of its conditions), or of the groups ($group -1). */
    public function setConditionJoin(int $group, string $join): void
    {
        $join = $join === 'or' ? 'or' : 'and';
        if ($group < 0) {
            $this->conditions['join'] = $join;
        } elseif (isset($this->conditions['groups'][$group])) {
            $this->conditions['groups'][$group]['join'] = $join;
        }
        $this->conditionsChanged();
    }

    public function setConditionOp(int $group, int $index, string $op): void
    {
        $this->setConditionPart($group, $index, ['op' => $op]);
    }

    /** Whose records a relation of a project reads: 'applicant' (or a partner) or 'family'. */
    public function setConditionWho(int $group, int $index, string $who): void
    {
        $this->setConditionPart($group, $index, ['who' => $who]);
    }

    public function toggleConditionValue(int $group, int $index, string $value): void
    {
        $values = $this->conditions['groups'][$group]['items'][$index]['values'] ?? [];
        $this->setConditionPart($group, $index, ['values' => in_array($value, $values, true) ? array_values(array_diff($values, [$value])) : [...$values, $value]]);
    }

    /** A range (between), or one bound (more than / less than: $from). */
    public function setConditionRange(int $group, int $index, string $from = '', string $to = ''): void
    {
        $this->setConditionPart($group, $index, ['from' => $from, 'to' => $to]);
    }

    private function setConditionPart(int $group, int $index, array $part): void
    {
        if (isset($this->conditions['groups'][$group]['items'][$index])) {
            $this->conditions['groups'][$group]['items'][$index] = [...$this->conditions['groups'][$group]['items'][$index], ...$part];
            $this->conditionsChanged();
        }
    }

    /**
     * What the builder draws: the draft, the subjects its conditions use and the "+ condition" menu in its groups.
     *
     * @return array{draft: array, subjects: array<string, array{label: string, type: ?string, ops: array<string, string>, options: array<string, string>, who: bool, optional: bool}>, menu: array<string, array<string, string>>}
     */
    private function conditionBuilder(): array
    {
        $editor = app(ReportItemEditor::class);
        $dataset = $this->dataset();
        $fields = $this->conditionFields();
        $relations = $this->conditionRelations();
        $covered = $dataset->coveredByRelation();
        $menu = array_fill_keys(Dataset::CONDITION_GROUPS, []);
        foreach ($fields as $key => $field) {
            if (! isset($relations[$covered[$key] ?? ''])) {
                $menu[$field['group']][$key] = $field['label'];
            }
        }
        foreach ($relations as $key => $label) {
            $menu[$dataset->relations()[$key]['group']]['@'.$key] = $label;
        }
        $subjects = [];
        foreach ($this->conditions['groups'] ?? [] as $group) {
            foreach ($group['items'] as ['subject' => $subject]) {
                if (isset($subjects[$subject])) {
                    continue;
                }
                if (isset($fields[$subject])) {
                    $ops = $fields[$subject]['ops'];
                    $subjects[$subject] = ['label' => $fields[$subject]['label'], 'type' => $fields[$subject]['type'], 'options' => $dataset->filterable()[$subject]->hasOptions() ? $dataset->filterable()[$subject]->options() : [], 'who' => false,
                        'optional' => false, 'ops' => array_combine($ops, array_map(fn ($op) => __('pivot.op_'.$op), $ops))];
                } elseif (isset($relations[substr($subject, 1)])) {
                    $choices = $editor->relationChoices($dataset, substr($subject, 1));
                    // What a person is (sex, age) reads "one of" / "between"; a record reads "has" / "has not".
                    $words = ! $choices['required'] ? ['has', 'has_not'] : ($choices['type'] === 'number' ? ['between', 'not_between'] : ['in', 'not_in']);
                    $subjects[$subject] = ['label' => $relations[substr($subject, 1)], 'type' => $choices['type'], 'options' => $choices['options'], 'who' => $choices['who'],
                        'optional' => ! $choices['required'] && $choices['type'] !== null,
                        'ops' => array_combine(Conditions::RELATION_OPS, array_map(fn ($op) => __('pivot.op_'.$op), $words))];
                }
            }
        }

        return ['draft' => $this->conditions, 'subjects' => $subjects, 'menu' => array_filter($menu)];
    }

    /** @return list<string> the subjects of the conditions in force, for the words above a list and in a report */
    private function conditionWords(): array
    {
        if ($this->whereTree() === null) {
            return [];
        }
        $fields = $this->conditionFields();
        $relations = $this->conditionRelations();
        $keys = [...array_map(fn ($f) => $fields[$f['field']]['label'] ?? '', Conditions::filters($this->whereTree())),
            ...array_map(fn ($key) => $relations[$key] ?? '', Conditions::relations($this->whereTree()))];

        return array_values(array_unique(array_filter($keys)));
    }
}
