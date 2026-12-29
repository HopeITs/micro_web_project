<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\Agenda\Agenda;
use App\Services\Field\VisitScheduleService;
use App\Services\Finance\ExecutiveFilesList;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\MySteps;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Reports\ReachCounter;
use App\Services\Staff\NoticeService;
use App\Services\Staff\NotificationInboxService;
use App\Services\Website\StoryService;
use App\Support\CountCache;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\QuerySpec;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Today" (X17.1.4, owner 28 December 2026): what the home page shows, by what the account may do. It only reads. Rules:
 *  - a number is counted in the cities that hold its capability, and opens the list with the same rows in the same cities;
 *  - paid, left and overdue amounts, and the instalments behind them, need `finance.manage` in the city (`finance.view` is not enough);
 *  - "funded" is every project that received money, whatever its state now, by the year of its first loan;
 *  - a part that cannot be worked out is left out and reported; the page still opens.
 */
final class Today
{
    /** Rows of a kind of work before "show the whole list". */
    public const ROWS = 7;

    public const MANAGER_ROWS = 5;

    /** "Within 7 days": today and the six days after it (as VisitScheduleService). */
    public const WEEK = VisitScheduleService::WEEK;

    /** A wait longer than this is written in red. */
    private const LATE_DECISION_DAYS = 90;

    private const LATE_STUDY_DAYS = 120;

    /** Years of the chart of funded projects, this one included. */
    private const CHART_YEARS = 6;

    /** Steps of a phase shown in "where the files stand". */
    private const TOP_STEPS = 3;

    private const OVERDUE = ['overdue_installments' => ['op' => 'gt', 'values' => ['0']]];

    /** The instalment in dollars at its loan's own rate; NULL for a loan in SYP without a rate. */
    private const INSTALLMENT_USD = "CASE WHEN l.currency = 'USD' THEN i.amount WHEN l.currency IN ('SYP', 'SP') AND COALESCE(l.exchange_rate, 0) > 1 THEN i.amount / l.exchange_rate END";

    private WebAccount $account;

    /** @var array<int, object> every city by id */
    private array $cities = [];

    private int $limit = self::ROWS;

    /** @var ?Collection<int, object> read once for the expired and the soon expiring files */
    private ?Collection $executiveFiles = null;

    /** @var ?array<string, int> the project states by English name */
    private ?array $states = null;

    public function __construct(private AccountAccess $access, private AccessRoles $roles, private FollowBoard $board, private MySteps $steps, private NotificationInboxService $inbox) {}

    /**
     * @return array{manager: bool, cities: list<string>, figures: list<array<string, mixed>>, flow: ?array<string, array<string, mixed>>,
     *               segments: list<array<string, mixed>>, attention: ?array<string, mixed>, changes: ?array{count: int, href: string},
     *               agenda: ?array{rows: list<array<string, mixed>>, href: string}, chart: ?list<array{year: int, count: int, share: int, href: string}>}
     */
    public function build(WebAccount $account): array
    {
        $this->account = $account;
        $this->cities = DB::table('cities')->orderBy('id')->get(['id', 'code', 'name_ar', 'name_en'])->keyBy('id')->all();
        $manager = $this->board->manages($account);
        $this->limit = $manager ? self::MANAGER_ROWS : self::ROWS;

        $files = $this->held('tasks.view') === [] ? null : rescue(fn () => $this->board->files($account, []));
        $mine = $files === null || ! $this->steps->canAct($account) ? null : rescue(function () use ($account, $files) {
            $rows = $this->steps->rows($account, $files);
            $this->steps->remember($account, count($rows));

            return $rows;
        });
        $roles = collect($this->held('projects.view'))->flatMap(fn (int $city) => $this->roles->roles($account, $city))->unique()->all();
        // A manager who also holds another role sees the work of that role too.
        $worker = ! $manager || array_diff($roles, ['administrator']) !== [];

        // Null when it could not be counted: its figure, chip and column are then left out, never shown as 0.
        $late = $this->held('finance.manage', 'finance.view', 'projects.view') === [] ? [] : rescue(fn () => $this->overdueByCity());
        $visits = $this->visitCities() === [] ? [] : rescue(fn () => $this->visitsByCity());
        $decisions = $this->held('lifecycle.manage', 'projects.view') === [] ? [] : rescue(fn () => $this->decisionsByCity());

        $activities = app(Agenda::class)->cities($account)->isEmpty() ? null : rescue(fn () => app(Agenda::class)->mine($account, 0));
        $segments = $this->segments($manager, $worker, $roles, $files, $mine, $late, $visits, $decisions, $activities);
        $work = array_filter($segments, fn (array $s) => $s['key'] !== 'notices' && ($s['count'] > 0 || count($segments) > 1));
        $home = $this->held('projects.view');

        return [
            'manager' => $manager,
            'cities' => $home === [] || count($home) === count($this->cities) ? [] : array_map(fn (int $id) => $this->cityName($id), $home),
            'figures' => $this->figures($manager, $roles, $late),
            // Whoever has nothing to do still sees where the files stand.
            'flow' => $files !== null && ($manager || $work === []) ? $this->flow($files) : null,
            'segments' => $work === [] ? array_values(array_filter($segments, fn (array $s) => $s['count'] > 0)) : $segments,
            'attention' => $manager ? $this->attention($decisions, $late, $visits) : null,
            'changes' => $home === [] ? null : rescue(fn () => $this->stateChanges($home)),
            'agenda' => $activities === null ? null : $this->agendaToday($activities, $mine !== null),
            'chart' => $home === [] ? null : rescue(fn () => $this->fundedChart($home)),
        ];
    }

