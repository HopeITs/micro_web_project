<?php

namespace App\Services\Search;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\People\PeopleService;
use App\Services\ProjectNumberAllocator;
use App\Services\Strength\StrengthService;
use App\Support\ArabicSearch;
use App\Support\Navigation;
use App\Support\ProjectStatus;
use App\Support\VisitsHub;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * F3 "Ctrl+K" search (docs/planning/ux-borrowed-features-2026-11.md), borrowed from HopeHR's
 * "search for a person, a page or a command". Everything it returns is limited by the account's own
 * capability per city: people by people.view, projects by projects.view, pages and commands by the
 * capability of the page. The term travels in the Livewire request body, never in a URL.
 */
final class GlobalSearch
{
    public const LIMIT = 6;

    /** Commands: something to start, each behind the capability its page checks again. */
    private const COMMANDS = [
        ['key' => 'new_application', 'icon' => 'plus', 'route' => 'applications.create', 'capability' => 'applications.manage', 'write' => true],
        ['key' => 'new_person', 'icon' => 'users', 'route' => 'people.create', 'capability' => 'people.manage'],
        ['key' => 'national_check', 'icon' => 'id', 'route' => 'people.national', 'capability' => 'people.manage'],
        ['key' => 'change_password', 'icon' => 'settings', 'route' => 'account.password', 'capability' => null],
        // X7 T6: the "add on a project" shortcut (shown only when some city allows at least one write, addCities); X7 T7c: add loan opens the loans page.
        ['key' => 'quick_add', 'icon' => 'plus', 'route' => 'quick-add', 'capability' => null, 'add' => ''],
        ['key' => 'add_loan', 'icon' => 'wallet', 'route' => 'finance.loans', 'capability' => 'finance.manage'],
    ];

    /**
     * X7 T6: what can be ADDED on one project from the "add on a project" page. `need` is a list of groups; the account must hold at
     * least one capability of every group in the project's city (applications.view is the base of the project's pages, as in PROJECT_ACTIONS).
     * `route` null = the panel is shown inline on the page.
     */
    public const ADD_ACTIONS = [
        'loan' => ['route' => 'finance.show', 'need' => [['applications.view'], ['finance.view'], ['finance.manage']], 'icon' => 'wallet'],
        'executive' => ['route' => 'executive.show', 'need' => [['applications.view'], ['executive_files.view'], ['executive_files.manage']], 'icon' => 'clipboard'],
        'deeds' => ['route' => 'applications.deeds', 'need' => [['applications.view'], ['finance.view'], ['finance.manage', 'executive_files.manage']], 'icon' => 'file'],
        'special_case' => ['route' => 'special-cases.project', 'query' => ['new' => 1], 'need' => [['applications.view'], ['special_cases.view'], ['special_cases.manage']], 'icon' => 'flag'],
        'checklist' => ['route' => 'checklists.show', 'need' => [['assessments.view'], ['assessments.manage']], 'icon' => 'task'],
        // X9.10: the strength score; StrengthService::canWrite is "any of WRITERS" in the city, entered here as the same rule. Words live in strength.entry.
        'strength' => ['route' => 'strength.show', 'need' => [['projects.view'], StrengthService::WRITERS], 'icon' => 'chart', 'title' => 'strength.entry.title', 'hint' => 'strength.entry.hint'],
        'purchasing' => ['route' => 'purchasing.show', 'need' => [['applications.view'], ['purchasing.view'], ['purchasing.manage']], 'icon' => 'cart'],
        'visit' => ['route' => 'visits.hub', 'need' => [['applications.view'], ['visits.view', 'me_visits.view'], ['visits.manage', 'me_visits.manage']], 'icon' => 'map'],
        'attachments' => ['route' => null, 'need' => [['projects.view'], ['attachments.download'], ['attachments.personal', 'attachments.legal', 'attachments.financial']], 'icon' => 'file'],
    ];

