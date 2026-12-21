<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Lifecycle\ProjectTaskService;
use App\Services\Reports\ReportQuery;
use App\Services\Staff\NotificationInboxService;
use App\Services\Staff\TaskBoardService;
use App\Services\Website\StoryService;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The data of "My desk" (UX F4, X3): what waits on the account, its own saved views and reports as live cards, and the quick actions its
 * capabilities allow. Rules:
 *  - a tile exists only when the account holds its capability in at least one city, and its number counts only the cities that hold it;
 *  - every number is one aggregate query (the task tile adds one small query per city to know which tasks the account may tick);
 *  - the saved items are the account's own (`saved_views.account_id`), never another account's, shared or not; a card counts or ranks
 *    only what the account may read now, because the dataset's own city rule is applied again each time.
 * The tiles link to the page that already lists the same thing, with the equivalent filters where the page reads them from its address.
 */
final class DeskSummary
{
    /** How many saved items the desk shows. */
    public const SAVED_LIMIT = 8;

    /** "Due this week" and "expiring soon" windows, in days counted from today. */
    public const WEEK = 7;

    public const EXPIRY_DAYS = 30;

    /** X6.2: the order in which the home page looks for the kind whose items it lists. */
    public const ORDER = ['story_returns', 'decisions', 'no_loan', 'tasks', 'visits', 'executive', 'installments', 'notices'];

    /** X6.2: the kinds that may take the one alert of the home page, the most pressing first. */
    public const URGENT = ['installments', 'executive'];

    /** X6.2: how many items the home page lists. */
    public const ITEM_LIMIT = 5;

    /** A saved analysis's card: outer rows and values shown. */
    public const ANALYSIS_ROWS = 5;

    public const ANALYSIS_VALUES = 3;

    /** Quick actions on the home page (X6.2: the first ones the account's capabilities allow). */
    public const HOME_ACTIONS = 3;

    public function __construct(
        private AccountAccess $access,
        private TaskBoardService $board,
        private ProjectTaskService $tasks,
        private NotificationInboxService $inbox,
    ) {}