    /**
     * Projects whose state changed in the last days: replaces the "state changed" notices (owner, 21 December 2026). A new application
     * (Waiting) is no change.
     *
     * @param  list<int>  $cities
     * @return ?array{count: int, href: string}
     */
    private function stateChanges(array $cities): ?array
    {
        $names = DB::table('project_states')->where('name_en', '<>', LifecycleService::WAITING)->pluck('name_en')->all();
        $filters = ['state_changed_on' => ['op' => 'between', 'values' => [today()->subDays(self::WEEK - 1)->toDateString(), today()->toDateString()]]] + $this->stateFilter($names);
        $count = $this->projectRows($filters, $cities)->count();

        return $count === 0 ? null : ['count' => $count, 'href' => $this->projects($filters, $cities, '-state_changed_on')];
    }

    // ---------------------------------------------------------------- the figures

    /** @param list<string> $roles @param ?array<int, object> $late @return list<array{key: string, value: string, label: string, href: string, note: ?array{text: string, href: string}, uncounted: ?string}> */
    private function figures(bool $manager, array $roles, ?array $late): array
    {
        $cities = $this->held('projects.view');
        if ($cities === []) {
            return [];
        }
        $finance = $this->held('finance.manage') !== [];
        $keys = match (true) {
            $manager => ['funded', 'lent', 'overdue', 'reached'],
            $finance => ['overdue', 'lent'],
            default => [],
        };
        if (! $manager && in_array('monitoring', $roles, true)) {
            $keys = [...$keys, 'funded', 'visited'];
        }
        $keys = $keys === [] ? ['funded', 'reached'] : $keys;

        $year = (int) now()->year;
        $funded = in_array('funded', $keys, true) || in_array('lent', $keys, true) ? rescue(fn () => $this->fundedByYear($cities, $year)) : null;
        $out = [];
        foreach ($keys as $key) {
            $figure = match ($key) {
                'funded' => $funded === null ? null : $this->figure('funded', number_format($funded[$year]->projects), trans_choice('desk.fig.funded', $funded[$year]->projects, ['year' => $year]),
                    $this->projects($this->fundedIn($year), $cities), [__('desk.fig.in_year', ['value' => number_format($funded[$year - 1]->projects), 'year' => $year - 1]), $this->projects($this->fundedIn($year - 1), $cities)]),
                'lent' => $funded === null ? null : $this->figure('lent', $this->usd($funded[$year]->usd), __('desk.fig.lent', ['year' => $year]),
                    $this->lentHref($year, $cities), [__('desk.fig.in_year', ['value' => $this->usd($funded[$year - 1]->usd), 'year' => $year - 1]), $this->lentHref($year - 1, $cities)],
                    $this->uncountedLoans($funded, $year)),
                'overdue' => $late === null || $this->held('finance.manage', 'finance.view', 'projects.view') === [] ? null : $this->overdueFigure($late),
                'reached' => rescue(fn () => $this->reachedFigure($cities)),
                'visited' => rescue(fn () => $this->visitedFigure($year)),
            };
            $figure === null || $out[] = $figure;
        }

        return $out;
    }

    /** @param ?array{0: string, 1: string} $note */
    private function figure(string $key, string $value, string $label, string $href, ?array $note = null, ?string $uncounted = null): array
    {
        return ['key' => $key, 'value' => $value, 'label' => $label, 'href' => $href, 'note' => $note === null ? null : ['text' => $note[0], 'href' => $note[1]],
            'uncounted' => $uncounted];
    }

    /** Loans in SYP without a rate, which are in no dollar amount, by year. @param array<int, object> $funded */
    private function uncountedLoans(array $funded, int $year): ?string
    {
        $years = array_filter([$year => $funded[$year]->uncounted, $year - 1 => $funded[$year - 1]->uncounted]);
        $parts = array_map(fn (int $y, int $n) => __('desk.fig.in_year', ['value' => number_format($n), 'year' => $y]), array_keys($years), $years);

        return $parts === [] ? null : __('desk.fig.uncounted', ['n' => implode(app()->isLocale('ar') ? '، ' : ', ', $parts)]);
    }

    /** Isolated, or an Arabic line puts the sign on the wrong side. */
    private function usd(float $amount): string
    {
        return "\u{2066}$".number_format($amount)."\u{2069}";
    }

    /** @return array<string, array{op: string, values: list<string>}> the filters of the projects funded in the year */
    private function fundedIn(int $from, ?int $to = null): array
    {
        return ['funded' => ['op' => 'in', 'values' => ['funded']], 'fund_date' => ['op' => 'between', 'values' => [$from.'-01-01', ($to ?? $from).'-12-31']]];
    }