    /** What else a project page needs besides the picker's own capability, so a picked project never ends in a 403/404. */
    private const TARGET_ALSO = [
        'finance.show' => ['applications.view', 'finance.view'],
        'special-cases.project' => ['applications.view', 'special_cases.view'],
        'checklists.show' => ['assessments.view'],
        'executive.show' => ['applications.view', 'executive_files.view'],
        'purchasing.show' => ['applications.view', 'purchasing.view'],
    ];

    /** @return list<string> */
    public static function alsoFor(string $target): array
    {
        return self::TARGET_ALSO[$target] ?? [];
    }

    /**
     * X7 T3: what can be done on one project from the palette, in the order of the work. Each opens its page or form (nothing is
     * saved from the palette); the page checks its capability again. "any" = one of them is enough, "all" = each of these too; "base" = applications.view too
     * (as on the project page, ProjectWorkspace::build).
     */
    private const PROJECT_ACTIONS = [
        'visit' => ['route' => 'visits.hub', 'any' => ['visits.view', 'me_visits.view'], 'base' => true, 'icon' => 'map'],
        'payment' => ['route' => 'finance.show', 'any' => ['finance.view'], 'base' => true, 'icon' => 'wallet'],
        'checklist' => ['route' => 'checklists.show', 'any' => ['assessments.view'], 'base' => false, 'icon' => 'task'],
        // X9.3: the strength score opens for whoever may see the project; saving is checked again by StrengthService.
        'strength' => ['route' => 'strength.show', 'any' => ['projects.view'], 'base' => false, 'icon' => 'chart'],
        'edit' => ['route' => 'applications.edit', 'any' => ['applications.manage'], 'all' => ['people.manage'], 'base' => false, 'icon' => 'edit'], // ApplicationService::canWrite
        'special_cases' => ['route' => 'special-cases.project', 'any' => ['special_cases.view'], 'base' => true, 'icon' => 'flag'],
        'executive' => ['route' => 'executive.show', 'any' => ['executive_files.view'], 'base' => true, 'icon' => 'clipboard'],
        'purchasing' => ['route' => 'purchasing.show', 'any' => ['purchasing.view'], 'base' => true, 'icon' => 'cart'],
    ];

    public function __construct(private AccountAccess $access, private PeopleService $people) {}

