<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\Ask\AskService;
use App\Services\Reports\Saved\ReportDefinition;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Validation\ValidationException;

/**
 * X6.3 R3: the Reports page's one-sentence question ("number of projects by status and by city") turned into ONE table or chart item
 * of a report definition, with the existing local parser of the ask box (App\Services\Ask: nothing leaves the server; the redacted
 * question is recorded in ai_queries as the ask box does).
 *
 *   $answer = $question->item($account, 'عدد المشاريع حسب الحالة', 'pie');
 *   // ['item' => ['type' => 'chart', 'chart' => 'pie', 'title' => …, 'data' => [...]], 'notes' => [...]] or null when nothing was understood
 *
 * The item holds a data DEFINITION only (source, field keys, lookup ids); the values are computed at view time within the viewer's cities.
 * Cities named in the question are left to the report's parameters; a project-number search and free-text conditions are dropped.
 * Only one row field and one column field, plain filters (no and/or groups, no "has / has not"): what the engine and parser offer.
 */
final class ReportQuestion
{
    public const KINDS = ['table', 'bar', 'hbar', 'pie'];

    public function __construct(private AskService $ask, private ReportDefinition $definition) {}

    /**
     * @return array{item: array<string, mixed>, notes: list<string>}|null null: the question was not understood or no source is readable
     */
    public function item(WebAccount $account, string $question, string $kind): ?array
    {
        $question = trim(mb_substr($question, 0, AskService::MAX_LENGTH));
        if ($question === '' || ! in_array($kind, self::KINDS, true)) {
            return null;
        }
        $guess = $this->ask->guess($account, $question);
        if ($guess === null) {
            return null;
        }
        $result = $this->ask->ask($account, $guess[0], $question);
        if ($result === null || ($result->report === null && $result->filters === [])) {
            return null;
        }
        $dataset = DatasetRegistry::find($result->dataset);
        $groupable = $dataset->groupable();
        $notes = [];

        $rows = $result->report['rows'] ?? null;
        if ($rows === null || ! isset($groupable[$rows])) {
            $rows = isset($groupable['state']) ? 'state' : (isset($groupable['city']) ? 'city' : (string) array_key_first($groupable));
            $notes[] = __('reports_page.question_default_rows', ['field' => $groupable[$rows]->label()]);
        }
        $columns = $result->report['columns'] ?? null;
        $columns = $columns !== null && isset($groupable[$columns]) && $columns !== $rows ? $columns : null;

        [$type, $field] = array_pad(explode(':', (string) ($result->report['measure'] ?? 'count'), 2), 2, null);
        $measureLabel = $type === 'count' ? __('reports_page.count_of', ['source' => $dataset->label()])
            : __('report_builder.measure_'.$type).($field !== null && $dataset->field($field) ? ' · '.$dataset->field($field)->label() : '');
        $measure = array_filter(['type' => $type, 'field' => $field, 'label' => mb_substr($measureLabel, 0, ReportDefinition::MAX_LABEL)], fn ($v) => $v !== null);

        $filters = [];
        $dropped = false;
        foreach ($result->filters as $filter) {
            $f = $dataset->field((string) $filter['field']);
            if ($f === null || $f->key === 'city' || $f->type === 'text' || $f->sensitive || $f->contact) {
                $dropped = $dropped || $f?->key !== 'city';
                if ($f?->key === 'city') {
                    $notes[] = __('reports_page.question_city');
                }

                continue;
            }
            $filters[] = $filter;
        }
        if ($dropped || $result->search !== '') {
            $notes[] = __('reports_page.question_dropped');
        }
        if ($result->unknown !== []) {
            $notes[] = __('reports_page.question_unknown', ['words' => implode(app()->isLocale('en') ? ', ' : '، ', $result->unknown)]);
        }

        $data = array_filter([
            'source' => $result->dataset,
            'rows' => ['field' => $rows],
            'columns' => $columns === null ? null : ['field' => $columns],
            'measures' => [$measure],
            'filters' => $filters === [] ? null : array_values($filters),
        ], fn ($v) => $v !== null);
        $title = mb_substr(__('reports_page.question_title', [
            'measure' => $measureLabel,
            'rows' => $groupable[$rows]->label(),
        ]).($columns !== null ? ' · '.$groupable[$columns]->label() : ''), 0, ReportDefinition::MAX_TITLE);

        $item = $kind === 'table'
            ? ['type' => 'table', 'title' => $title, 'data' => $data]
            : ['type' => 'chart', 'chart' => $kind, 'title' => $title, 'data' => $data];
        // The item must be a valid definition on its own; else the filters are the likely cause: try once without them.
        if (! $this->valid($item)) {
            unset($item['data']['filters']);
            if ($filters === [] || ! $this->valid($item)) {
                return null;
            }
            $notes[] = __('reports_page.question_dropped');
        }

        return ['item' => $item, 'notes' => array_values(array_unique($notes))];
    }

    private function valid(array $item): bool
    {
        try {
            $this->definition->validate([['type' => 'page', 'title' => 'q', 'items' => [$item]]]);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }
}