    /**
     * The projects funded in the year and in the year before, with what they were lent in dollars: the projects list's own fields.
     *
     * @param  list<int>  $cities
     * @return array<int, object{projects: int, usd: float, uncounted: int}>
     */
    private function fundedByYear(array $cities, int $year): array
    {
        $dataset = new ProjectsDataset;
        $fields = [$dataset->field('fund_date')->sql, $dataset->field('loan_usd')->sql];
        $rows = $this->projectRows($this->fundedIn($year - 1, $year), $cities)->toBase()
            ->selectRaw("CASE WHEN {$fields[0]} >= ? THEN {$year} ELSE ".($year - 1).' END as fund_year', [$year.'-01-01'])->selectRaw("{$fields[1]} as usd")
            ->selectRaw("(SELECT COUNT(*) FROM loans lx WHERE lx.project_id = projects.id AND lx.deleted_at IS NULL AND lx.currency IN ('SYP', 'SP') AND COALESCE(lx.exchange_rate, 0) <= 1) as uncounted");
        $totals = CountCache::remember('today-funded', $rows, fn () => DB::query()->fromSub($rows, 'f')->groupBy('fund_year')
            ->selectRaw('fund_year, COUNT(*) as projects, SUM(usd) as usd, SUM(uncounted) as uncounted')->get()->map(fn ($r) => (array) $r)->all());
        $totals = collect($totals)->keyBy('fund_year');

        return collect([$year, $year - 1])->mapWithKeys(fn (int $y) => [$y => (object) ['projects' => (int) ($totals[$y]['projects'] ?? 0),
            'usd' => (float) ($totals[$y]['usd'] ?? 0), 'uncounted' => (int) ($totals[$y]['uncounted'] ?? 0)]])->all();
    }

    /**
     * The projects funded in each of the last years; the list of a year shows the same ones. Null when there is none.
     *
     * @param  list<int>  $cities
     * @return ?list<array{year: int, count: int, share: int, href: string}>
     */
    private function fundedChart(array $cities): ?array
    {
        $to = (int) now()->year;
        $from = $to - self::CHART_YEARS + 1;
        $rows = $this->projectRows($this->fundedIn($from, $to), $cities)->toBase()->selectRaw('SUBSTR('.(new ProjectsDataset)->field('fund_date')->sql.', 1, 4) as fund_year');
        $counts = CountCache::remember('today-chart', $rows, fn () => DB::query()->fromSub($rows, 'f')->groupBy('fund_year')->selectRaw('fund_year, COUNT(*) as n')->pluck('n', 'fund_year')->all());
        $most = max([0, ...array_map('intval', $counts)]);

        return $most === 0 ? null : array_map(fn (int $year) => ['year' => $year, 'count' => $n = (int) ($counts[$year] ?? 0), 'share' => (int) round($n / $most * 100),
            'href' => $this->projects($this->fundedIn($year), $cities)], range($from, $to));
    }

    /** @param list<int> $cities the statistics page: what the projects funded in the year were lent, in dollars, by city */
    private function lentHref(int $year, array $cities): string
    {
        return route('analyze', $this->locale() + ['ds' => 'projects', 'rows' => 'city', 'm' => 'sum', 'mf' => 'loan_usd', 'f' => $this->fundedIn($year) + $this->cityFilter($cities, 'projects.view')]);
    }

    /** @param array<int, object> $late */
    private function overdueFigure(array $late): array
    {
        $late = collect($late);
        $projects = (int) $late->sum('projects');
        $uncounted = (int) $late->sum('uncounted');
        $cities = $this->held('finance.manage', 'finance.view', 'projects.view');

        return $this->figure('overdue', number_format($projects), trans_choice('desk.fig.overdue', $projects), $this->overdueHref($cities),
            $this->paymentCities() !== $cities ? null : [__('desk.fig.worth', ['value' => $this->usd((float) $late->sum('usd'))]), $this->payments(['view' => 'overdue', 'f' => ['status' => ['op' => 'in', 'values' => ['overdue']]]])], $uncounted === 0 ? null : __('desk.fig.uncounted', ['n' => number_format($uncounted)]));
    }

    /** @param list<int> $cities */
    private function reachedFigure(array $cities): array
    {
        $filter = ['funded' => $this->fundedIn(0)['funded']];
        $reach = app(ReachCounter::class)->count($this->projectRows($filter, $cities));
        $href = $this->projects($filter, $cities);

        return $this->figure('reached', number_format($reach['reached']), trans_choice('desk.fig.reached', $reach['reached']), $href,
            [trans_choice('desk.fig.of_funded', $reach['projects'], ['count' => number_format($reach['projects'])]), $href]);
    }

    /** The monitoring visits (M1 to M5) made this year; the opening and closing visits have no list of their own by year. */
    private function visitedFigure(int $year): ?array
    {
        $dataset = DatasetRegistry::find('search_me_visits');
        $cities = $dataset === null ? [] : $this->held(...$dataset->viewCapabilities());
        if ($cities === []) {
            return null;
        }
        $filters = fn (int $y) => ['visit_date' => ['op' => 'between', 'values' => [$y.'-01-01', $y.'-12-31']]];
        $count = fn (int $y) => $this->apply($dataset->query(), $dataset, $filters($y))->whereIn($dataset->cityColumn(), $cities)->toBase()->count();
        $href = fn (int $y) => route('explore.index', $this->locale() + ['s' => 'visits', 'ds' => $dataset->key(), 'f' => $filters($y)]);
        $now = $count($year);

        return $this->figure('visited', number_format($now), trans_choice('desk.fig.visited', $now, ['year' => $year]), $href($year),
            [__('desk.fig.in_year', ['value' => number_format($count($year - 1)), 'year' => $year - 1]), $href($year - 1)]);
    }

    // ---------------------------------------------------------------- where the files stand