    /** @return list<int> */
    private function ids(WebAccount $account, array $capabilities): array
    {
        return $this->access->citiesWithAll($account, $capabilities)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function locale(): array
    {
        return ['locale' => app()->getLocale()];
    }

    /** @return list<int> ids of the project states with these English names */
    private function stateIds(array $names): array
    {
        return DB::table('project_states')->whereIn('name_en', $names)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Projects whose current state is one of the ids, in the cities (one row per project: a project has one current state). */
    private function inState(array $cities, array $states): Builder
    {
        return DB::table('project_state_history as h')->join('projects as p', 'p.id', '=', 'h.project_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereNull('p.deleted_at')
            ->whereIn('h.project_state_id', $states ?: [0])->whereIn('p.city_id', $cities);
    }

    /**
     * The "waiting on me" tiles in display order. Each is ['key', 'count', 'tone', 'icon', 'href']; a tile whose capability the account
     * lacks is absent (not shown as zero).
     *
     * @return list<array{key: string, count: int, tone: ?string, icon: string, href: ?string}>
     */
    public function tiles(WebAccount $account): array
    {
        $locale = $this->locale();
        $tiles = [];
        $add = function (string $key, int $count, ?string $tone, string $icon, ?string $href) use (&$tiles) {
            $tiles[] = ['key' => $key, 'count' => $count, 'tone' => $count > 0 ? $tone : null, 'icon' => $icon, 'href' => $href];
        };

        // 1. My open tasks: the task board's "My tasks" rule (cities with tasks.view + applications.view, tasks the account is assigned and may tick).
        if ($this->board->cities($account)->isNotEmpty()) {
            $add('tasks', $this->openTasks($account), 'warn', 'task', route('tasks.board', $locale));
        }
        // 2. Unseen notices: the size of the notification box (cities with notifications.view).
        if ($this->inbox->cities($account)->isNotEmpty()) {
            $add('notices', $this->inbox->count($account), 'info', 'bell', route('notifications.index', $locale));
        }
        // 3. Applications waiting for a decision (lifecycle.manage): current state Waiting or Under Review.
        if (($cities = $this->ids($account, ['lifecycle.manage', 'projects.view'])) !== []) {
            $states = $this->stateIds([LifecycleService::WAITING, LifecycleService::UNDER_REVIEW]);
            $add('decisions', $this->inState($cities, $states)->count(), 'warn', 'clipboard',
                route('projects.index', $locale + ['f' => ['state' => ['op' => 'in', 'values' => array_map('strval', $states)]]]));
        }
        // 4. Accepted projects without a loan (finance.view).
        if (($cities = $this->ids($account, ['finance.view', 'projects.view'])) !== []) {
            $states = $this->stateIds([LifecycleService::ACCEPTED]);
            $count = $this->inState($cities, $states)->whereNotExists(fn (Builder $l) => $l->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at'))->count();
            $add('no_loan', $count, 'warn', 'wallet',
                route('projects.index', $locale + ['f' => ['state' => ['op' => 'in', 'values' => array_map('strval', $states)], 'loan_amount' => ['op' => 'empty', 'values' => []]]]));
        }
        // 5. Instalments overdue or due within the week (applications.view + finance.view, as the payment schedule).
        if (($cities = $this->ids($account, ['applications.view', 'finance.view'])) !== []) {
            $until = now()->addDays(self::WEEK)->toDateString();
            $count = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
                ->whereNull('i.deleted_at')->whereNull('i.adjustment')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)
                ->where('i.is_paid', false)->where('i.due_on', '<', $until)->count();
            $add('installments', $count, 'danger', 'calendar', route('finance.payments', $locale + ['f' => [
                'due_on' => ['op' => 'lt', 'values' => [$until]], 'status' => ['op' => 'in', 'values' => ['overdue', 'unpaid']]]]));
        }
        // 6. Visits due (visits.manage): unseen shared visit notices dated within the week, overdue ones included.
        if (($cities = $this->ids($account, ['applications.view', 'visits.view', 'visits.manage'])) !== []) {
            $count = DB::table('web_notices as n')->whereIn('n.city_id', $cities)->where('n.kind', 'visit')->whereNull('n.account_id')->where('n.seen', false)
                ->where('n.notice_date', '<', now()->addDays(self::WEEK)->toDateString())->count();
            $add('visits', $count, 'warn', 'map', route('visits.schedule', $locale));
        }
        // 7. Executive files expiring within 30 days or already expired (executive_files.view).
        if (($cities = $this->ids($account, ['applications.view', 'executive_files.view'])) !== []) {
            $add('executive', $this->expiringFiles($cities), 'danger', 'file', $this->executiveHref($account));
        }

        // 8. Website stories the dashboard returned with a note (applications.manage). The dashboard's returns are taken in at most every 5 minutes.
        if (($cities = $this->ids($account, ['applications.manage'])) !== []) {
            Cache::add('story-returns-sync', 1, 300) && app(StoryService::class)->syncReturns();
            $count = DB::table('website_stories as s')->join('projects as p', 'p.id', '=', 's.project_id')->whereNull('s.deleted_at')->whereNull('p.deleted_at')
                ->where('s.status', 'returned')->whereIn('p.city_id', $cities)->count();
            $add('story_returns', $count, 'warn', 'file', null);
        }

        return $tiles;
    }

    /**
     * X6.2: what waits on the account, arranged for the home page. `alert` is the first urgent kind with something in it, with the date of
     * its most pressing item; `featured` is the first other kind that can list its items; `others` are the remaining kinds with a number
     * above zero; `zero` are the kinds the account holds that have nothing now. Numbers and city rules are those of `tiles()`.
     *
     * @return array{alert: ?array<string, mixed>, featured: ?array<string, mixed>, others: list<array<string, mixed>>, zero: list<string>}
     */
    public function board(WebAccount $account): array
    {
        $tiles = collect($this->tiles($account))->keyBy('key');
        $alert = null;
        foreach (self::URGENT as $key) {
            $tile = $tiles->get($key);
            if ($tile !== null && $tile['count'] > 0) {
                $first = $this->items($account, $key, 1)[0] ?? null;
                $alert = $tile + ['first' => $first];
                break;
            }
        }

        $featured = null;
        $others = [];
        $zero = [];
        foreach (self::ORDER as $key) {
            $tile = $tiles->get($key);
            if ($tile === null || ($alert !== null && $alert['key'] === $key)) {
                continue;
            }
            if ($tile['count'] === 0) {
                $zero[] = $key;
            } elseif ($featured === null && ($items = $this->items($account, $key, self::ITEM_LIMIT)) !== []) {
                $featured = $tile + ['items' => $items];
            } else {
                $others[] = $tile;
            }
        }

        return ['alert' => $alert, 'featured' => $featured, 'others' => $others, 'zero' => $zero];
    }

    /**
     * The first items behind a tile, the most pressing first, under the tile's own city rule. Tasks and notices have no list here: they
     * open their own pages. An item is ['id', 'code', 'number', 'title', 'date', 'amount', 'currency', 'href'].
     *
     * @return list<array<string, mixed>>
     */
    public function items(WebAccount $account, string $key, int $limit): array
    {
        $locale = $this->locale();
        $show = fn (string $route, object $row) => route($route, $locale + ['project' => $row->project_id]);

        if ($key === 'decisions' || $key === 'no_loan') {
            $cities = $this->ids($account, $key === 'decisions' ? ['lifecycle.manage', 'projects.view'] : ['finance.view', 'projects.view']);
            if ($cities === []) {
                return [];
            }
            $query = $this->inState($cities, $this->stateIds($key === 'decisions' ? [LifecycleService::WAITING, LifecycleService::UNDER_REVIEW] : [LifecycleService::ACCEPTED]));
            if ($key === 'no_loan') {
                $query->whereNotExists(fn (Builder $l) => $l->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at'));
            }
            $finance = $key === 'no_loan' ? $this->ids($account, ['applications.view', 'finance.view']) : [];

            return $this->itemRows($query, ['p.request_date as on_date'], 'p.request_date', $limit,
                fn (object $row) => in_array((int) $row->city_id, $finance, true) ? $show('finance.show', $row) : $show('projects.show', $row));
        }
        if ($key === 'installments') {
            if (($cities = $this->ids($account, ['applications.view', 'finance.view'])) === []) {
                return [];
            }
            $query = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
                ->whereNull('i.deleted_at')->whereNull('i.adjustment')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)
                ->where('i.is_paid', false)->where('i.due_on', '<', now()->addDays(self::WEEK)->toDateString());

            return $this->itemRows($query, ['i.id as item_id', 'i.due_on as on_date', 'i.amount', 'l.currency'], 'i.due_on', $limit, fn (object $row) => $show('finance.show', $row));
        }
        if ($key === 'story_returns') {
            if (($cities = $this->ids($account, ['applications.manage'])) === []) {
                return [];
            }
            $query = DB::table('projects as p')->join('website_stories as s', 's.project_id', '=', 'p.id')->whereNull('s.deleted_at')->whereNull('p.deleted_at')
                ->where('s.status', 'returned')->whereIn('p.city_id', $cities);

            return $this->itemRows($query, ['s.id as item_id', 's.updated_at as on_date', 's.return_note as caption'], 's.updated_at', $limit, fn (object $row) => $show('projects.show', $row));
        }
        if ($key === 'visits') {
            if (($cities = $this->ids($account, ['applications.view', 'visits.view', 'visits.manage'])) === []) {
                return [];
            }
            $query = DB::table('web_notices as n')->join('projects as p', 'p.id', '=', 'n.project_id')->whereNull('p.deleted_at')
                ->whereIn('n.city_id', $cities)->where('n.kind', 'visit')->whereNull('n.account_id')->where('n.seen', false)
                ->where('n.notice_date', '<', now()->addDays(self::WEEK)->toDateString());

            return $this->itemRows($query, ['n.id as item_id', 'n.notice_date as on_date', 'n.title as caption'], 'n.notice_date', $limit, fn (object $row) => $show('visits.hub', $row));
        }
        if ($key === 'executive') {
            if (($cities = $this->ids($account, ['applications.view', 'executive_files.view'])) === []) {
                return [];
            }
            $query = $this->expiring($cities);
            $items = $this->itemRows($query, ['f.id as item_id', 'f.current_on', 'f.months'], DB::raw($this->expiryExpression()), $limit, fn (object $row) => $show('projects.show', $row));

            return array_map(fn (array $item) => ['date' => Carbon::parse($item['row']->current_on)->addMonthsNoOverflow((int) $item['row']->months)->toDateString()] + $item, $items);
        }

        return [];
    }

    /**
     * Rows of a query joined to `projects as p`, as home page items. The beneficiary's name (as on the task board: the beneficiary before
     * a partner) comes from one more query for the listed projects only.
     *
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function itemRows(Builder $query, array $columns, mixed $order, int $limit, \Closure $href): array
    {
        $rows = $query->join('cities as c', 'c.id', '=', 'p.city_id')->orderBy($order)->orderBy('p.id')->limit($limit)
            ->get(array_merge(['p.id as project_id', 'p.city_id', 'p.project_number', 'p.name as project_name', 'c.code'], $columns));
        $people = DB::table('project_applicants as a')->join('people as e', 'e.id', '=', 'a.person_id')->whereNull('a.deleted_at')->whereNull('e.deleted_at')
            ->whereIn('a.project_id', $rows->pluck('project_id')->all())->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 WHEN a.role = 'شريك' THEN 1 ELSE 2 END")->orderBy('a.id')
            ->get(['a.project_id', 'e.first_name', 'e.last_name'])->groupBy('project_id');

        return $rows->map(function (object $row) use ($people, $href) {
            $owner = $people->get($row->project_id)?->first();
            $name = $owner === null ? '' : trim($owner->first_name.' '.$owner->last_name);

            return ['id' => (int) ($row->item_id ?? $row->project_id), 'code' => $row->code, 'number' => $row->project_number,
                'title' => implode(' · ', array_filter([$name, (string) $row->project_name, (string) ($row->caption ?? '')], fn ($part) => $part !== '')),
                'date' => isset($row->on_date) ? substr((string) $row->on_date, 0, 10) : null,
                'amount' => isset($row->amount) ? (float) $row->amount : null, 'currency' => $row->currency ?? null,
                'href' => $href($row), 'row' => $row];
        })->all();
    }

    /** Open task cells the account is responsible for: the same rule as `TaskBoardService::mine`. */
    private function openTasks(WebAccount $account): int
    {
        $cities = $this->board->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $assigned = DB::table('account_city_tasks')->where('account_id', $account->id)->whereIn('city_id', $cities)->whereNull('revoked_at')->get(['city_id', 'task_definition_id'])->groupBy('city_id');
        $perCity = [];
        foreach ($assigned as $city => $list) {
            $defs = collect($list->pluck('task_definition_id')->map(fn ($id) => (int) $id)->all())->intersect($this->tasks->tickable($account, (int) $city))->values()->all();
            if ($defs !== []) {
                $perCity[(int) $city] = $defs;
            }
        }
        if ($perCity === []) {
            return 0;
        }
        $funded = $this->stateIds(TaskBoardService::FUNDED_STATES);

        return DB::table('project_tasks as t')->join('task_definitions as d', 'd.id', '=', 't.task_definition_id')->join('projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('p.deleted_at')->whereNull('t.deleted_at')->where('t.state', 0)->where('d.state', 1)
            ->where(function (Builder $any) use ($perCity) {
                foreach ($perCity as $city => $defs) {
                    $any->orWhere(fn (Builder $one) => $one->where('p.city_id', $city)->whereIn('t.task_definition_id', $defs));
                }
            })
            ->whereExists(fn (Builder $s) => $s->selectRaw('1')->from('project_state_history as h')->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')
                ->where(fn ($w) => $w->where('d.type', 'a')->orWhereIn('h.project_state_id', $funded ?: [0])))
            ->count();
    }

    /** Executive files whose expiry date (current date plus months) falls before today plus the window. */
    private function expiringFiles(array $cities): int
    {
        return $this->expiring($cities)->count();
    }

    private function expiryExpression(): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "date(f.current_on, '+' || f.months || ' months')" : 'DATE_ADD(f.current_on, INTERVAL f.months MONTH)';
    }

    private function expiring(array $cities): Builder
    {
        return DB::table('executive_files as f')->join('projects as p', 'p.id', '=', 'f.project_id')->whereNull('f.deleted_at')->whereNull('p.deleted_at')
            ->whereIn('f.city_id', $cities)->whereNotNull('f.current_on')->whereNotNull('f.months')
            ->whereRaw($this->expiryExpression().' < ?', [now()->addDays(self::EXPIRY_DAYS)->toDateString()]);
    }

    /** The expiry notices of the notification box where the account reads it, else the projects list (there is no list of executive files). */
    private function executiveHref(WebAccount $account): string
    {
        return $this->inbox->cities($account)->isNotEmpty()
            ? route('notifications.index', $this->locale() + ['kind' => 'executive_file'])
            : route('projects.index', $this->locale());
    }

    /**
     * The quick actions the account's capabilities allow: ['route', 'icon', 'key'].
     *
     * @return list<array{key: string, icon: string, href: string}>
     */
    public function quickActions(WebAccount $account): array
    {
        $locale = $this->locale();
        $holds = fn (string $capability) => $this->access->cities($account, $capability)->isNotEmpty();
        $out = [];
        app(ApplicationService::class)->cities($account) !== [] && $out[] = ['key' => 'new_application', 'icon' => 'plus', 'href' => route('applications.create', $locale)];
        $holds('visits.manage') && $out[] = ['key' => 'record_visit', 'icon' => 'map', 'href' => route('visits.schedule', $locale)];
        $holds('people.manage') && $out[] = ['key' => 'national_check', 'icon' => 'id', 'href' => route('people.national', $locale)];
        $holds('finance.view') && $out[] = ['key' => 'payments', 'icon' => 'coins', 'href' => route('finance.payments', $locale)];
        $holds('people.manage') && $out[] = ['key' => 'add_person', 'icon' => 'user', 'href' => route('people.create', $locale)];
        $holds('tasks.view') && $out[] = ['key' => 'task_board', 'icon' => 'task', 'href' => route('tasks.board', $locale)];
        $holds('notifications.send') && $out[] = ['key' => 'send_message', 'icon' => 'mail', 'href' => route('notifications.create', $locale)];
        DatasetRegistry::readableBy($account) !== [] && $out[] = ['key' => 'reports', 'icon' => 'chart', 'href' => route('reports.documents', $locale)];

        return $out;
    }

    // ------------------------------------------------------------------ saved views and reports

    /**
     * The account's own saved items, default ones first: the first SAVED_LIMIT, then those the account added to its desk itself
     * (`added` in the layout; no pin column: owner schema decision).
     *
     * @return Collection<int, SavedView>
     */
    public function savedItems(WebAccount $account): Collection
    {
        $all = SavedView::query()->where('account_id', $account->id)->orderByDesc('is_default')->orderBy('kind')->orderBy('name')->orderBy('id')->get();
        if ($all->count() <= self::SAVED_LIMIT) {
            return $all->values();
        }
        // The layout is only needed past the limit: what the account added itself shows too.
        $layout = json_decode((string) DB::table('desk_layouts')->where('account_id', $account->id)->value('layout'), true);
        $added = [];
        foreach (is_array($layout) ? $layout : [] as $item) {
            if (($item['added'] ?? false) === true && str_starts_with((string) ($item['key'] ?? ''), 'saved:')) {
                $added[] = (int) substr($item['key'], 6);
            }
        }

        return $all->take(self::SAVED_LIMIT)->merge($all->slice(self::SAVED_LIMIT)->whereIn('id', $added))->values();
    }

    public function savedTotal(WebAccount $account): int
    {
        return SavedView::query()->where('account_id', $account->id)->count();
    }

    /**
     * One live card per saved item. Each is ['id', 'kind', 'name', 'default', 'href', 'count' (view), 'rows' (report: label, value, share 0-100), 'unit',
     * 'tables' (saved analysis: analysisTables())]; what cannot be worked out now (no access, a field that no longer exists) is null.
     *
     * @param  list<int>|null  $only  work out these items only
     * @return list<array<string, mixed>>
     */
    public function savedCards(WebAccount $account, ?array $only = null): array
    {
        return $this->savedItems($account)->when($only !== null, fn ($items) => $items->whereIn('id', $only)->values())->map(function (SavedView $item) use ($account) {
            $card = ['id' => $item->id, 'kind' => $item->kind, 'name' => $item->name, 'default' => (bool) $item->is_default, 'dataset' => $item->dataset,
                'href' => $this->itemHref($item), 'count' => null, 'rows' => null, 'currency' => null,
                'analysis' => $item->kind === 'report' && is_array($item->spec['analyze'] ?? null), 'tables' => null];
            $dataset = DatasetRegistry::find($item->dataset);
            if ($dataset === null) {
                return $card; // the search and statistics pages keep their own view format: they open, they are not counted here
            }
            try {
                if ($card['analysis']) {
                    $card['tables'] = $this->analysisTables($account, $dataset, $item);
                } elseif ($item->kind === 'report') {
                    $this->reportRows($account, $dataset, $item, $card);
                } else {
                    $card['count'] = $this->viewCount($account, $dataset, $item);
                }
            } catch (InvalidQuerySpec) {
                // A stored item that no longer fits its dataset still opens; the page tells what was dropped.
            }

            return $card;
        })->all();
    }

    private function viewCount(WebAccount $account, Dataset $dataset, SavedView $item): ?int
    {
        $cities = $this->ids($account, $dataset->viewCapabilities());
        if ($cities === []) {
            return null;
        }
        $spec = QuerySpec::fromArray(['filters' => is_array($item->spec['filters'] ?? null) ? $item->spec['filters'] : []])->validate($dataset);
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities);
        $spec->apply($query, $dataset, [], false);

        return $query->count();
    }

    /**
     * The small table of a saved analysis («تحليل»): per currency, the five first outer rows in the analysis's own order (else the
     * largest by its first value) and the total of every row, for the first ANALYSIS_VALUES values. The numbers are ReportQuery::table()'s
     * over the cities the account may read now; nothing is added up here.
     *
     * @return list<array{currency: ?string, heads: list<string>, rows: list<array{label: string, values: list<string>}>, total: list<string>}>
     */
    private function analysisTables(WebAccount $account, Dataset $dataset, SavedView $item): array
    {
        $extra = $item->spec['analyze'];
        $table = app(ReportQuery::class)->table($account, $dataset, ReportSpec::fromArray($item->spec))
            ->sorted(is_string($extra['sort'] ?? null) && $extra['sort'] !== '' ? $extra['sort'] : null,
                is_string($extra['dir'] ?? null) ? $extra['dir'] : 'desc', self::ANALYSIS_ROWS);
        $format = function (array $pair): string {
            $n = $pair['pct'] ?? $pair['value'];

            return $n === null ? '—' : number_format($n, fmod(round($n, 2), 1.0) === 0.0 ? 0 : 2).($pair['pct'] === null ? '' : '%');
        };
        $out = [];
        foreach (array_keys($table->slices) as $slice) {
            $pivot = $table->pivot($slice);
            $measures = array_slice($pivot['measures'], 0, self::ANALYSIS_VALUES);
            $values = fn (array $cells) => array_map(fn (array $m) => $format($cells[$m['key']]), $measures);
            $rows = array_values(array_filter($pivot['rows'], fn (array $row) => $row['level'] === 1));
            $out[] = ['currency' => $pivot['currency'], 'heads' => array_column($measures, 'label'),
                'rows' => array_map(fn (array $row) => ['label' => (string) $row['label'], 'values' => $values($row['total'])], $rows),
                'total' => $values($pivot['grand'])];
        }

        return $out;
    }

    /** Fills the top five rows of the report, by size, with their share of the largest. */
    private function reportRows(WebAccount $account, Dataset $dataset, SavedView $item, array &$card): void
    {
        $spec = ReportSpec::fromArray(is_array($item->spec) ? $item->spec : []);
        $result = app(ReportQuery::class)->run($account, $dataset, $spec);
        if ($result->isEmpty()) {
            $card['rows'] = [];

            return;
        }
        $pivot = $result->pivot(0);
        $rows = collect($pivot['rows'])->filter(fn ($row) => $row['total'] !== null)->sortByDesc('total')->take(5)->values();
        $max = (float) ($rows->max('total') ?: 0);
        $card['currency'] = $pivot['currency'];
        $card['unit'] = $result->measureLabel();
        $card['rows'] = $rows->map(fn ($row) => ['label' => (string) $row['label'], 'value' => (float) $row['total'], 'share' => $max > 0 ? (int) round($row['total'] / $max * 100) : 0])->all();
    }

    /** The page that opens the item, with its filters in the address when they can travel there (ids, codes, numbers and dates only). */
    private function itemHref(SavedView $item): string
    {
        $locale = $this->locale();
        $dataset = DatasetRegistry::find($item->dataset);
        if ($dataset === null) {
            return route('explore.index', $locale);
        }
        $spec = is_array($item->spec) ? $item->spec : [];
        if ($item->kind === 'report' && is_array($spec['analyze'] ?? null)) {
            return route('analyze', $locale + ['view' => $item->id]); // the workbench reads the view by its id
        }
        $filters = [];
        foreach (is_array($spec['filters'] ?? null) ? $spec['filters'] : [] as $filter) {
            $field = is_array($filter) && is_string($filter['field'] ?? null) ? $dataset->field($filter['field']) : null;
            if ($field === null || $field->type === 'text' || $field->sensitive) {
                $filters = null; // a name or national number never goes in an address: the page opens without this item's filters
                break;
            }
            $filters[$filter['field']] = ['op' => (string) ($filter['op'] ?? ''), 'values' => array_map('strval', array_values((array) ($filter['values'] ?? [])))];
        }
        $filters ??= [];

        if ($item->kind === 'report') {
            $rows = $spec['rows'] ?? null;
            $columns = $spec['columns'] ?? null;
            $measure = $spec['measure'] ?? null;
            // X6.4: a summary opens the quick summary under Reports (as a chart when it was saved as one); a list saved with this
            // kind on the data page opens there.
            $shown = $spec['explore_view'] ?? 'pivot';
            $query = $locale + ['ds' => $item->dataset, 'v' => $shown === 'chart' ? 'chart' : '', 'rows' => is_array($rows) ? (string) ($rows['field'] ?? '') : (string) $rows, 'rg' => is_array($rows) ? (string) ($rows['grain'] ?? '') : '',
                'pc' => is_array($columns) ? (string) ($columns['field'] ?? '') : (string) $columns, 'cg' => is_array($columns) ? (string) ($columns['grain'] ?? '') : '',
                'm' => is_array($measure) ? (string) ($measure['type'] ?? 'count') : (string) ($measure ?: 'count'), 'mf' => is_array($measure) ? (string) ($measure['field'] ?? '') : ''];

            return route($shown === 'list' ? 'explore.index' : 'analyze', array_filter($query, fn ($v) => $v !== '') + ($filters === [] ? [] : ['f' => $filters]));
        }

        $query = $locale;
        foreach ($filters as $key => $filter) {
            $param = $dataset->listParams()[$key] ?? null;
            if ($param !== null && $filter['op'] === 'in' && $filter['values'] !== []) {
                $query[$param[0]] = $param[1] ? $filter['values'] : $filter['values'][0];
                unset($filters[$key]);
            }
        }
        $filters === [] || $query['f'] = $filters;

        return route((string) $dataset->listRoute(), $query);
    }
}