    /**
     * The actions the account may take on one project it can see, filtered by the typed words (the label or one of its words:
     * «زيارة», «دفعة»…). Null when the project is not visible to the account.
     *
     * @return array{number: string, title: string, actions: list<array>}|null
     */
    public function projectContext(WebAccount $account, int $projectId, string $term = ''): ?array
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $projectId)->whereNull('p.deleted_at')
            ->first(['p.id', 'p.city_id', 'p.project_number', 'p.name', 'c.code']);
        if ($project === null || ! $this->access->check($account, (int) $project->city_id, 'projects.view')) {
            return null;
        }
        $number = ProjectNumberAllocator::display((string) $project->code, (int) $project->project_number);
        $term = trim(mb_substr($term, 0, 100));

        return ['number' => $number, 'title' => (string) $project->name, 'actions' => $this->actionsOn($account, (int) $project->id, (int) $project->city_id, $number, $term)];
    }

    /** @return list<array{title: string, meta: string, url: string, icon: string}> */
    private function actionsOn(WebAccount $account, int $project, int $city, string $number, string $term): array
    {
        $views = $this->access->check($account, $city, 'applications.view');
        $out = [];
        foreach (self::PROJECT_ACTIONS as $key => $action) {
            $allowed = ($views || ! $action['base']) && array_filter($action['any'], fn ($c) => $this->access->check($account, $city, $c)) !== []
                && array_filter($action['all'] ?? [], fn ($c) => ! $this->access->check($account, $city, $c)) === [];
            if (! $allowed || ! Route::has($action['route'])) {
                continue;
            }
            $label = __('hc.cmd_act.'.$key);
            if ($term !== '' && ! $this->matches($term, $label.' '.__('hc.cmd_words.'.$key), $key)) {
                continue;
            }
            $out[] = ['title' => $label, 'meta' => $number, 'url' => route($action['route'], ['locale' => app()->getLocale(), 'project' => $project]), 'icon' => $action['icon']];
        }

        return $out;
    }

    /**
     * @return array{people: list<array>, projects: list<array>, pages: list<array>, commands: list<array>}
     */
    public function search(WebAccount $account, string $term): array
    {
        $term = trim(mb_substr($term, 0, 100));
        $commands = $this->commands($account, $term);
        $commandUrls = array_column($commands, 'url');
        $pages = array_values(array_filter($this->pages($account, $term), fn ($page) => ! in_array($page['url'], $commandUrls, true)));
        $out = ['people' => [], 'projects' => [], 'pages' => $pages, 'commands' => $commands];
        if (mb_strlen($term) < 2) {
            return $out;
        }
        $out['projects'] = $this->projects($account, $term);
        $out['commands'] = [...$out['commands'], ...$this->projectActions($account, $out['projects'])];
        if (ProjectNumberAllocator::parse($term) === null || strlen(preg_replace('/\D/', '', $term)) >= 5) {
            $out['people'] = $this->peopleFor($account, $term);
        }

        return $out;
    }

    private function peopleFor(WebAccount $account, string $term): array
    {
        if ($this->people->cityIds($account) === []) {
            return [];
        }
        $locale = app()->getLocale();

        return collect($this->people->search($account, ['q' => $term])->items())->take(self::LIMIT)->map(fn ($p) => [
            'title' => trim($p->first_name.' '.$p->father_name.' '.$p->last_name),
            'meta' => ($locale === 'en' && $p->city_en ? $p->city_en : $p->city_ar).($p->national_number ? ' · '.$p->national_number : ''),
            'url' => route('people.show', ['locale' => $locale, 'person' => $p->id]),
            'icon' => 'user',
        ])->values()->all();
    }

    private function projects(WebAccount $account, string $term): array
    {
        return $this->projectsFor($account, $term, 'projects.view', self::LIMIT);
    }

    /**
     * Projects matching a number ("DAM-1041", "1041") or words of the project or beneficiary name, limited to the cities where the
     * account holds $capability. Shared by Ctrl+K and the "add new" project pickers (checklist, special cases).
     *
     * X7 T6: `$also` = capabilities the target page needs besides $capability (all must be held in the same city), and `$only` = city ids
     * the result is narrowed to.
     *
     * @param  list<string>  $also
     * @param  list<int>|null  $only
     * @return list<array<string, mixed>>
     */
    public function projectsFor(WebAccount $account, string $term, string $capability, int $limit = self::LIMIT, array $also = [], ?array $only = null): array
    {
        $term = trim(mb_substr($term, 0, 100));
        if (mb_strlen($term) < 1) {
            return [];
        }
        $cities = $this->access->citiesWithAll($account, [$capability, ...$also])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($only !== null) {
            $cities = array_values(array_intersect($cities, $only));
        }
        if ($cities === []) {
            return [];
        }
        $current = DB::table('project_state_history')->select('project_id', 'project_state_id')->where('is_current', true)->whereNull('deleted_at');
        $first = DB::table('project_applicants')->whereNull('deleted_at')->select('project_id', DB::raw('MIN(person_id) as person_id'))->groupBy('project_id');
        $query = DB::table('projects')->join('cities as c', 'c.id', '=', 'projects.city_id')
            ->leftJoinSub($current, 'cs', 'cs.project_id', '=', 'projects.id')->leftJoin('project_states as st', 'st.id', '=', 'cs.project_state_id')
            ->leftJoinSub($first, 'ap', 'ap.project_id', '=', 'projects.id')->leftJoin('people as b', 'b.id', '=', 'ap.person_id')
            ->whereNull('projects.deleted_at')->whereIn('projects.city_id', $cities)
            ->select('projects.id', 'projects.city_id', 'projects.project_number', 'projects.name', 'c.code', 'c.name_ar as city_ar', 'c.name_en as city_en', 'st.name_ar as state_ar', 'st.name_en as state_en',
                'b.first_name', 'b.father_name', 'b.last_name');

        $number = ProjectNumberAllocator::parse($term);
        if ($number !== null) {
            // While typing "DAM-10" the user is on the way to DAM-1001: match the number's start, exact first.
            [$code, $value] = $number;
            $query->whereRaw('CAST(projects.project_number AS CHAR) LIKE ?', [$value.'%'])
                ->orderByRaw('CASE WHEN projects.project_number = ? THEN 0 ELSE 1 END', [$value])->orderBy('projects.project_number');
            if ($code !== null) {
                $query->where('c.code', $code);
            }
        } else {
            // Every word must match the project's name or a part of the beneficiary's name, Arabic letters folded.
            foreach (preg_split('/\s+/u', $term) as $word) {
                $applicants = DB::table('project_applicants as pa')->join('people as pp', 'pp.id', '=', 'pa.person_id')->whereNull('pa.deleted_at')
                    ->where(function ($q) use ($word) {
                        foreach (['pp.first_name', 'pp.father_name', 'pp.last_name'] as $column) {
                            ArabicSearch::orWhereLike($q, $column, $word);
                        }
                    })->select('pa.project_id');
                $query->where(function ($q) use ($word, $applicants) {
                    ArabicSearch::orWhereLike($q, 'projects.name', $word);
                    $q->orWhereIn('projects.id', $applicants);
                });
            }
        }
        $locale = app()->getLocale();

        return $query->orderByDesc('projects.request_date')->limit($limit)->get()->map(fn ($p) => [
            'title' => ProjectNumberAllocator::display($p->code, (int) $p->project_number).' · '.$p->name,
            'meta' => ($locale === 'en' && $p->city_en ? $p->city_en : $p->city_ar).($p->first_name ? ' · '.trim($p->first_name.' '.$p->father_name.' '.$p->last_name) : ''),
            'state' => $p->state_ar ? ($locale === 'en' && $p->state_en ? $p->state_en : $p->state_ar) : null,
            'tone' => ProjectStatus::tone($p->state_en), 'stateIcon' => ProjectStatus::icon($p->state_en),
            'url' => route('projects.show', ['locale' => $locale, 'project' => $p->id]),
            'icon' => 'folder', 'project' => $p->id, 'city' => (int) $p->city_id, 'number' => ProjectNumberAllocator::display($p->code, (int) $p->project_number),
        ])->values()->all();
    }

    /**
     * X7 T6: the actions the account may ADD on one project (ADD_ACTIONS), in the order of the work; null url = shown inline.
     *
     * @return list<array{key: string, title: string, hint: string, url: ?string, icon: string}>
     */
    public function addActions(WebAccount $account, int $project, int $city, ?string $only = null): array
    {
        $held = $this->grants($account)[$city] ?? [];
        $out = [];
        foreach (self::ADD_ACTIONS as $key => $action) {
            if (($only !== null && $only !== $key) || ! $this->meets($held, $action['need']) || ($action['route'] !== null && ! Route::has($action['route']))) {
                continue;
            }
            $out[] = ['key' => $key, 'title' => __($action['title'] ?? 'hc.add_act.'.$key), 'hint' => __($action['hint'] ?? 'hc.qa.hint.'.$key), 'icon' => $action['icon'],
                'url' => $action['route'] === null ? null : route($action['route'], ['locale' => app()->getLocale(), 'project' => $project] + ($action['query'] ?? []))];
        }

        return $out;
    }

    /**
     * X7 T6: the cities where the account may add at least one thing on a project ("loan" = the finance shortcut: only the loan and funding).
     *
     * @return list<int>
     */
    public function addCities(WebAccount $account, string $kind = ''): array
    {
        $out = [];
        foreach ($this->grants($account) as $city => $held) {
            foreach (self::ADD_ACTIONS as $key => $action) {
                if (($kind === '' || $key === 'loan') && $this->meets($held, $action['need'])) {
                    $out[] = $city;
                    break;
                }
            }
        }

        return $out;
    }

    /** @param array<string, true> $held  @param list<list<string>> $need */
    private function meets(array $held, array $need): bool
    {
        foreach ($need as $anyOf) {
            if (array_filter($anyOf, fn ($capability) => isset($held[$capability])) === []) {
                return false;
            }
        }

        return true;
    }

    /** One query: city id => [capability => true] for the active account's live grants. */
    private function grants(WebAccount $account): array
    {
        if (! $this->access->active($account)) {
            return [];
        }
        $out = [];
        foreach (DB::table('account_city_capabilities')->where('account_id', $account->getKey())->whereNull('revoked_at')->get(['city_id', 'capability']) as $row) {
            $out[(int) $row->city_id][$row->capability] = true;
        }

        return $out;
    }

    /** M4.10: for the top projects found, "Executive file of ALP-1001" and "Purchases of ALP-1001" for an account that may open those pages in the project's city. */
    private function projectActions(WebAccount $account, array $projects): array
    {
        $out = [];
        // A typed project number offers what can be done on that project (X7 T3; M4.13 started it with special cases).
        foreach (array_slice($projects, 0, 3) as $project) {
            foreach ($this->actionsOn($account, (int) $project['project'], (int) $project['city'], (string) $project['number'], '') as $action) {
                $out[] = ['title' => $action['title'].' · '.$project['number'], 'meta' => $project['title'], 'url' => $action['url'], 'icon' => $action['icon']];
            }
        }

        return $out;
    }

    private function pages(WebAccount $account, string $term): array
    {
        $out = [];
        foreach (Navigation::for($account) as $items) {
            foreach ($items as $item) {
                $label = __('hc.nav_'.$item['key']);
                if ($item['url'] && $this->matches($term, $label, $item['key'])) {
                    $out[] = ['title' => $label, 'url' => $item['url'], 'icon' => $item['icon'], 'key' => 'page:'.$item['key']];
                }
            }
        }

        // X4 W3b: the visit results and the visitor statistics are tabs, no longer menu items, but stay findable by name.
        foreach (VisitsHub::tabs($account) as $tab) {
            $key = ['results' => 'visit_results', 'statistics' => 'visitor_statistics'][$tab['key']] ?? null;
            if ($key !== null && $this->matches($term, $tab['label'], $key)) {
                $out[] = ['title' => $tab['label'], 'url' => $tab['url'], 'icon' => $tab['icon'], 'key' => 'page:'.$key];
            }
        }

        // The staff guide stands at the foot of the sidebar, outside the groups, for every account.
        if ($term !== '' && $this->matches($term, __('guide.nav'), 'guide')) {
            $out[] = ['title' => __('guide.nav'), 'url' => route('guide', ['locale' => app()->getLocale()]), 'icon' => 'info', 'key' => 'page:guide'];
        }

        return array_slice($out, 0, $term === '' ? 8 : self::LIMIT);
    }

    private function commands(WebAccount $account, string $term): array
    {
        $out = [];
        foreach (self::COMMANDS as $command) {
            if (! Route::has($command['route']) || ($command['capability'] && $this->access->cities($account, $command['capability'])->isEmpty())
                || (($command['write'] ?? false) && app(ApplicationService::class)->cities($account) === []) // the form's own rule
                || (isset($command['add']) && $this->addCities($account, $command['add']) === [])) {
                continue;
            }
            $label = __('hc.cmd_'.$command['key']);
            if ($this->matches($term, $label, $command['key'])) {
                $out[] = ['title' => $label, 'url' => route($command['route'], ['locale' => app()->getLocale()] + (($command['add'] ?? '') !== '' ? ['kind' => $command['add']] : [])), 'icon' => $command['icon'], 'key' => 'cmd:'.$command['key']];
            }
        }

        return $out;
    }

    private function matches(string $term, string $label, string $key): bool
    {
        if ($term === '') {
            return true;
        }
        $needle = Str::lower(ArabicSearch::fold($term));

        return Str::contains(Str::lower(ArabicSearch::fold($label)), $needle) || Str::contains(str_replace('_', ' ', $key), $needle);
    }
}
