<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Services\Reports\StatisticsService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * X6.3 R3a: the ready-made report definitions (ReportDefinition shape) a new report starts from.
 *
 *   ReportTemplates::make('city_statistical', 'ar') => ['name' => ..., 'template_key' => 'city_statistical', 'pages' => [...]]
 *
 * "city_statistical" follows the structure of the organisation's city statistical report: cover, contents, introduction, 1 projects,
 * 2 applicants, 3 family members, conclusion. Its texts are neutral, editable wording in the chosen language: no figures, no funder
 * names and no reading of the numbers (the numbers are live). Value groups (new / existing / renovation / energy, ongoing / closed) are
 * resolved here from the lookup rows by their English names and the state constants, never from fixed database ids; when they cannot
 * be resolved the block shows the values one by one with a note.
 */
final class ReportTemplates
{
    public const KEYS = ['blank', 'city_statistical'];

    private const FUNDED = ['field' => 'funded', 'op' => 'in', 'values' => ['funded']];

    private string $locale = 'ar';

    /** @return list<array{key: string, name: string}> the templates in the given language */
    public static function list(string $locale): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'name' => (string) trans("report_templates.{$key}.name", [], $locale)], self::KEYS);
    }

    /** @return array{name: string, template_key: string, pages: list<array<string, mixed>>} */
    public static function make(string $key, string $locale): array
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new InvalidArgumentException("Unknown report template [{$key}].");
        }
        $self = new self;
        $self->locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'ar';

        return [
            'name' => $self->t("{$key}.name"),
            'template_key' => $key,
            'pages' => $key === 'blank' ? $self->blank() : $self->cityStatistical(),
        ];
    }

    private function t(string $key): string
    {
        return (string) trans("report_templates.{$key}", [], $this->locale);
    }

    private function blank(): array
    {
        return [
            ['type' => 'cover', 'title' => $this->t('blank.title')],
            ['type' => 'page', 'title' => $this->t('blank.page'), 'items' => [['type' => 'text', 'paragraphs' => [$this->t('blank.text')]]]],
        ];
    }

    // ---------------------------------------------------------------- the city statistical report

    private function cityStatistical(): array
    {
        return [
            ['type' => 'cover', 'title' => $this->t('city_statistical.title'), 'subtitle' => $this->t('city_statistical.subtitle')],
            ['type' => 'contents', 'title' => $this->t('city_statistical.contents')],
            ['type' => 'page', 'title' => $this->t('city_statistical.intro_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.intro_title')],
                ['type' => 'text', 'paragraphs' => [$this->t('city_statistical.intro_1'), $this->t('city_statistical.intro_2')]],
                ['type' => 'note', 'text' => $this->t('city_statistical.intro_note')],
            ]],
            ...$this->projects(),
            ...$this->applicants(),
            ...$this->familyMembers(),
            ['type' => 'page', 'title' => $this->t('city_statistical.conclusion_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.conclusion_title')],
                ['type' => 'text', 'paragraphs' => [$this->t('city_statistical.conclusion_1'), $this->t('city_statistical.conclusion_2')]],
            ]],
        ];
    }

    /** A projects definition: rows (optional), measures, filters. */
    private static function data(string $source, ?array $rows, array $measures, array $filters = [], ?array $columns = null): array
    {
        return array_filter(['source' => $source, 'rows' => $rows, 'columns' => $columns, 'measures' => $measures, 'filters' => $filters],
            fn ($v) => $v !== null && $v !== []) + ['measures' => $measures];
    }

    private function applicantsVsFunded(string $type = 'count', ?string $percent = null): array
    {
        return [
            array_filter(['key' => 'applicants', 'type' => $type, 'label' => $this->t('city_statistical.m_applicants'), 'percent' => $percent]),
            ['key' => 'funded', 'type' => $type, 'label' => $this->t('city_statistical.m_funded'), 'filters' => [self::FUNDED]],
        ];
    }

    private function projects(): array
    {
        $count = [['key' => 'projects', 'type' => 'count', 'label' => $this->t('city_statistical.m_projects')]];
        $partners = ['field' => 'partnership', 'op' => 'in', 'values' => array_map('strval', range(2, 10))];
        [$kindGroups, $kindNote] = $this->subtypeGroups();
        [$stateGroups, $stateNote] = $this->stateGroups();
        $newExisting = self::data('projects', array_filter(['field' => 'subtype', 'groups' => $kindGroups]), $count);
        $ongoing = self::data('projects', array_filter(['field' => 'state', 'groups' => $stateGroups]), $count, [self::FUNDED]);
        $statuses = self::data('projects', ['field' => 'state'], $count);
        $fundKind = self::data('projects', ['field' => 'fund_type'], $count, [self::FUNDED]);
        $byType = self::data('projects', ['field' => 'project_type'], $this->applicantsVsFunded());
        $byDonor = self::data('projects', ['field' => 'donor'], [['key' => 'funded', 'type' => 'count', 'label' => $this->t('city_statistical.m_funded'), 'percent' => 'total']], [self::FUNDED]);

        return [
            ['type' => 'page', 'title' => $this->t('city_statistical.s1_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.s1_title')],
                ['type' => 'text', 'paragraphs' => [$this->t('city_statistical.s1_text')], 'numbers' => [
                    ['key' => 'projects', 'data' => self::data('projects', null, $count)],
                    ['key' => 'partners', 'data' => self::data('projects', null, $count, [$partners])],
                ]],
                ['type' => 'cards', 'cards' => [
                    ['label' => $this->t('city_statistical.c_projects'), 'data' => self::data('projects', null, $count)],
                    ['label' => $this->t('city_statistical.c_partners'), 'data' => self::data('projects', null, $count, [$partners])],
                    ['label' => $this->t('city_statistical.c_beneficiaries'), 'data' => self::data('projects', null, [['key' => 'people', 'type' => 'sum', 'field' => 'beneficiaries']])],
                    ['label' => $this->t('city_statistical.c_funded'), 'data' => self::data('projects', null, $count, [self::FUNDED])],
                ]],
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.new_existing'), 'data' => $newExisting],
                ...($kindNote ? [['type' => 'note', 'text' => $this->t('city_statistical.groups_missing')]] : []),
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.statuses_title'), 'items' => [
                ['type' => 'cards', 'data' => $statuses],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.statuses_title'), 'data' => $statuses],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.funded_title'), 'items' => [
                ['type' => 'cards', 'data' => $fundKind],
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.fund_kind'), 'data' => $fundKind],
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.ongoing_closed'), 'data' => $ongoing],
                ...($stateNote ? [['type' => 'note', 'text' => $this->t('city_statistical.groups_missing')]] : []),
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.types_title'), 'items' => [
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.types_title'), 'data' => $byType],
                ['type' => 'table', 'data' => $byType],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.donors_title'), 'items' => [
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.donors_title'), 'data' => $byDonor],
                ['type' => 'table', 'data' => $byDonor],
                ['type' => 'note', 'text' => $this->t('city_statistical.donors_note'), 'numbers' => [
                    ['key' => 'top', 'data' => $byDonor, 'row' => '#top', 'show' => 'label'],
                    ['key' => 'top_share', 'data' => $byDonor, 'row' => '#top', 'show' => 'percent'],
                ]],
            ]],
        ];
    }

    private function applicants(): array
    {
        $persons = fn (?string $percent = null) => $this->applicantsVsFunded('persons', $percent);
        $gender = self::data('projects', ['field' => 'owner_sex'], $persons('total'));
        $ages = self::data('projects', ['field' => 'owner_years', 'bands' => [
            ['from' => 19, 'to' => 43, 'label' => '19-42'], ['from' => 43, 'to' => 60, 'label' => '43-59'], ['from' => 60, 'label' => '60+'],
        ]], $persons('total'));
        $marital = self::data('projects', ['field' => 'owner_marital'], $persons('total'));
        $education = self::data('projects', ['field' => 'owner_education'], [['key' => 'applicants', 'type' => 'persons', 'label' => $this->t('city_statistical.m_applicants')]]);
        $works = self::data('projects', ['field' => 'owner_works'], $persons('total'));
        $funded = self::data('projects', ['field' => 'funded'], [['key' => 'applicants', 'type' => 'persons', 'percent' => 'total']]);
        $one = fn (string $type, array $filters = []) => self::data('projects', null, [['key' => 'n', 'type' => $type]], $filters);

        return [
            ['type' => 'page', 'title' => $this->t('city_statistical.s2_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.s2_title')],
                ['type' => 'cards', 'cards' => [
                    ['label' => $this->t('city_statistical.c_applicants'), 'data' => $one('persons')],
                    ['label' => $this->t('city_statistical.c_funded_applicants'), 'data' => $one('persons', [self::FUNDED])],
                ]],
                ['type' => 'table', 'title' => $this->t('city_statistical.gender_title'), 'data' => $gender],
                ['type' => 'chart', 'chart' => 'bar', 'title' => $this->t('city_statistical.gender_title'), 'data' => $gender],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.ages_title'), 'items' => [
                ['type' => 'table', 'data' => $ages],
                ['type' => 'chart', 'chart' => 'bar', 'title' => $this->t('city_statistical.ages_title'), 'data' => $ages],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.marital_title'), 'items' => [
                ['type' => 'table', 'data' => $marital],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.marital_title'), 'data' => $marital],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.education_work_title'), 'items' => [
                ['type' => 'cards', 'data' => $education],
                ['type' => 'table', 'title' => $this->t('city_statistical.work_title'), 'data' => $works],
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.work_title'), 'data' => $works],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.summary_title'), 'items' => [
                ['type' => 'text', 'bullets' => [
                    $this->t('city_statistical.summary_women'), $this->t('city_statistical.summary_funded'),
                    $this->t('city_statistical.summary_young'), $this->t('city_statistical.summary_working'),
                ], 'numbers' => [
                    ['key' => 'women', 'data' => $gender, 'row' => 'female', 'show' => 'percent'],
                    ['key' => 'funded', 'data' => $funded, 'row' => 'funded', 'show' => 'percent'],
                    ['key' => 'young', 'data' => $ages, 'row' => '#b:0', 'show' => 'percent'],
                    ['key' => 'working', 'data' => $works, 'row' => '1', 'show' => 'percent'],
                ]],
            ]],
        ];
    }

    private function familyMembers(): array
    {
        $members = fn (string $source, array $rows, string $type = 'persons') => self::data($source, $rows, [['key' => 'n', 'type' => $type, 'label' => $this->t('city_statistical.m_'.$type)]]);
        $ages = self::data('family_members', ['field' => 'age', 'bands' => [
            ['from' => 0, 'to' => 6, 'label' => '0-5'], ['from' => 6, 'to' => 19, 'label' => '6-18'], ['from' => 19, 'to' => 60, 'label' => '19-59'], ['from' => 60, 'label' => '60+'],
        ]], [['key' => 'n', 'type' => 'persons', 'label' => $this->t('city_statistical.m_persons')]], [], ['field' => 'sex']);
        $education = $members('family_members', ['field' => 'education']);
        $home = $members('projects', ['field' => 'owner_home'], 'families');
        $losses = $members('search_losses', ['field' => 'loss_type'], 'families');

        return [
            ['type' => 'page', 'title' => $this->t('city_statistical.s3_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.s3_title')],
                ['type' => 'cards', 'cards' => [
                    ['label' => $this->t('city_statistical.c_members'), 'data' => self::data('family_members', null, [['key' => 'n', 'type' => 'persons']])],
                    ['label' => $this->t('city_statistical.c_families'), 'data' => self::data('family_members', null, [['key' => 'n', 'type' => 'families']])],
                ]],
                ['type' => 'table', 'title' => $this->t('city_statistical.member_ages_title'), 'data' => $ages],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.member_ages_title'), 'data' => $ages],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.health_education_title'), 'items' => [
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.medical_title'), 'data' => $members('search_illness', ['field' => 'illness'])],
                ['type' => 'table', 'title' => $this->t('city_statistical.member_education_title'), 'data' => $education],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.member_education_title'), 'data' => $education],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.work_home_title'), 'items' => [
                ['type' => 'table', 'title' => $this->t('city_statistical.job_type_title'), 'data' => $members('search_current_works', ['field' => 'work_type'])],
                ['type' => 'table', 'title' => $this->t('city_statistical.home_title'), 'data' => $home],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.home_title'), 'data' => $home],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.losses_title'), 'items' => [
                ['type' => 'table', 'data' => $losses],
                ['type' => 'chart', 'chart' => 'bar', 'title' => $this->t('city_statistical.losses_title'), 'data' => $losses],
            ]],
        ];
    }

    /**
     * New, existing, renovation and energy projects as groups of the project subtypes, by their English names and their project type.
     *
     * @return array{0: list<array{label: string, values: list<int>}>, 1: bool} the groups, and whether some could not be resolved
     */
    private function subtypeGroups(): array
    {
        $rows = DB::table('project_subtypes as s')->leftJoin('project_types as t', 't.id', '=', 's.project_type_id')
            ->orderBy('s.id')->get(['s.id', 's.name_en', 't.name_en as type_en']);
        $sets = ['new' => [], 'existing' => [], 'renovation' => [], 'energy' => []];
        foreach ($rows as $row) {
            $name = strtolower((string) $row->name_en);
            $type = strtolower((string) $row->type_en);
            $group = match (true) {
                $type === 'rehabilitation' || str_starts_with($name, 'renovation') => 'renovation',
                $type === 'solar power' || str_contains($name, 'solar') => 'energy',
                str_starts_with($name, 'new project') => 'new',
                str_starts_with($name, 'development') => 'existing',
                default => null,
            };
            if ($group !== null) {
                $sets[$group][] = (int) $row->id;
            }
        }

        return $this->groups($sets, 'kind_');
    }

    /** Ongoing and closed funded projects as groups of the states (StatisticsService::ONGOING / CLOSED). */
    private function stateGroups(): array
    {
        $states = DB::table('project_states')->orderBy('id')->get(['id', 'name_en']);
        $ids = fn (array $names) => $states->filter(fn ($s) => in_array((string) $s->name_en, $names, true))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return $this->groups(['ongoing' => $ids(StatisticsService::ONGOING), 'closed' => $ids(StatisticsService::CLOSED)], 'state_');
    }

    /**
     * @param  array<string, list<int>>  $sets
     * @return array{0: list<array{label: string, values: list<int>}>, 1: bool}
     */
    private function groups(array $sets, string $prefix): array
    {
        $groups = [];
        foreach ($sets as $key => $values) {
            if ($values !== []) {
                $groups[] = ['label' => $this->t('city_statistical.'.$prefix.$key), 'values' => $values];
            }
        }

        return [$groups, count($groups) < count($sets)];
    }
}