    /** @param list<array<string, mixed>> $files @return array<string, array{count: int, href: string, steps: list<array{name: string, count: int, href: string}>}> by phase */
    private function flow(array $files): array
    {
        $phases = collect($files)->groupBy(fn (array $f) => $f['at']['phase']);

        return collect(FollowBoard::PHASES)->mapWithKeys(fn (string $phase) => [$phase => [
            'count' => count($phases[$phase] ?? []), 'href' => $this->follow(['tab' => 'team', 'phase' => $phase]),
            'steps' => collect($phases[$phase] ?? [])->groupBy(fn (array $f) => $f['at']['id'])->sortByDesc(fn ($rows) => count($rows))->take(self::TOP_STEPS)
                ->map(fn ($rows, $id) => ['name' => $rows[0]['at']['name'], 'count' => count($rows), 'href' => $this->follow(['tab' => 'team', 'phase' => $phase, 'step' => $id])])->values()->all(),
        ]])->all();
    }

    // ---------------------------------------------------------------- "where attention is needed", by city

    /** @return array{columns: list<string>, rows: list<array{city: string, cells: array<string, array{count: int, href: string}>}>} */
    private function attention(?array $decisions, ?array $late, ?array $visits): array
    {
        $can = ['decisions' => $this->held('lifecycle.manage', 'projects.view'), 'overdue' => $this->held('finance.manage', 'finance.view', 'projects.view'), 'missed' => $this->visitCities()];
        $columns = array_keys(array_filter($can, fn (array $cities, string $key) => $cities !== [] && ['decisions' => $decisions, 'overdue' => $late, 'missed' => $visits][$key] !== null, ARRAY_FILTER_USE_BOTH));
        $rows = [];
        foreach ($this->held('lifecycle.manage') as $city) {
            $cells = [
                'decisions' => ['count' => (int) ($decisions[$city] ?? 0), 'href' => $this->projects($this->stateFilter([LifecycleService::WAITING, LifecycleService::UNDER_REVIEW]), [$city])],
                'overdue' => ['count' => (int) ($late[$city]->projects ?? 0), 'href' => $this->overdueHref([$city])],
                'missed' => ['count' => (int) ($visits[$city]->missed ?? 0), 'href' => $this->schedule('missed', [$city])],
            ];
            $rows[] = ['city' => $this->cityName($city), 'cells' => array_filter(array_intersect_key($cells, array_flip($columns)), fn (string $key) => in_array($city, $can[$key], true), ARRAY_FILTER_USE_KEY)];
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    // ---------------------------------------------------------------- "asked of you"

    /**
     * The kinds of work, in the order of the chips. The first ones always show; the others only while something waits in them.
     *
     * @return list<array{key: string, count: int, href: ?string, rows: list<array<string, mixed>>, late: ?int}>
     */
    private function segments(bool $manager, bool $worker, array $roles, ?array $files, ?array $mine, ?array $late, ?array $visits, ?array $decisions, ?array $activities): array
    {
        $finance = $this->held('finance.manage', 'finance.view', 'projects.view') !== [];
        $monitoring = in_array('monitoring', $roles, true);
        $overdue = $finance ? ['overdue' => fn () => $late === null ? null : $this->overdue($late)] : [];
        $missed = $this->visitCities() !== [] ? ['missed' => fn () => $visits === null ? null : $this->visits('missed', (int) collect($visits)->sum('missed'))] : [];
        $week = $this->visitCities() !== [] ? ['visits' => fn () => $visits === null ? null : $this->visits('week', (int) collect($visits)->sum('week'))] : [];

        $first = $manager ? ['decisions' => fn () => $decisions === null ? null : $this->decisions($decisions), 'stuck' => fn () => $files === null ? null : $this->stuck($files)] + $overdue + $missed : [];
        $more = [];
        if ($worker) {
            $first += $mine === null ? [] : ['steps' => fn () => $this->mySteps($mine)];
            $first += $overdue + ($this->paymentCities() !== [] ? ['week' => fn () => $this->week()] : []);
            $monitoring ? $first += $week + $missed : $more += $week + $missed;
            $manager || $first += $this->held('applications.manage', 'projects.view') !== [] ? ['study' => fn () => $this->study()] : [];
        }
        $more += [
            'no_loan' => fn () => $this->noLoan(), 'executive_expired' => fn () => $this->executive('expired'), 'executive_soon' => fn () => $this->executive('soon'),
            'story_returns' => fn () => $this->storyReturns(), 'agenda' => fn () => $activities === null ? null : $this->lateActivities($activities), 'notices' => fn () => $this->notices(),
        ];

        $out = [];
        foreach ($first + $more as $key => $make) {
            $segment = rescue($make);
            if ($segment !== null && ($segment['count'] > 0 || isset($first[$key]))) {
                $out[] = ['key' => $key] + $segment;
            }
        }

        return $this->named($out);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the late ones first
     * @param  ?int  $late  how many of `$count` are late, which then stand in a group of their own; null for a kind that is all late or never is
     */
    private function segment(int $count, ?string $href, array $rows, ?int $late = null): array
    {
        return ['count' => $count, 'href' => $href, 'rows' => $rows, 'late' => $late];
    }

    /**
     * One line: when, who, what, and what to do about it.
     *
     * @param  object|array{project_id: ?int, city_id: int, project_number: mixed}  $row
     * @return array<string, mixed>
     */
    private function row(object|array $row, string $when, bool $late, ?string $what, string $action, string $href, ?string $name = null, ?string $step = null, ?int $id = null): array
    {
        $row = (object) $row;

        return ['id' => $id ?? (int) $row->project_id, 'project' => $row->project_id === null ? null : (int) $row->project_id, 'name' => $name, 'project_name' => $row->project_name ?? null,
            'city' => $this->cityName((int) $row->city_id), 'code' => $this->cities[(int) $row->city_id]->code ?? '', 'number' => $row->project_number,
            'when' => $when, 'late' => $late, 'step' => $step, 'what' => $what, 'action' => $action, 'href' => $href];
    }

    /** Fills the beneficiary of every row that has none: one question for all the kinds. @param list<array<string, mixed>> $segments */
    private function named(array $segments): array
    {
        $ids = collect($segments)->flatMap(fn (array $s) => $s['rows'])->where('name', null)->pluck('project')->filter()->unique()->values()->all();
        $people = $ids === [] ? collect() : rescue(fn () => DB::table('project_applicants as a')->join('people as e', 'e.id', '=', 'a.person_id')->whereNull('a.deleted_at')->whereNull('e.deleted_at')
            ->whereIn('a.project_id', $ids)->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 WHEN a.role = 'شريك' THEN 1 ELSE 2 END")->orderBy('a.id')
            ->get(['a.project_id', 'e.first_name', 'e.last_name'])->groupBy('project_id')->map(fn ($rows) => trim($rows[0]->first_name.' '.$rows[0]->last_name)), collect());
        foreach ($segments as &$segment) {
            foreach ($segment['rows'] as &$row) {
                $row['name'] = $row['name'] ?: ($people[$row['project']] ?? '') ?: ($row['project_name'] ?: __('hc.not_set'));
            }
        }

        return $segments;
    }

    /** @param array<int, int> $byCity */
    private function decisions(array $byCity): array
    {
        $states = [LifecycleService::WAITING, LifecycleService::UNDER_REVIEW];
        $cities = $this->held('lifecycle.manage', 'projects.view');

        return $this->segment((int) array_sum($byCity), $this->projects($this->stateFilter($states), $cities),
            $this->requests($states, $cities, self::LATE_DECISION_DAYS, __('desk.do.decide'), fn (int $id) => $this->project($id, '#lifecycle')), $this->lateRequests($states, $cities, self::LATE_DECISION_DAYS));
    }

    private function study(): array
    {
        $states = [LifecycleService::UNDER_REVIEW];
        $cities = $this->held('applications.manage', 'projects.view');

        return $this->segment($this->inState($cities, $states)->count(), $this->projects($this->stateFilter($states), $cities),
            $this->requests($states, $cities, self::LATE_STUDY_DAYS, __('desk.do.study'), fn (int $id) => $this->project($id)), $this->lateRequests($states, $cities, self::LATE_STUDY_DAYS));
    }

    /** Accepted projects without a loan, for whoever records the loan. */
    private function noLoan(): ?array
    {
        $cities = $this->held('finance.manage', 'finance.view', 'applications.view', 'projects.view');
        if ($cities === []) {
            return null;
        }
        $states = [LifecycleService::ACCEPTED];
        $without = fn (Builder $q) => $q->whereNotExists(fn (Builder $l) => $l->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at'));
        $count = $without($this->inState($cities, $states))->count();

        return $this->segment($count, $this->projects($this->stateFilter($states) + ['loan_amount' => ['op' => 'empty', 'values' => []]], $cities),
            $count === 0 ? [] : $this->requests($states, $cities, self::LATE_DECISION_DAYS, __('desk.do.loan'), fn (int $id) => route('finance.show', $this->locale() + ['project' => $id]), $without),
            $count === 0 ? 0 : $this->lateRequests($states, $cities, self::LATE_DECISION_DAYS, $without));
    }

    /** How many of requests() have waited longer than `$lateAfter` days. */
    private function lateRequests(array $states, array $cities, int $lateAfter, ?\Closure $also = null): int
    {
        $query = $this->inState($cities, $states)->where('p.request_date', '<', today()->subDays($lateAfter)->toDateString());
        $also === null || $also($query);

        return $query->count();
    }

    /** The projects in the states, the longest waiting request first. @return list<array<string, mixed>> */
    private function requests(array $states, array $cities, int $lateAfter, string $action, \Closure $href, ?\Closure $also = null): array
    {
        $query = $this->inState($cities, $states);
        $also === null || $also($query);

        // A request without a date goes last: how long it waits is not known.
        return $query->orderByRaw('CASE WHEN p.request_date IS NULL THEN 1 ELSE 0 END')->orderBy('p.request_date')->orderBy('p.id')->limit($this->limit)
            ->get(['p.id as project_id', 'p.city_id', 'p.project_number', 'p.name as project_name', 'p.request_date'])
            ->map(function (object $r) use ($lateAfter, $action, $href) {
                $days = $r->request_date === null ? null : max(0, (int) Carbon::parse($r->request_date)->startOfDay()->diffInDays(today()));

                return $this->row($r, $this->since($days), $days !== null && $days > $lateAfter, $r->project_name, $action, $href((int) $r->project_id));
            })->all();
    }

    /** @param list<array<string, mixed>> $files */
    private function stuck(array $files): array
    {
        $rows = $this->board->inTab($files, 'stuck');

        return $this->segment(count($rows), $this->follow(['tab' => 'stuck']), array_map(fn (array $r) => $this->file($r, true,
            $r['at']['role'] === null ? null : __('desk.what.with', ['role' => __('admin.bundles.'.$r['at']['role'])])), array_slice($rows, 0, $this->limit)));
    }

    /** @param list<array<string, mixed>> $rows */
    private function mySteps(array $rows): array
    {
        $late = array_filter($rows, fn (array $r) => $r['stuck'] || $r['urgent']);
        $rows = [...$late, ...array_diff_key($rows, $late)];

        return $this->segment(count($rows), $this->follow(['tab' => 'mine']), array_map(fn (array $r) => $this->file($r, $r['stuck'] || $r['urgent'],
            $r['urgent'] ? __('follow.board.told_tag') : null), array_slice($rows, 0, $this->limit)), count($late));
    }

    private function file(array $r, bool $late, ?string $what): array
    {
        // The volunteer and the decision are set in their own places of the project page.
        $href = $this->project($r['id'], ['responsible' => '#follow-path', 'decision' => '#lifecycle'][$r['at']['proof']] ?? '#progress');

        return $this->row(['project_id' => $r['id'], 'city_id' => $r['city_id'], 'project_number' => $r['number']], $this->since($r['days']), $late, $what, $this->steps->work($this->account, $r), $href, $r['name'], $r['at']['name']);
    }

    /** Projects with overdue instalments, those with the most of them first. @param array<int, object> $byCity */
    private function overdue(array $byCity): array
    {
        $count = (int) collect($byCity)->sum('projects');
        $rows = $count === 0 ? collect() : $this->overdueInstallments()->groupBy('p.id', 'p.city_id', 'p.project_number')
            ->selectRaw("p.id as project_id, p.city_id, p.project_number, COUNT(*) as n, SUM(CASE WHEN l.currency = 'USD' THEN i.amount ELSE 0 END) as usd, SUM(CASE WHEN l.currency = 'USD' THEN 0 ELSE i.amount END) as syp")
            ->orderByDesc('n')->orderByRaw('MIN(i.due_on)')->orderBy('p.id')->limit($this->limit)->get();

        return $this->segment($count, $this->overdueHref($this->held('finance.manage', 'finance.view', 'projects.view')), $rows->map(fn (object $r) => $this->row($r,
            trans_choice('desk.when.installments', (int) $r->n, ['count' => (int) $r->n]), true, __('desk.what.overdue', ['amount' => $this->money(['SYP' => $r->syp, 'USD' => $r->usd])]),
            __('desk.do.payment'), route('finance.show', $this->locale() + ['project' => $r->project_id])))->all());
    }

    /** Unpaid instalments due today or in the six days after it. */
    private function week(): array
    {
        $range = [today()->toDateString(), today()->addDays(self::WEEK - 1)->toDateString()];
        $query = $this->installments($this->paymentCities())->whereDate('i.due_on', '>=', $range[0])->whereDate('i.due_on', '<=', $range[1]);
        $count = (clone $query)->count();
        $rows = $count === 0 ? collect() : $query->orderBy('i.due_on')->orderBy('i.id')->limit($this->limit)
            ->get(['i.id', 'p.id as project_id', 'p.city_id', 'p.project_number', 'i.due_on', 'i.amount', 'l.currency']);

        return $this->segment($count, $this->payments(['view' => 'all', 'f' => ['due_on' => ['op' => 'between', 'values' => $range], 'status' => ['op' => 'in', 'values' => ['unpaid']]]]),
            $rows->map(fn (object $r) => $this->row($r, $this->on($r->due_on), false, __('desk.what.installment', ['amount' => $this->money([$r->currency === 'USD' ? 'USD' : 'SYP' => $r->amount])]),
                __('desk.do.payment'), route('finance.show', $this->locale() + ['project' => $r->project_id]), id: (int) $r->id))->all());
    }

    private function visits(string $due, int $count): array
    {
        $rows = $count === 0 ? collect() : $this->visitNotices([$due])->leftJoin('projects as p', fn ($j) => $j->on('p.id', '=', 'n.project_id')->whereNull('p.deleted_at'))
            ->orderBy('n.notice_date')->orderBy('n.id')->limit($this->limit)
            ->get(['n.id', 'n.city_id', 'n.notice_date', 'n.title', 'n.body', 'n.project_number', 'p.id as project_id', 'p.name as project_name']);

        return $this->segment($count, $this->schedule($due, $this->visitCities()), $rows->map(function (object $r) use ($due) {
            $visit = preg_match('/\AVisit (\w+)-/', (string) $r->body, $m) === 1 && in_array($m[1], VisitScheduleService::VISITS, true) ? __('visits.schedule.visits.'.$m[1]) : '';

            return $this->row($r, $this->on($r->notice_date), $due === 'missed', trim(__('desk.what.visit', ['visit' => $visit])), __('desk.do.visit'),
                $r->project_id === null ? route('visits.schedule', $this->locale()) : route('visits.hub', $this->locale() + ['project' => $r->project_id]),
                Str::before((string) $r->title, ' ابن/ة') ?: null, id: (int) $r->id);
        })->all());
    }

    /** Executive files that expired or will within ExecutiveFilesList::EXPIRY_DAYS, for whoever renews them. */
    private function executive(string $status): ?array
    {
        $list = app(ExecutiveFilesList::class);
        $permitted = $list->cities($this->account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cities = array_values(array_intersect($permitted, $this->held('executive_files.manage')));
        if ($cities === []) {
            return null;
        }
        $rows = ($this->executiveFiles ??= $list->all($cities, ''))->where('status', $status);

        return $this->segment($rows->count(), route('executive.index', $this->locale() + ['tab' => $status, 'sort' => 'expiry'] + (count($cities) < count($permitted) ? ['city' => $cities] : [])),
            $rows->sortBy('expiry')->take($this->limit)->map(fn (object $r) => $this->row($r, $this->on($r->expiry), $status === 'expired', __('desk.what.executive'), __('desk.do.executive'),
                route('executive.show', $this->locale() + ['project' => $r->project_id]), $r->beneficiary ?: null, id: (int) $r->id))->values()->all());
    }

    /** Website stories the dashboard sent back with a note; its returns are taken in at most every 5 minutes. They have no list, so every one is here. */
    private function storyReturns(): ?array
    {
        if (($cities = $this->held('applications.manage')) === []) {
            return null;
        }
        Cache::add('story-returns-sync', 1, 300) && app(StoryService::class)->syncReturns();
        $rows = DB::table('website_stories as s')->join('projects as p', 'p.id', '=', 's.project_id')->whereNull('s.deleted_at')->whereNull('p.deleted_at')
            ->where('s.status', 'returned')->whereIn('p.city_id', $cities)->orderBy('s.updated_at')->get(['p.id as project_id', 'p.city_id', 'p.project_number', 'p.name as project_name', 's.updated_at', 's.return_note']);

        return $this->segment($rows->count(), null, $rows->map(fn (object $r) => $this->row($r, $this->on($r->updated_at), false, $r->return_note ?: $r->project_name, __('desk.do.story'), $this->project((int) $r->project_id)))->all());
    }

    /** The account's own open activities whose day has passed; today's are in agendaToday(). The agenda opens by month, so every one is here. @param list<array<string, mixed>> $activities */
    private function lateActivities(array $activities): array
    {
        $rows = array_values(array_filter($activities, fn (array $a) => $a['on_date'] < today()->toDateString()));

        return $this->segment(count($rows), null, array_map(fn (array $a) => $this->row(['project_id' => $a['project_id'], 'city_id' => $a['city_id'], 'project_number' => null], trim($this->on($a['on_date']).' '.$a['starts_at']),
            true, $a['beneficiary'] === null ? $a['project'] : implode(' · ', array_filter([$a['kind'], $a['project']])), __('desk.do.activity'), $this->agendaDay($a['on_date']), $a['beneficiary'] ?? $a['kind'], id: $a['id']), $rows));
    }

    /**
     * The account's own open activities of today, by hour. Without any, the card shows only to whoever has work to do.
     *
     * @param  list<array<string, mixed>>  $activities
     * @return ?array{rows: list<array{id: int, time: ?string, kind: string, who: ?string, city: string}>, href: string}
     */
    private function agendaToday(array $activities, bool $worker): ?array
    {
        $rows = array_values(array_filter($activities, fn (array $a) => $a['on_date'] === today()->toDateString()));

        return $rows === [] && ! $worker ? null : ['href' => $this->agendaDay(today()->toDateString()), 'rows' => array_map(fn (array $a) => ['id' => $a['id'],
            'time' => $a['starts_at'] === null ? null : substr((string) $a['starts_at'], 0, 5), 'kind' => $a['kind'], 'who' => $a['beneficiary'] ?? $a['project'], 'city' => $this->cityName($a['city_id'])], $rows)];
    }

    private function agendaDay(string $date): string
    {
        return route('agenda.index', $this->locale() + ['month' => substr($date, 0, 7), 'day' => $date]);
    }

    private function notices(): ?array
    {
        if ($this->inbox->cities($this->account)->isEmpty() || ($count = $this->inbox->count($this->account)) === 0) {
            return null;
        }
        $ids = array_slice($this->inbox->matchingIds($this->account, []), 0, $this->limit);
        $notices = DB::table('web_notices')->whereIn('id', $ids)->get(['id', 'city_id', 'project_id', 'project_number', 'kind', 'title', 'notice_date'])->keyBy('id');
        $rows = collect($ids)->map(fn (int $id) => $notices[$id])->map(fn (object $n) => $this->row($n, $this->on($n->notice_date), false, __('staff.notifications.kinds.'.$n->kind), __('desk.do.notice'),
            route('notifications.index', $this->locale()), $n->title ?: __('staff.notifications.kinds.'.$n->kind), id: (int) $n->id));

        return $this->segment($count, route('notifications.index', $this->locale()), $rows->all());
    }

    // ---------------------------------------------------------------- counts by city, one question each

    /** @return array<int, int> applications waiting for a decision */
    private function decisionsByCity(): array
    {
        return $this->inState($this->held('lifecycle.manage', 'projects.view'), [LifecycleService::WAITING, LifecycleService::UNDER_REVIEW])
            ->groupBy('p.city_id')->selectRaw('p.city_id, COUNT(*) as n')->pluck('n', 'city_id')->all();
    }

    /** @return array<int, object{projects: int, usd: float, uncounted: int}> */
    private function overdueByCity(): array
    {
        $usd = self::INSTALLMENT_USD;

        return $this->overdueInstallments()->groupBy('p.city_id')
            ->selectRaw("p.city_id, COUNT(DISTINCT p.id) as projects, SUM({$usd}) as usd, SUM(CASE WHEN {$usd} IS NULL THEN 1 ELSE 0 END) as uncounted")->get()->keyBy('city_id')->all();
    }

    /** @return array<int, object{missed: int, week: int}> */
    private function visitsByCity(): array
    {
        return $this->visitNotices(VisitScheduleService::DUE)->groupBy('n.city_id')
            ->selectRaw('n.city_id, SUM(CASE WHEN n.notice_date < ? THEN 1 ELSE 0 END) as missed, SUM(CASE WHEN n.notice_date < ? THEN 0 ELSE 1 END) as week', array_fill(0, 2, today()->toDateString()))
            ->get()->keyBy('city_id')->all();
    }

    // ---------------------------------------------------------------- the rows behind them

    /** Projects whose current state is one of the names, in the cities (one row per project: a project has one current state). */
    private function inState(array $cities, array $states): Builder
    {
        return DB::table('project_state_history as h')->join('projects as p', 'p.id', '=', 'h.project_id')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereNull('p.deleted_at')->whereIn('s.name_en', $states)->whereIn('p.city_id', $cities);
    }

    /** Unpaid instalments (not waived or moved) of loans and projects that are not deleted, as the payment schedule. */
    private function installments(array $cities): Builder
    {
        return DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->whereNull('i.deleted_at')->whereNull('i.adjustment')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->where('i.is_paid', false)->whereIn('p.city_id', $cities);
    }

    private function overdueInstallments(): Builder
    {
        return $this->installments($this->held('finance.manage', 'finance.view', 'projects.view'))->where('i.due_on', '<', today()->toDateString());
    }

    /** @param list<string> $due */
    private function visitNotices(array $due): Builder
    {
        return VisitScheduleService::due(DB::table('web_notices as n')->whereIn('n.city_id', $this->visitCities())->whereIn('n.kind', NoticeService::SHARED)->whereNull('n.account_id'), $due);
    }

    /** @param array<string, array{op: string, values: list<string>}> $filters the projects list with these filters, in the cities */
    private function projectRows(array $filters, array $cities): EloquentBuilder
    {
        $dataset = new ProjectsDataset;

        return $this->apply($dataset->query(), $dataset, $filters)->whereIn($dataset->cityColumn(), $cities);
    }

    private function apply(EloquentBuilder $query, Dataset $dataset, array $filters): EloquentBuilder
    {
        $spec = QuerySpec::fromArray(['filters' => collect($filters)->map(fn (array $f, string $field) => ['field' => $field] + $f)->values()->all()]);

        return $spec->apply($query, $dataset, [], false);
    }

    // ---------------------------------------------------------------- cities and addresses

    /** @return list<int> the cities where the account holds every capability */
    private function held(string ...$capabilities): array
    {
        return $this->access->citiesWithAll($this->account, $capabilities)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    private function visitCities(): array
    {
        return $this->held('applications.view', 'visits.view', 'visits.manage');
    }

    /** @return list<int> the cities of the payment schedule where the account also records payments */
    private function paymentCities(): array
    {
        return $this->held('applications.view', 'finance.view', 'finance.manage');
    }

    private function cityName(int $id): string
    {
        $city = $this->cities[$id] ?? null;

        return $city === null ? '' : (string) (app()->isLocale('en') ? $city->name_en : $city->name_ar);
    }

    private function locale(): array
    {
        return ['locale' => app()->getLocale()];
    }

    /** The cities as a filter of the list, only when they are not all the cities the list shows the account. */
    private function cityFilter(array $cities, string ...$listed): array
    {
        return count($cities) === count($this->held(...$listed)) ? [] : ['city' => ['op' => 'in', 'values' => array_map('strval', $cities)]];
    }

    private function projects(array $filters, array $cities, ?string $sort = null): string
    {
        return route('projects.index', $this->locale() + ['f' => $filters + $this->cityFilter($cities, 'projects.view')] + ($sort === null ? [] : ['sort' => $sort]));
    }

    private function overdueHref(array $cities): string
    {
        return $this->projects(self::OVERDUE, $cities, '-overdue_installments');
    }

    /** @return array<string, array{op: string, values: list<string>}> */
    private function stateFilter(array $names): array
    {
        $this->states ??= DB::table('project_states')->pluck('id', 'name_en')->all();

        return ['state' => ['op' => 'in', 'values' => array_values(array_map(fn (string $name) => (string) ($this->states[$name] ?? 0), $names))]];
    }

    private function payments(array $query): string
    {
        $cities = $this->paymentCities();

        return route('finance.payments', $this->locale() + $query + (count($cities) < count($this->held('applications.view', 'finance.view')) ? ['cities' => $cities] : []));
    }

    private function schedule(string $due, array $cities): string
    {
        return route('visits.schedule', $this->locale() + ['due' => [$due]] + (count($cities) < count($this->held('applications.view', 'visits.view')) ? ['cities' => $cities] : []));
    }

    private function follow(array $query): string
    {
        return route('follow.index', $this->locale() + $query);
    }

    private function project(int $id, string $place = ''): string
    {
        return route('projects.show', $this->locale() + ['project' => $id]).$place;
    }

    // ---------------------------------------------------------------- words

    /** "3 days ago", then months, then years. */
    private function since(?int $days): string
    {
        [$key, $n] = match (true) {
            $days === null => ['', 0],
            $days < 60 => ['follow.board.since_days', $days],
            $days < 730 => ['desk.when.months', (int) round($days / 30)],
            default => ['desk.when.years', intdiv($days, 365)],
        };

        return $key === '' ? '—' : trans_choice($key, $n, ['count' => number_format($n)]);
    }

    /** A date, or "today". */
    private function on(?string $date): string
    {
        $day = substr((string) $date, 0, 10);

        return $day === today()->toDateString() ? __('desk.today') : $day;
    }

    /** @param array<string, float|string|null> $amounts by currency; those of zero are left out */
    private function money(array $amounts): string
    {
        $parts = [];
        foreach ($amounts as $currency => $amount) {
            (float) $amount > 0 && $parts[] = $currency === 'USD' ? $this->usd((float) $amount) : __('desk.what.syp', ['amount' => number_format((float) $amount)]);
        }

        return implode(' + ', $parts);
    }
}
