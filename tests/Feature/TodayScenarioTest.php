<?php

namespace Tests\Feature;

use App\Livewire\ExecutiveFilesList;
use App\Livewire\ExplorePage;
use App\Livewire\FollowBoardPage;
use App\Livewire\MyDesk;
use App\Livewire\NotificationList;
use App\Livewire\PaymentSchedule;
use App\Livewire\PivotWorkbench;
use App\Livewire\VisitSchedule;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use App\Services\Desk\Today;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\MySteps;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.1.4 "Today": every role sees its own figures and work, paid and late money is for who records it, every number opens a list with the
 * same count in the same cities, and what an account pinned stays as it was stored.
 */
class TodayScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['administrator', 'financial', 'monitoring', 'data-entry', 'legal', 'logistics', 'media', 'communication', 'guest', 'national_viewer'];

    /** @var list<int> */
    private array $cities;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->cities = DB::table('cities')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->work();
    }

    /** Something of every kind in every city, more of it in the first one. */
    private function work(): void
    {
        $state = fn (string $name) => (int) DB::table('project_states')->where('name_en', $name)->value('id');
        $year = (int) now()->year;
        foreach ($this->cities as $n => $city) {
            $projects = DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->get(['id', 'project_number']);
            $set = fn (int $at, string $name) => DB::table('project_state_history')->where('project_id', $projects[$at]->id)->where('is_current', true)
                ->update(['project_state_id' => $state($name), 'changed_on' => now()->subDays(30)->toDateString()]);
            foreach (['Waiting', 'Under Review', 'Under Review', 'Accepted', 'Financed', 'Finished', 'Canceled', 'Closed'] as $at => $name) {
                $set($at, $name);
            }
            DB::table('loans')->whereIn('project_id', $projects->take(8)->pluck('id'))->update(['deleted_at' => now()]);
            // Four funded projects of this year and last year: in dollars, in SYP with a rate, and one in SYP without a rate.
            foreach ([[4, 'USD', null, 1000, $year], [5, 'SYP', 10000, 50000000, $year], [6, 'SYP', null, 9000000, $year], [7, 'USD', null, 700, $year - 1]] as [$at, $currency, $rate, $amount, $in]) {
                $loan = DB::table('loans')->insertGetId(['city_id' => $city, 'project_id' => $projects[$at]->id, 'currency' => $currency, 'exchange_rate' => $rate, 'amount' => $amount,
                    'returned_amount' => $amount, 'installment_amount' => 100, 'taken_on' => $in.'-01-01', 'created_at' => now(), 'updated_at' => now()]);
                // Two late instalments, one due today and one due after the week.
                foreach ($at === 7 ? [] : [-40, -10, 0, Today::WEEK] as $i => $days) {
                    $i === 0 && $n > 0 && $at === 4 ? null : DB::table('loan_installments')->insert(['city_id' => $city, 'loan_id' => $loan, 'amount' => 100, 'due_on' => now()->addDays($days)->toDateString(),
                        'is_paid' => false, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $notice = fn (int $days, array $more = []) => DB::table('web_notices')->insert($more + ['city_id' => $city, 'account_id' => null, 'project_id' => $projects[4]->id, 'project_number' => $projects[4]->project_number,
                'kind' => 'visit', 'notice_date' => now()->addDays($days)->toDateString(), 'title' => 'بطرس تجريبي ابن/ة إلياس', 'body' => 'Visit M1-O', 'seen' => false, 'retired_by_kobo' => false, 'created_at' => now()]);
            array_map($notice, $n === 0 ? [-20, -1, 0, 6] : [-1, 6]);
            // None of these count: after the week, already hidden, a clearance.
            $notice(Today::WEEK);
            $notice(-5, ['seen' => true]);
            $notice(-5, ['kind' => 'clearance', 'body' => 'Clearance']);
            foreach ([[4, 30], [5, 12]] as [$at, $ago]) {
                DB::table('executive_files')->insert(['city_id' => $city, 'project_id' => $projects[$at]->id, 'current_on' => now()->subMonthsNoOverflow($ago)->addDay()->toDateString(), 'months' => 12,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function account(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function onlyCity(WebAccount $account, int $city, ?string $capability = null): WebAccount
    {
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $city)->when($capability, fn ($q) => $q->where('capability', $capability))->update(['revoked_at' => now()]);
        $account = $account->fresh();
        $this->actingAs($account);
        request()->attributes->replace([]);

        return $account;
    }

    private function today(WebAccount $account): array
    {
        return app(Today::class)->build($account);
    }

    /** @return array<string, array<string, mixed>> */
    private function keyed(array $list): array
    {
        return array_column($list, null, 'key');
    }

    /** How many rows the linked page itself lists for the signed-in account. */
    private function listed(string $href): int
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $path = preg_replace('~^/ar/~', '', (string) parse_url($href, PHP_URL_PATH));
        $page = fn (string $class, array $more = []) => Livewire::withQueryParams($query + $more)->test($class)->assertOk();
        $count = match ($path) {
            'projects' => $page(ExplorePage::class, ['ds' => 'projects'])->viewData('rowsPage')->total(),
            'explore' => $page(ExplorePage::class)->viewData('rowsPage')->total(),
            'payments' => $page(PaymentSchedule::class)->viewData('rows')->total(),
            'visits/schedule' => $page(VisitSchedule::class)->viewData('rows')->total(),
            'executive-files' => $page(ExecutiveFilesList::class)->viewData('rows')->total(),
            'notifications' => $page(NotificationList::class)->viewData('rows')->total(),
            'follow' => (function () use ($page, $query) {
                $board = $page(FollowBoardPage::class);

                return isset($query['step']) ? $board->viewData('exportCount') : (isset($query['phase']) ? $board->viewData('phases')[$query['phase']] : $board->viewData('tabs')[$query['tab']]['count']);
            })(),
        };
        Livewire::withQueryParams([]);

        return (int) $count;
    }

    private static function number(string $text): int
    {
        preg_match('/[\d,]+/', $text, $m);

        return (int) str_replace(',', '', $m[0] ?? '0');
    }

    public function test_each_role_sees_its_own_work_and_figures(): void
    {
        $further = ['no_loan', 'executive_expired', 'executive_soon'];
        $segments = [
            'administrator' => ['decisions', 'stuck', 'overdue', 'missed', ...$further],
            // Executive files are renewed by the legal role, not by finance (owner decision of 21 Nov 2026).
            'financial' => ['steps', 'overdue', 'week', 'no_loan'], 'legal' => ['steps', 'executive_expired', 'executive_soon'],
            'monitoring' => ['steps', 'visits', 'missed'],
            'data-entry' => ['steps', 'study', 'visits', 'missed'],
            'guest' => [], 'national_viewer' => [],
        ];
        $figures = ['administrator' => ['funded', 'lent', 'overdue', 'reached'], 'financial' => ['overdue', 'lent'], 'monitoring' => ['funded', 'visited']];
        foreach (self::ROLES as $role) {
            $today = $this->today($this->account($role));
            $keys = array_column($today['segments'], 'key');
            isset($segments[$role]) ? $this->assertSame($segments[$role], array_values(array_diff($keys, ['notices'])), $role) : $this->assertContains($keys, [[], ['steps']], $role);
            $this->assertSame($figures[$role] ?? ['funded', 'reached'], array_column($today['figures'], 'key'), $role);
            $this->assertSame($role === 'administrator', $today['manager'], $role);
            $this->assertSame($role === 'administrator', $today['attention'] !== null, $role);

            $page = $this->get('/ar')->assertOk()->assertSee(__($role === 'administrator' ? 'desk.title_manager' : 'desk.title'));
            $keys === [] ? $page->assertDontSee('data-todo', false) : $page->assertSee('data-todo', false);
            $today['flow'] === null ? $page->assertDontSee('data-phase=', false) : $page->assertSee('data-phase="study"', false);
        }
        $this->assertNotNull($this->today($this->account('national_viewer'))['flow']);
        $this->assertNull($this->today($this->account('guest'))['flow']);
    }

    /** `finance.view` is also held by the legal role and the general viewer: it is not enough. */
    public function test_paid_and_late_money_is_only_for_who_records_payments(): void
    {
        foreach (array_diff(self::ROLES, ['administrator', 'financial']) as $role) {
            $today = $this->today($this->account($role));
            $this->assertSame([], array_intersect(['overdue', 'lent'], array_column($today['figures'], 'key')), $role);
            $this->assertSame([], array_intersect(['overdue', 'week', 'no_loan'], array_column($today['segments'], 'key')), $role);
            $html = $this->get('/ar')->assertOk()->getContent();
            foreach (['data-figure="overdue"', 'data-figure="lent"', 'data-segment="overdue"', 'data-segment="week"', 'data-cell="overdue"', __('desk.do.payment'), 'overdue_installments', '/payments?'] as $mark) {
                $this->assertStringNotContainsString($mark, $html, "$role: $mark");
            }
        }
        // Held in one city only: the late money of the others is not counted.
        $financial = $this->account('financial');
        $all = $this->keyed($this->today($financial)['segments']);
        $one = $this->keyed($this->today($this->onlyCity($financial, $this->cities[1], 'finance.manage'))['segments']);
        $this->assertGreaterThan($one['overdue']['count'], $all['overdue']['count']);
        $this->assertSame($one['overdue']['count'], $this->listed($one['overdue']['href']));
        $this->assertSame($one['week']['count'], $this->listed($one['week']['href']));
    }

    public function test_every_number_opens_a_list_with_the_same_count(): void
    {
        foreach (['administrator', 'financial', 'monitoring', 'data-entry', 'legal', 'national_viewer', 'guest'] as $role) {
            $today = $this->today($this->account($role));
            foreach ($today['segments'] as $s) {
                $s['href'] === null || $this->assertSame($s['count'], $this->listed($s['href']), "$role: {$s['key']}");
                $this->assertCount($s['href'] === null ? $s['count'] : min($s['count'], $today['manager'] ? Today::MANAGER_ROWS : Today::ROWS), $s['rows'], "$role: {$s['key']}");
            }
            foreach ($today['figures'] as $f) {
                if ($f['key'] === 'lent') {
                    parse_str((string) parse_url($f['href'], PHP_URL_QUERY), $query);
                    Livewire::withQueryParams($query)->test(PivotWorkbench::class)->assertSee(number_format(self::number($f['value'])));
                    Livewire::withQueryParams([]);
                } elseif ($f['key'] === 'reached') {
                    parse_str((string) parse_url($f['href'], PHP_URL_QUERY), $query);
                    $reach = Livewire::withQueryParams($query + ['ds' => 'projects'])->test(ExplorePage::class)->viewData('reach');
                    Livewire::withQueryParams([]);
                    $this->assertSame([self::number($f['value']), self::number($f['note']['text'])], [$reach['reached'], $reach['projects']], $role);
                } else {
                    $this->assertSame(self::number($f['value']), $this->listed($f['href']), "$role: {$f['key']}");
                    $f['key'] === 'overdue' || $this->assertSame(self::number($f['note']['text']), $this->listed($f['note']['href']), "$role: {$f['key']}, the year before");
                }
            }
        }

        $today = $this->today($this->account('administrator'));
        foreach ($today['attention']['rows'] as $row) {
            foreach ($row['cells'] as $key => $cell) {
                $this->assertSame($cell['count'], $this->listed($cell['href']), "{$row['city']}: $key");
            }
        }
        foreach (['decisions', 'overdue', 'missed'] as $key) {
            $this->assertSame($this->keyed($today['segments'])[$key]['count'], array_sum(array_map(fn ($r) => $r['cells'][$key]['count'], $today['attention']['rows'])), $key);
        }
        $steps = 0;
        foreach ($today['flow'] as $phase => $f) {
            $this->assertSame($f['count'], $this->listed($f['href']), $phase);
            $this->assertLessThanOrEqual(3, count($f['steps']));
            foreach ($f['steps'] as $step) {
                $this->assertSame($step['count'], $this->listed($step['href']), $step['name']);
                $steps++;
            }
        }
        $this->assertGreaterThan(0, $steps);
    }

    public function test_changed_states_of_the_last_days_open_the_list_with_the_same_count(): void
    {
        foreach (['administrator', 'data-entry', 'guest'] as $role) {
            $account = $this->account($role);
            $before = $this->today($account)['changes'];
            $row = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.is_current', true)
                ->where('s.name_en', '<>', 'Waiting')->where('h.changed_on', '<', now()->subDays(20)->toDateString())->orderBy('h.id')->value('h.id');
            DB::table('project_state_history')->where('id', $row)->update(['changed_on' => now()->toDateString()]);
            $after = $this->today($account)['changes'];
            $this->assertSame(($before['count'] ?? 0) + 1, $after['count'], $role);
            $this->assertSame($after['count'], $this->listed($after['href']), $role);
            $this->actingAs($account)->get(route('home', ['locale' => 'ar']))->assertOk()->assertSee('data-changes="'.$after['count'].'"', false);
        }
    }

    /** Each year of the chart opens the list with the same projects; it holds no money, so every reader of projects has it. */
    public function test_the_chart_of_funded_projects_opens_the_list_of_each_year(): void
    {
        foreach (['administrator', 'data-entry', 'guest'] as $role) {
            $today = $this->today($this->account($role));
            $year = (int) now()->year;
            $this->assertSame(range($year - 5, $year), array_column($today['chart'], 'year'), $role);
            $this->assertGreaterThan(0, end($today['chart'])['count']);
            foreach ($today['chart'] as $bar) {
                $this->assertSame($bar['count'], $this->listed($bar['href']), "$role: {$bar['year']}");
            }
            $this->get('/ar')->assertOk()->assertSee('data-year="'.$year.'"', false);
        }
        DB::table('loans')->update(['deleted_at' => now()]);
        $this->assertNull($this->today($this->account('data-entry'))['chart']);
    }

    public function test_late_work_stands_on_top_and_the_button_names_the_work(): void
    {
        $account = $this->account('data-entry');
        DB::table('projects')->whereIn('city_id', $this->cities)->update(['responsible_account_id' => $account->id]);
        $segments = $this->keyed($this->today($account)['segments']);
        foreach ($segments as $key => $s) {
            if ($s['late'] !== null) {
                $late = array_column($s['rows'], 'late');
                $this->assertSame(min($s['late'], count($late)), count(array_filter($late)), $key);
                $this->assertSame(array_values(array_filter($late)), array_slice($late, 0, count(array_filter($late))), "$key: late first");
            }
        }
        // Requests of 121 days are late for the study, those of 120 days are not.
        $study = fn () => $this->keyed($this->today($account)['segments'])['study'];
        DB::table('projects')->update(['request_date' => now()->subDays(120)->toDateString()]);
        $this->assertSame(0, $study()['late']);
        $first = $study()['rows'][3]['project'];
        DB::table('projects')->where('id', $first)->update(['request_date' => now()->subDays(121)->toDateString()]);
        $this->assertSame([1, $first], [$study()['late'], $study()['rows'][0]['project']]);
        $this->get('/ar')->assertOk()->assertSeeInOrder(['data-list="study"', 'data-group="late"', 'data-row="'.$first.'"', 'data-group="in_time"'], false);

        $my = app(MySteps::class);
        $files = app(FollowBoard::class)->files($account, []);
        $fill = collect($files)->first(fn ($f) => $f['at']['proof'] === 'church_opinion' && $f['at']['record'] !== 'partial' && ! $f['at']['ask']);
        $this->assertNotNull($fill);
        $this->assertSame(__('desk.work.church_opinion'), $my->work($account, $fill));
        // Who may not carry the step out is not told to.
        $this->assertSame(__('desk.do.open'), $my->work($this->account('guest'), $fill));
        $this->assertSame(array_keys(trans('desk.work', [], 'ar')), array_keys(trans('desk.work', [], 'en')));
        $named = array_diff(DB::table('follow_steps')->distinct()->pluck('proof')->all(), ['responsible', 'decision', 'manual', 'website_english', 'website_published']);
        $this->assertSame([], array_values(array_diff($named, array_keys(trans('desk.work')))));
    }

    public function test_a_followed_project_hidden_before_still_shows_and_can_be_removed(): void
    {
        $me = $this->account('administrator');
        $project = (int) DB::table('projects')->where('city_id', $this->cities[0])->whereNull('deleted_at')->value('id');
        DB::table('desk_layouts')->insert(['account_id' => $me->id, 'layout' => json_encode([['key' => 'project:'.$project, 'hidden' => true]]), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($me);
        Livewire::test(MyDesk::class)->assertSeeHtml('data-key="project:'.$project.'"')->call('removeProject', $project)->assertDontSeeHtml('data-key="project:'.$project.'"');
    }

    public function test_funded_is_every_project_that_received_money_by_the_year_of_its_loan(): void
    {
        DB::table('loans')->whereNotIn('id', DB::table('loans')->orderByDesc('id')->limit(4 * count($this->cities))->pluck('id'))->update(['deleted_at' => now()]);
        $figures = $this->keyed($this->today($this->account('administrator'))['figures']);
        $n = count($this->cities);
        // Financed, finished and cancelled of this year; closed of last year. The loan in SYP without a rate is counted apart.
        $this->assertSame([3 * $n, $n], [self::number($figures['funded']['value']), self::number($figures['funded']['note']['text'])]);
        $this->assertSame([6000 * $n, 700 * $n], [self::number($figures['lent']['value']), self::number($figures['lent']['note']['text'])]);
        $this->assertStringContainsString((string) $n, $figures['lent']['uncounted']);
        $this->assertStringNotContainsString((string) (now()->year - 1), $figures['lent']['uncounted']);
    }

    public function test_an_account_of_one_city_counts_and_links_that_city_alone(): void
    {
        $city = $this->cities[1];
        $names = DB::table('cities')->orderBy('id')->pluck('name_ar', 'id');
        foreach (['administrator', 'financial', 'data-entry'] as $role) {
            $account = $this->onlyCity($this->account($role), $city);
            $today = $this->today($account);
            $this->assertSame([$names[$city]], $today['cities'], $role);
            $projects = collect($today['segments'])->flatMap(fn ($s) => $s['rows'])->pluck('project')->filter()->unique();
            $this->assertNotEmpty($projects, $role);
            $this->assertSame([$city], DB::table('projects')->whereIn('id', $projects)->distinct()->pluck('city_id')->map(fn ($id) => (int) $id)->all(), $role);
            foreach ($today['segments'] as $s) {
                $s['href'] === null || $this->assertSame($s['count'], $this->listed($s['href']), "$role: {$s['key']}");
            }
            $page = $this->get('/ar')->assertOk()->assertSee($names[$city]);
            foreach ($names->except($city) as $name) {
                $page->assertDontSee($name);
            }
        }
    }

    /** The visit schedule's new filter: missed and within 7 days, never a hidden visit or a clearance. */
    public function test_the_visit_schedule_filters_missed_and_coming_visits(): void
    {
        $this->account('monitoring');
        $total = fn (array $due) => Livewire::withQueryParams(['due' => $due])->test(VisitSchedule::class)->viewData('rows')->total();
        $n = count($this->cities);
        $before = DB::table('web_notices')->where('kind', 'visit')->whereNull('account_id')->where('seen', false);
        $missed = (clone $before)->where('notice_date', '<', now()->toDateString())->count();
        $week = (clone $before)->whereBetween('notice_date', [now()->toDateString(), now()->addDays(6)->toDateString()])->count();
        $this->assertGreaterThanOrEqual($n + 1, $missed);
        $this->assertSame([$missed, $week, $missed + $week], [$total(['missed']), $total(['week']), $total(['missed', 'week'])]);
        $this->assertGreaterThan($missed + $week, $total(['nonsense']));
        Livewire::withQueryParams([]);

        Livewire::test(VisitSchedule::class)->set('due', ['missed'])->set('hidden', true)->assertSee(__('visits.schedule.dues.missed'))->tap(fn ($page) => $this->assertSame($missed, $page->viewData('rows')->total()))
            ->call('clearFilters')->assertSet('due', []);
    }

    public function test_what_was_pinned_stays_stored_as_it_was_and_shows_in_its_order(): void
    {
        $me = $this->account('administrator');
        $view = fn (string $name) => (int) SavedView::create(['account_id' => $me->id, 'dataset' => 'projects', 'kind' => 'view', 'name' => $name, 'spec' => ['filters' => []], 'columns' => null, 'is_shared' => false, 'is_default' => false])->id;
        [$first, $hidden] = [$view('ثانية الترتيب'), $view('مخفية عن الصفحة')];
        [$one, $two] = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(2)->pluck('id')->all();
        $layout = json_encode([['key' => 'facts', 'hidden' => true], ['key' => "project:$two", 'hidden' => false], ['key' => 'waiting', 'hidden' => false], ['key' => "saved:$first", 'hidden' => false],
            ['key' => "saved:$hidden", 'hidden' => true], ['key' => "project:$one", 'hidden' => false]]);
        DB::table('desk_layouts')->insert(['account_id' => $me->id, 'layout' => $layout, 'created_at' => now(), 'updated_at' => now()]);

        $this->get('/ar')->assertOk()->assertSeeInOrder(["data-key=\"project:$two\"", "data-key=\"saved:$first\"", "data-key=\"project:$one\""], false)
            ->assertDontSee("data-key=\"saved:$hidden\"", false)->assertDontSee('data-key="facts"', false);
        $page = Livewire::test(MyDesk::class)->call('loadCards')->assertSeeHtml('data-desk-card="'.$first.'"')->assertSeeHtml('data-desk-project="'.$two.'"');
        $this->assertSame($layout, DB::table('desk_layouts')->value('layout'), 'opening the page writes nothing');

        $page->call('removeProject', $one)->assertDontSeeHtml('data-desk-project="'.$one.'"')->call('removeProject', $one)->assertDontSeeHtml('data-desk-project="'.$one.'"')
            ->call('removeView', $first)->assertDontSeeHtml('data-desk-card="'.$first.'"');
        $this->assertFalse(app(DeskArrangement::class)->isPinned($me, (int) $one));
        $this->assertFalse(app(DeskArrangement::class)->hasView($me, $first));
        $this->assertSame(2, SavedView::where('account_id', $me->id)->count(), 'the saved views themselves stay');
        $stored = json_decode(DB::table('desk_layouts')->value('layout'), true);
        $this->assertSame(['key' => 'facts', 'hidden' => true], $stored[0]);
    }

    /** An account that only reads: the figures, nothing asked of it, nothing written. */
    public function test_a_reading_account_opens_a_page_without_an_empty_box(): void
    {
        $count = fn () => array_map(fn ($t) => DB::table($t)->count(), ['desk_layouts', 'web_notices', 'project_follow_steps', 'activities']);
        $before = $count();
        foreach (['guest', 'national_viewer'] as $role) {
            $this->account($role);
            $this->get('/ar')->assertOk()->assertDontSee('data-todo', false)->assertDontSee(__('desk.nothing'))->assertSee('data-figure="reached"', false);
            $this->get('/en')->assertOk()->assertSee('Your work today');
        }
        $this->assertSame($before, $count());
    }

    public function test_the_menu_number_is_remembered_and_a_failing_number_leaves_the_page_open(): void
    {
        $account = $this->account('data-entry');
        // A file with a volunteer stands at a step after "choose the volunteer".
        DB::table('projects')->whereIn('city_id', $this->cities)->update(['responsible_account_id' => $account->id]);
        $steps = $this->keyed($this->today($account)['segments'])['steps'];
        $this->assertGreaterThan(0, $steps['count']);
        $this->assertSame($steps['count'], app(MySteps::class)->cachedCount($account));

        $this->account('administrator');
        DB::statement('ALTER TABLE executive_files RENAME TO executive_files_away');
        $this->get('/ar')->assertOk()->assertSee('data-segment="decisions"', false)->assertDontSee('data-segment="executive_expired"', false);
        // Late money that cannot be counted is left out, not shown as 0.
        DB::statement('ALTER TABLE loan_installments RENAME TO loan_installments_away');
        $today = $this->today($this->account('administrator'));
        $this->assertNotContains('overdue', [...array_column($today['figures'], 'key'), ...array_column($today['segments'], 'key'), ...$today['attention']['columns']]);
        $this->assertContains('decisions', $today['attention']['columns']);
    }
}
