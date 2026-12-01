<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Services\Reports\StatisticsService;
use Illuminate\Support\Collection;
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

    private ?Collection $states = null;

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

    /** Applications and funded projects side by side, each with its share of its own total. */
    private function applicantsVsFunded(string $type = 'count', ?string $percent = null): array
    {
        return [
            array_filter(['key' => 'applicants', 'type' => $type, 'label' => $this->t('city_statistical.m_applicants'), 'percent' => $percent]),
            array_filter(['key' => 'funded', 'type' => $type, 'label' => $this->t('city_statistical.m_funded'), 'filters' => [self::FUNDED], 'percent' => $percent]),
        ];
    }

    private function projects(): array
    {
        $count = [['key' => 'projects', 'type' => 'count', 'label' => $this->t('city_statistical.m_projects')]];
        $share = [['key' => 'projects', 'type' => 'count', 'label' => $this->t('city_statistical.m_projects'), 'percent' => 'total']];
        $partners = ['field' => 'partnership', 'op' => 'in', 'values' => array_map('strval', range(2, 10))];
        [$kindGroups, $kindNote] = $this->subtypeGroups(false);
        [$headlineGroups] = $this->subtypeGroups(true);
        [$stateGroups, $stateNote] = $this->stateGroups();
        [$statusGroups, $statusNote] = $this->statusGroups();
        $kinds = self::data('projects', array_filter(['field' => 'subtype', 'groups' => $kindGroups]), $this->applicantsVsFunded('count', 'total'));
        $headline = self::data('projects', array_filter(['field' => 'subtype', 'groups' => $headlineGroups]), $share);
        $headlineFunded = self::data('projects', array_filter(['field' => 'subtype', 'groups' => $headlineGroups]), $share, [self::FUNDED]);
        $ongoing = self::data('projects', array_filter(['field' => 'state', 'groups' => $stateGroups]), $count, [self::FUNDED]);
        $statuses = self::data('projects', array_filter(['field' => 'state', 'groups' => $statusGroups]), $share);
        $fundKind = self::data('projects', ['field' => 'fund_type'], $count, [self::FUNDED]);
        $byType = self::data('projects', array_filter(['field' => 'subcategory', 'groups' => $this->subcategoryGroups()]), $this->applicantsVsFunded('count', 'total'));
        $byDonor = self::data('projects', ['field' => 'donor'], [['key' => 'funded', 'type' => 'count', 'label' => $this->t('city_statistical.m_funded'), 'percent' => 'total']], [self::FUNDED]);
        $byCount = ['by' => 'funded', 'dir' => 'desc'];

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
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.new_existing'), 'data' => $headline],
                ['type' => 'chart', 'chart' => 'pie', 'title' => $this->t('city_statistical.new_existing_funded'), 'data' => $headlineFunded],
                ['type' => 'table', 'title' => $this->t('city_statistical.kinds_title'), 'data' => $kinds],
                ...($kindNote ? [['type' => 'note', 'text' => $this->t('city_statistical.groups_missing')]] : []),
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.statuses_title'), 'items' => [
                ['type' => 'cards', 'data' => $statuses],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.statuses_title'), 'data' => $statuses],
                ...($statusNote ? [['type' => 'note', 'text' => $this->t('city_statistical.groups_missing')]] : []),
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
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.donors_title'), 'data' => $byDonor, 'sort' => $byCount],
                ['type' => 'table', 'data' => $byDonor, 'sort' => $byCount],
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
        // Aged at the report date (today), as the model report counts them.
        $ages = self::data('projects', ['field' => 'owner_years', 'bands' => [
            ['from' => 19, 'to' => 43, 'label' => '19-42'], ['from' => 43, 'to' => 60, 'label' => '43-59'], ['from' => 60, 'label' => '60+'],
        ], 'basis' => 'report'], $persons('total'));
        $marital = self::data('projects', ['field' => 'owner_marital'], $persons('total'));
        $education = self::data('projects', ['field' => 'owner_education_type'], [['key' => 'applicants', 'type' => 'persons', 'label' => $this->t('city_statistical.m_applicants'), 'percent' => 'total']]);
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
                ['type' => 'table', 'title' => $this->t('city_statistical.education_title'), 'data' => $education],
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
        $members = fn (string $source, array $rows, string $type = 'persons', ?string $percent = null, array $filters = []) => self::data($source, $rows,
            [array_filter(['key' => 'n', 'type' => $type, 'label' => $this->t('city_statistical.m_'.$type), 'percent' => $percent])], $filters);
        $share = fn (string $type, ?string $base = null) => [array_filter(['key' => 'n', 'type' => $type, 'label' => $this->t('city_statistical.m_'.$type), 'percent' => 'total', 'base' => $base])];
        $ages = self::data('family_members', ['field' => 'age', 'bands' => [
            ['from' => 0, 'to' => 6, 'label' => '0-5'], ['from' => 6, 'to' => 19, 'label' => '6-18'], ['from' => 19, 'to' => 60, 'label' => '19-59'], ['from' => 60, 'label' => '60+'],
        ]], $share('persons'), [], ['field' => 'sex']);
        // The type of education, "not educated" as its own row (the level of that name), and the type by the level (studying, graduated, ...).
        $education = $members('family_members', ['field' => 'education_type'], 'persons', 'total');
        $typeByLevel = self::data('family_members', ['field' => 'education_type'], $share('persons'), [], ['field' => 'education']);
        $home = $members('projects', ['field' => 'owner_home'], 'families', 'total');
        // The members' own current work only (never the applicant's), by type; members without a work type stay as "unspecified", so the
        // shares have the base of the model (every member who is not an applicant).
        $notApplicant = ['field' => 'is_beneficiary', 'op' => 'in', 'values' => ['no']];
        $jobs = $members('family_members', ['field' => 'work_type', 'empty_label' => $this->t('city_statistical.unspecified')], 'persons', 'total', [$notApplicant]);
        // Only the members with work information (a current work record); "unspecified" = those whose record has no type.
        $jobs['where'] = ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['relation' => 'current_work', 'op' => 'has']]]]];
        $residence = $members('family_members', ['field' => 'residence'], 'persons', 'total');
        // Living with the applicant: every member but those whose residence state is "non-resident" or "travelling".
        $away = $this->residenceIds(self::AWAY);
        $found = DB::table('person_states')->whereIn('name_ar', self::AWAY)->distinct()->count('name_ar');
        $livesWith = $found === count(self::AWAY)
            ? self::data('family_members', null, [['key' => 'n', 'type' => 'persons']], [['field' => 'residence', 'op' => 'not_in', 'values' => $away]])
            : null;
        $illness = $members('search_illness', ['field' => 'illness'], 'persons');
        $illnessShare = self::data('search_illness', ['field' => 'illness'], $share('persons', 'set'));
        // Loss records with their share (each record once, so the shares add up to 100 %); families without a share, since a family with
        // several kinds of loss is in several rows; the families with any loss, each once, in a card.
        $losses = self::data('search_losses', ['field' => 'loss_type'], [
            ['key' => 'records', 'type' => 'distinct', 'label' => $this->t('city_statistical.m_losses'), 'percent' => 'total'],
            ['key' => 'families', 'type' => 'families', 'label' => $this->t('city_statistical.m_families')],
        ]);

        return [
            ['type' => 'page', 'title' => $this->t('city_statistical.s3_title'), 'items' => [
                ['type' => 'section', 'title' => $this->t('city_statistical.s3_title')],
                ['type' => 'cards', 'cards' => [
                    ['label' => $this->t('city_statistical.c_members'), 'data' => self::data('family_members', null, [['key' => 'n', 'type' => 'persons']])],
                    ['label' => $this->t('city_statistical.c_families'), 'data' => self::data('family_members', null, [['key' => 'n', 'type' => 'families']])],
                    ...($livesWith === null ? [] : [['label' => $this->t('city_statistical.c_lives_with'), 'data' => $livesWith]]),
                ]],
                ['type' => 'table', 'title' => $this->t('city_statistical.member_ages_title'), 'data' => $ages],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.member_ages_title'), 'data' => $ages],
                ['type' => 'table', 'title' => $this->t('city_statistical.residence_title'), 'data' => $residence],
                ['type' => 'note', 'text' => $this->t($livesWith === null ? 'city_statistical.groups_missing' : 'city_statistical.residence_note')],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.health_education_title'), 'items' => [
                ['type' => 'table', 'title' => $this->t('city_statistical.medical_title'), 'data' => $illnessShare],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.medical_title'), 'data' => $illness],
                ['type' => 'note', 'text' => $this->t('city_statistical.medical_note')],
                ['type' => 'table', 'title' => $this->t('city_statistical.member_education_title'), 'data' => $education],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.member_education_title'), 'data' => $education],
                ['type' => 'table', 'title' => $this->t('city_statistical.education_level_title'), 'data' => $typeByLevel],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.work_home_title'), 'items' => [
                ['type' => 'table', 'title' => $this->t('city_statistical.job_type_title'), 'data' => $jobs],
                ['type' => 'table', 'title' => $this->t('city_statistical.home_title'), 'data' => $home],
                ['type' => 'chart', 'chart' => 'hbar', 'title' => $this->t('city_statistical.home_title'), 'data' => $home],
            ]],
            ['type' => 'page', 'title' => $this->t('city_statistical.losses_title'), 'items' => [
                ['type' => 'cards', 'cards' => [
                    ['label' => $this->t('city_statistical.c_loss_families'), 'data' => self::data('search_losses', null, [['key' => 'n', 'type' => 'families']])],
                ]],
                ['type' => 'table', 'data' => $losses],
                ['type' => 'chart', 'chart' => 'bar', 'title' => $this->t('city_statistical.losses_title'), 'data' => $losses],
                ['type' => 'note', 'text' => $this->t('city_statistical.losses_note')],
            ]],
        ];
    }

    /** The residence states of a member who does not live with the applicant, by the desktop's stored values (their keys). */
    private const AWAY = ['غير مقيم/ة', 'مسافر/ة'];

    /** @return list<int> the ids of the residence states with these stored values */
    private function residenceIds(array $keys): array
    {
        return DB::table('person_states')->whereIn('name_ar', $keys)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * New, existing, renovation and energy projects as groups of the project subtypes, by their English names and their project type.
     * $headline: the model's headline split, where solar projects count with the new ones (new + solar, existing, renovation).
     *
     * @return array{0: list<array{label: string, values: list<int>}>, 1: bool} the groups, and whether some could not be resolved
     */
    private function subtypeGroups(bool $headline): array
    {
        $rows = DB::table('project_subtypes as s')->leftJoin('project_types as t', 't.id', '=', 's.project_type_id')
            ->orderBy('s.id')->get(['s.id', 's.name_en', 't.name_en as type_en']);
        $sets = $headline ? ['new_solar' => [], 'existing' => [], 'renovation' => []] : ['new' => [], 'existing' => [], 'renovation' => [], 'energy' => []];
        foreach ($rows as $row) {
            $name = strtolower((string) $row->name_en);
            $type = strtolower((string) $row->type_en);
            $group = match (true) {
                $type === 'rehabilitation' || str_starts_with($name, 'renovation') => 'renovation',
                $type === 'solar power' || str_contains($name, 'solar') => $headline ? 'new_solar' : 'energy',
                str_starts_with($name, 'new project') => $headline ? 'new_solar' : 'new',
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
        return $this->groups(['ongoing' => $this->stateIds(StatisticsService::ONGOING), 'closed' => $this->stateIds(StatisticsService::CLOSED)], 'state_');
    }

    /**
     * The model's application statuses as groups of the states, by their English names (the states' keys, see ProjectStatus), never
     * their labels: pending, funded, rejected, withdrawn, initial (On Hold alone).
     */
    private function statusGroups(): array
    {
        return $this->groups([
            'pending' => $this->stateIds(['Under Review', 'Delayed', 'Accepted', 'Waiting']),
            'funded' => $this->stateIds(StatisticsService::FUNDED),
            'rejected' => $this->stateIds(['Rejected']),
            'withdrawn' => $this->stateIds(['Withdrew']),
            'initial' => $this->stateIds(['On Hold']),
        ], 'status_');
    }

    /** @return list<int> the ids of the states with these English names */
    private function stateIds(array $names): array
    {
        $this->states ??= DB::table('project_states')->orderBy('id')->get(['id', 'name_en']);

        return $this->states->filter(fn ($s) => in_array((string) $s->name_en, $names, true))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Taxis and other vehicles as one "vehicles" row, as the model does (by the list's own name); every other subcategory as it is. */
    private function subcategoryGroups(): array
    {
        $ids = DB::table('project_subcategories')->orderBy('id')->get(['id', 'name_ar', 'name_en'])
            ->filter(fn ($r) => in_array(strtolower(trim((string) ($r->name_en ?: $r->name_ar))), ['taxi', 'other vehicles'], true))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return $ids === [] ? [] : [['label' => $this->t('city_statistical.vehicles'), 'values' => $ids]];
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
