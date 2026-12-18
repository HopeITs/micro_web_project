<?php

declare(strict_types=1);

namespace App\Services\Papers;

use App\Services\Reports\Builder\SvgChart;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Limits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MeetingStatisticsPaper
{
    private const MAX_CHART_OPTIONS = 10;

    public function build(array $report, array $filters): array
    {
        $charts = $report['chartQuestions']->keyBy('number');
        $written = $report['writtenQuestions']->keyBy('number');
        $selected = isset($filters['question']) ? (int) $filters['question'] : null;
        abort_if($selected !== null && ! $charts->has($selected) && ! $written->has($selected), 404);

        $rtl = app()->isLocale('ar');
        $cities = $report['scopeCities'];
        $careers = $report['careers']->whereIn('id', $filters['careers'] ?? []);
        $name = fn ($row) => $rtl ? ($row->name_ar ?: $row->name_en) : ($row->name_en ?: $row->name_ar);
        $years = collect($filters['years'] ?? [])->unique()->sort()->implode(' · ');
        $chartBlocks = ($selected === null ? $charts : $charts->only([$selected]))->map(fn ($chart) => $this->chart($chart, $rtl));
        $writtenBlocks = $this->written(
            $selected === null ? $written : $written->only([$selected]),
            $report['meetingIds'],
            $name,
        );
        $blocks = $chartBlocks->union($writtenBlocks);
        $question = $selected === null ? null : $blocks->get($selected);
        $sections = collect($report['surveySections'])->map(function ($section) use ($blocks) {
            $section['blocks'] = collect($section['questions'])->map(fn ($number) => $blocks->get($number))->filter()->values();

            return $section;
        })->filter(fn ($section) => $section['blocks']->isNotEmpty());

        return [
            'title' => __('field.meeting.'.($question ? 'pdf_question_title' : 'pdf_report_title')),
            'question' => $question,
            'sections' => $sections,
            'report' => $report,
            'scope' => [
                __('hc.cities') => $cities->map($name)->implode(' · '),
                __('field.meeting.career') => empty($filters['careers']) ? __('field.meeting.all_careers') : ($careers->map($name)->implode(' · ') ?: '—'),
                __('field.meeting.year') => $years !== '' ? $years : __('field.meeting.all_years'),
                __('field.meeting.report_date_from') => $filters['from'] ?? '—',
                __('field.meeting.report_date_to') => $filters['to'] ?? '—',
                __('field.meeting.pdf_generated') => now()->toDateString(),
            ],
            'back' => route('meetings.report', ['locale' => app()->getLocale()] + array_diff_key($filters, ['question' => true])),
        ];
    }

    private function chart(object $chart, bool $rtl): array
    {
        /** @var Collection $options */
        $options = $chart->options;
        $hasShares = $chart->metric !== 'participants';
        $countLabel = __('field.meeting.chart_'.$chart->metric.'_count');
        $shareLabel = $hasShares ? __('field.meeting.chart_'.$chart->metric.'_share') : null;
        $hasAnswers = $options->sum('count') > 0;
        $showTop = $options->count() > self::MAX_CHART_OPTIONS;
        $plotted = $showTop ? $options->sortByDesc('count')->take(self::MAX_CHART_OPTIONS)->values() : $options;
        $title = $chart->number.'. '.$chart->label;
        $svg = $hasAnswers ? SvgChart::render(Chart::read([
            'type' => 'chart',
            'kind' => 'hbar',
            'title' => mb_substr($title, 0, Limits::TITLE),
            'categories' => $plotted->map(fn ($option) => mb_substr((string) $option['label'], 0, Limits::LABEL))->all(),
            'series' => [['name' => $shareLabel ?? $countLabel, 'values' => $plotted->pluck($hasShares ? 'share' : 'count')->all()]],
            'format' => $hasShares ? 'percent' : 'integer',
        ], 'meeting_statistics'), $rtl) : '';

        return [
            'kind' => 'chart',
            'title' => $title,
            'metric' => $chart->metric,
            'countLabel' => $countLabel,
            'shareLabel' => $shareLabel,
            'svg' => $svg,
            'showTop' => $showTop,
            'rows' => $options->all(),
            'details' => $chart->details,
        ];
    }

    private function written(Collection $questions, array $meetingIds, callable $name): Collection
    {
        if ($questions->isEmpty()) {
            return collect();
        }

        $meetings = DB::table('profession_meetings as m')->join('cities as city', 'city.id', '=', 'm.city_id')
            ->leftJoin('careers as career', 'career.id', '=', 'm.career_id')
            ->whereIntegerInRaw('m.id', $meetingIds)->orderBy('m.meeting_date')->orderBy('m.id')
            ->get(['m.id', 'm.meeting_date', 'city.name_ar', 'city.name_en', 'career.name_ar as career_ar', 'career.name_en as career_en'])
            ->keyBy('id');
        $careerNames = DB::table('profession_meeting_careers as mc')->join('careers as c', 'c.id', '=', 'mc.career_id')
            ->whereIntegerInRaw('mc.profession_meeting_id', $meetingIds)->whereNull('mc.deleted_at')->orderBy('mc.id')
            ->get(['mc.profession_meeting_id', 'c.name_ar', 'c.name_en'])->groupBy('profession_meeting_id');

        $tables = [
            'season_table' => ['profession_meeting_seasons', ['season_count', 'from_period', 'to_period', 'reason']],
            'brand_table' => ['profession_meeting_brands', ['brand_name']],
            'equipment_table' => ['profession_meeting_equipment', ['specialization', 'equipment']],
        ];
        $answers = [];
        foreach ($questions->groupBy('type') as $type => $group) {
            if ($type === 'text') {
                $answers[$type] = DB::table('profession_meeting_answers')->whereIntegerInRaw('profession_meeting_id', $meetingIds)
                    ->whereIn('profession_question_id', $group->pluck('id'))->whereNull('deleted_at')->orderBy('id')
                    ->get(['profession_meeting_id', 'profession_question_id', 'value_text'])->groupBy('profession_question_id');
            } else {
                [$table, $columns] = $tables[$type];
                $answers[$type] = DB::table($table)->whereIntegerInRaw('profession_meeting_id', $meetingIds)->whereNull('deleted_at')
                    ->orderBy('sort_order')->orderBy('id')->get(['profession_meeting_id', ...$columns]);
            }
        }

        return $questions->map(function ($question) use ($answers, $meetings, $careerNames, $name) {
            $rows = $question->type === 'text' ? $answers['text']->get($question->id, collect())
                ->filter(fn ($row) => trim((string) $row->value_text) !== '') : $answers[$question->type];
            $byMeeting = $rows->groupBy('profession_meeting_id');
            $groups = $meetings->only($byMeeting->keys()->all())->map(function ($meeting) use ($byMeeting, $careerNames, $name) {
                $careers = $careerNames->get($meeting->id, collect())->map($name)->filter()->unique()->implode(' · ');
                $fallback = $name((object) ['name_ar' => $meeting->career_ar, 'name_en' => $meeting->career_en]);

                return [
                    'date' => $meeting->meeting_date,
                    'city' => $name($meeting),
                    'careers' => $careers !== '' ? $careers : $fallback,
                    'rows' => $byMeeting[$meeting->id]->map(fn ($row) => (array) $row)->all(),
                ];
            })->values();

            return [
                'kind' => 'written',
                'title' => $question->number.'. '.$question->label,
                'type' => $question->type,
                'meetings' => $groups,
            ];
        });
    }
}
