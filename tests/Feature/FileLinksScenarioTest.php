<?php

namespace Tests\Feature;

use App\Livewire\CommandPalette;
use App\Livewire\LoansList;
use App\Livewire\ProjectElsewhere;
use App\Livewire\StrengthList;
use App\Models\Project;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\ProjectElsewhere as Lists;
use App\Services\Search\SearchBox;
use App\Support\Navigation;
use App\Support\NewMenu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X17.3.6: the files opened lately, every screen found by its name, the previous and next file of the list, and a file's rows in the other lists. */
class FileLinksScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function as(string $name): WebAccount
    {
        $account = WebAccount::query()->where('username', $name)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** An account with a role in one city only. */
    private function inCity(string $code, string $role): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain('test.one.'.$role, 'test.one.'.$role.'@hcsyria.org', Hash::make('a-long-test-password'), 'test:file-links');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account->fresh(), (int) DB::table('cities')->where('code', $code)->value('id'), $role, 'test:file-links');
        $this->actingAs($account = $account->fresh());

        return $account;
    }

    /** @return list<int> projects with a loan, in the order of their ids */
    private function lent(string $city, int $count): array
    {
        return DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', $city)->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_state_history as h')->whereColumn('h.project_id', 'p.id')->where('h.is_current', true))
            ->orderBy('p.id')->limit($count)->pluck('p.id')->map(fn ($id) => (int) $id)->all();
    }

    /** The token a drawn list gives its links. */
    private function token(string $url): string
    {
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-file-order="([A-Za-z0-9]{16})"/', $html, $m), $url);

        return $m[1];
    }

    /** Rows of one project in every list, some of them deleted, done or old. */
    private function fill(int $project): void
    {
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        $me = (int) auth()->id();
        $row = ['city_id' => $city, 'project_id' => $project, 'created_at' => now(), 'updated_at' => now()];
        $gone = ['deleted_at' => now()];
        $person = (int) DB::table('project_applicants')->where('project_id', $project)->whereNull('deleted_at')->value('person_id');
        foreach ([[], [], [], $gone] as $extra) {
            DB::table('purchases')->insert($row + $extra + ['item_name' => 'ماكينة', 'quantity' => 1, 'price' => 10, 'currency' => 'USD']);
        }
        DB::table('checklists')->insert($row + ['person_id' => $person]);
        foreach ([1, 2] as $n) {
            DB::table('me_visits')->insert($row + ['person_id' => $person, 'visit_number' => $n, 'kind' => 'v', 'visit_date' => now()->subMonths($n)->toDateString()]);
        }
        foreach ([[], $gone] as $extra) {
            DB::table('special_cases')->insert($row + $extra + ['account_id' => $me, 'case_date' => '2024-01-05', 'reason' => 'سبب']);
        }
        DB::table('project_strength_assessments')->insert($row + ['profession_type' => 'simple', 'experience' => 'more_3', 'market_demand' => 'actual', 'currency' => 'USD', 'annual_rent' => 600, 'setup_cost' => 2000,
            'monthly_operating' => 100, 'monthly_salaries' => 0, 'monthly_revenue' => 600, 'place_status' => 'owned', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple', 'license' => 'have_or_no_need',
            'competition' => 'low', 'debt' => 'no_need', 'debt_amount' => 0, 'rules_version' => '1', 'lock_version' => 1]);
        $types = DB::table('attachment_types')->whereIn('category', ['أوراق مالية - Financial', 'أوراق قانونية - Legal'])->orderBy('id')->get(['id', 'category']);
        foreach ($types->groupBy('category') as $of) {
            DB::table('attachments')->insert($row + ['attachment_type_id' => $of[0]->id, 'original_name' => 'ورقة.pdf', 'legacy_source' => 'web', 'uploaded_at' => now()]);
        }
        DB::table('executive_files')->insert($row + ['file_number' => '77', 'begin_on' => '2020-01-01']);
        $purchase = (int) DB::table('purchases')->where('project_id', $project)->value('id');
        DB::table('restored_items')->insert(array_diff_key($row, ['project_id' => 1]) + ['purchase_id' => $purchase, 'source_project_id' => $project, 'quantity' => 1, 'recovered_on' => '2025-01-01', 'operation_key' => 'k'.$project, 'request_hash' => 'h1', 'lock_version' => 1]);
        $kind = (int) DB::table('activity_kinds')->value('id');
        foreach ([['on_date' => '2024-02-03', 'status' => 'done'], ['on_date' => now()->addMonths(2)->toDateString(), 'status' => 'scheduled'], ['on_date' => '2024-02-04', 'status' => 'done'] + $gone] as $extra) {
            DB::table('activities')->insert($row + $extra + ['activity_kind_id' => $kind, 'created_by_account_id' => $me]);
        }
        foreach ([null, '2025-03-03'] as $done) {
            DB::table('legal_queue_items')->insert($row + ['kind' => 'clearance', 'done_on' => $done]);
        }
        DB::table('logistics_queue_items')->insert($row + ['logistics_done_on' => '2025-01-01', 'team_done_on' => '2025-01-02']);
        foreach (['new', 'closed'] as $status) {
            DB::table('complaints')->insert($row + ['body' => 'نص', 'received_on' => '2025-01-01', 'status' => $status]);
        }
    }

    /** The number of rows an opened list says it holds. */
    private function shown(string $url): int
    {
        $html = $this->get($url)->assertOk()->getContent();
        if (preg_match('/data-total="(\d+)"/', $html, $m) === 1) {
            return (int) $m[1];
        }

        return substr_count($html, str_contains($url, 'special-cases') ? '#case-' : 'data-complaint-row');
    }

    public function test_a_file_links_to_its_rows_in_every_other_list_with_the_count_of_that_list(): void
    {
        $account = $this->as('role.administrator');
        [$project, $other] = $this->lent('ALP', 2);
        $this->fill($project);
        $this->fill($other);
        $links = collect(app(Lists::class)->for($account, Project::findOrFail($project)))->keyBy('key');

        foreach (['loans', 'installments', 'purchases', 'me_visits', 'checklists', 'strength', 'special_cases', 'attachments', 'executive', 'restored', 'agenda', 'legal', 'logistics', 'complaints'] as $key) {
            $this->assertTrue($links->has($key), $key);
        }
        $this->assertSame(3, $links['purchases']['count']);
        $this->assertSame(2, $links['agenda']['count'], 'Every month, not this one.');
        $this->assertSame(2, $links['legal']['count'], 'The finished ones too.');
        foreach ($links as $key => $link) {
            foreach (['/ar/', '/en/'] as $locale) {
                $this->assertSame($link['count'], $this->shown(str_replace('/ar/', $locale, $link['url'])), $key.$locale);
            }
        }
    }

    public function test_the_kobo_forms_of_a_file_are_counted_as_their_list_counts_them(): void
    {
        $account = $this->as('role.administrator');
        $project = (int) DB::table('kobo_monitoring_records')->whereNotNull('project_id')->whereNull('deleted_at')->value('project_id');
        $link = collect(app(Lists::class)->for($account, Project::findOrFail($project)))->firstWhere('key', 'kobo');
        $this->assertNotNull($link);
        $this->assertSame($link['count'], $this->shown($link['url']));
    }

    public function test_each_role_is_offered_only_the_lists_it_may_open_and_no_instalments_without_managing_finance(): void
    {
        $this->as('role.administrator');
        [$project] = $this->lent('ALP', 1);
        $this->fill($project);
        foreach (DB::table('web_accounts')->where('username', 'like', 'role.%')->pluck('username') as $name) {
            $account = $this->as($name);
            $links = collect(app(Lists::class)->for($account, Project::findOrFail($project)))->keyBy('key');
            foreach ($links as $key => $link) {
                $this->assertSame($link['count'], $this->shown($link['url']), $name.' '.$key);
            }
            $manages = DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'finance.manage')->whereNull('revoked_at')->exists();
            $this->assertSame($manages, $links->has('installments'), $name);
        }
        // Reads the loan and the requests but does not manage finance.
        $reader = $this->as('role.administrator');
        DB::table('account_city_capabilities')->where('account_id', $reader->id)->where('capability', 'finance.manage')->update(['revoked_at' => now()]);
        app('request')->attributes->remove('account-access');
        $links = collect(app(Lists::class)->for($reader, Project::findOrFail($project)))->keyBy('key');
        $this->assertTrue($links->has('loans'));
        $this->assertFalse($links->has('installments'));
    }

    public function test_the_counts_are_read_only_when_the_card_is_shown_and_in_one_query(): void
    {
        $account = $this->as('role.administrator');
        [$project] = $this->lent('ALP', 1);
        $this->fill($project);
        $this->get('/ar/projects/'.$project)->assertOk()->assertDontSee(__('project_file.elsewhere.title'));
        Livewire::withoutLazyLoading()->test(ProjectElsewhere::class, ['projectId' => $project])->assertSee(__('project_file.elsewhere.title'))->assertSeeHtml('data-elsewhere="purchases"')->assertSee('3 مشتريات');

        $file = Project::findOrFail($project);
        app(Lists::class)->for($account, $file); // the grants are read
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(Lists::class)->for($account, $file);
        $counts = array_filter(DB::getQueryLog(), fn ($q) => stripos($q['query'], 'count(*)') !== false);
        $this->assertCount(1, $counts);
        $this->assertLessThanOrEqual(4, count(DB::getQueryLog()));
    }

    public function test_the_file_condition_is_said_and_can_be_removed(): void
    {
        $this->as('role.administrator');
        [$project, $other] = $this->lent('ALP', 2);
        $this->fill($project);
        $this->fill($other);
        $list = Livewire::withQueryParams(['file' => $project])->test(StrengthList::class)->assertViewHas('rows', fn ($rows) => $rows->total() === 1)->assertSee(__('hc.one_file').': ');
        $list->call('removeFilter', 'file')->assertSet('file', null)->assertViewHas('rows', fn ($rows) => $rows->total() === 2);
        $list->set('file', $project)->call('clearFilters')->assertSet('file', null);

        $this->get('/en/agenda?tab=team&look=list&file='.$project)->assertOk()->assertSee('All activities, Project: ')->assertDontSee('agenda.heading_all');

        // Another city's file: its number is not told and nothing is shown.
        $this->inCity('DAM', 'administrator');
        Livewire::withQueryParams(['file' => $project])->test(StrengthList::class)->assertViewHas('rows', fn ($rows) => $rows->total() === 0)->assertDontSee('ALP-');
    }

    public function test_a_file_opened_from_a_list_steps_through_it_in_its_order(): void
    {
        $this->as('role.administrator');
        // Loans by amount, the largest first.
        $token = $this->token('/ar/loans?sort=-amount');
        $order = array_values(array_unique(DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_state_history as h')->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->orderByDesc('l.amount')->orderBy('l.id')->pluck('p.id')->map(fn ($id) => (int) $id)->all()));
        $n = fn (int $at) => __('project_file.step.n', ['n' => $at, 'of' => count($order)]);
        $page = fn (int $id) => "/ar/applications/{$id}/finance?list={$token}";

        $this->get($page($order[1]))->assertOk()->assertSee($n(2))->assertSeeHtml('href="'.url($page($order[0])).'" rel="prev"')->assertSeeHtml('href="'.url($page($order[2])).'" rel="next"');
        $this->get($page($order[0]))->assertOk()->assertSee($n(1))->assertDontSeeHtml('rel="prev"')->assertSeeHtml('aria-disabled="true"');
        // The same list on another page of the file: the step stays on that page.
        $this->get("/ar/projects/{$order[1]}?list={$token}")->assertOk()->assertSee($n(2))->assertSeeHtml(url("/ar/projects/{$order[2]}?list={$token}"));

        // The order stays while the files are worked on, and is read again when the list is opened again.
        DB::table('loans')->where('project_id', $order[2])->update(['amount' => 1]);
        $this->get($page($order[1]))->assertSeeHtml(url($page($order[2])));
        $this->assertSame($token, $this->token('/ar/loans?sort=-amount'));
        $this->get($page($order[1]))->assertSeeHtml(url($page($order[3])));
    }

    public function test_every_list_whose_rows_open_a_file_hands_over_its_order(): void
    {
        $this->as('role.administrator');
        foreach ($files = $this->lent('ALP', 3) as $project) {
            $this->fill($project);
        }
        foreach (['/ar/explore?ds=projects' => 'projects/%d', '/ar/explore?ds=search_me_visits' => 'projects/%d', '/ar/payments?view=all' => 'applications/%d/finance', '/ar/purchases' => 'applications/%d/purchases',
            '/ar/checklists' => 'applications/%d/checklist', '/ar/strength' => 'projects/%d/strength', '/ar/executive-files' => 'applications/%d/executive-file', '/ar/attachments' => 'projects/%d',
            '/ar/restored-items' => 'projects/%d/restored-items', '/ar/special-cases' => 'applications/%d/special-cases', '/ar/legal-queue' => 'projects/%d', '/ar/logistics-queue?tab=all' => 'projects/%d',
            '/ar/agenda?tab=team&look=list&month='.now()->addMonths(2)->format('Y-m') => 'projects/%d'] as $list => $page) {
            $token = $this->token($list);
            $this->assertStringContainsString('class="hc-step"', $this->get('/ar/'.sprintf($page, $files[1]).'?list='.$token)->assertOk()->getContent(), $list);
        }
        $token = $this->token('/ar/follow?tab=all');
        preg_match('#data-file-order.*?/ar/projects/(\d+)\##s', $this->get('/ar/follow?tab=all')->getContent(), $first);
        $this->assertStringContainsString('class="hc-step"', $this->get("/ar/projects/{$first[1]}?list={$token}")->assertOk()->getContent());
        foreach (['/ar/visits/schedule', '/ar/kobo', '/ar/notifications'] as $list) {
            $this->assertStringContainsString('data-file-order=', $this->get($list)->assertOk()->getContent(), $list);
        }
    }

    public function test_no_step_when_the_file_was_opened_another_way(): void
    {
        $this->as('role.administrator');
        [$a, $b] = $this->lent('ALP', 2);
        $token = $this->token('/ar/loans');
        $this->get("/ar/projects/{$a}")->assertDontSeeHtml('class="hc-step"');
        $this->get("/ar/projects/{$a}?list=aaaaaaaaaaaaaaaa")->assertOk()->assertDontSeeHtml('class="hc-step"');
        $this->get("/ar/projects/{$a}?list[]=x")->assertOk()->assertDontSeeHtml('class="hc-step"');
        // A file that is not in the list.
        $alone = (int) DB::table('projects')->whereNull('deleted_at')->whereNotIn('id', DB::table('loans')->pluck('project_id'))->value('id');
        $this->get("/ar/projects/{$alone}?list={$token}")->assertOk()->assertDontSeeHtml('class="hc-step"');
        // A shared address means nothing to another account.
        $this->as('role.financial');
        $this->get("/ar/projects/{$a}?list={$token}")->assertOk()->assertDontSeeHtml('class="hc-step"');
    }

    public function test_a_step_never_leads_to_a_file_the_account_may_not_open(): void
    {
        $account = $this->as('role.administrator');
        $token = $this->token('/ar/loans?sort=number');
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $files = $this->lent('ALP', 4);
        // The right is taken away after the list was opened: the files of the other cities are neither offered nor counted.
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $damascus)->update(['revoked_at' => now()]);
        app('request')->attributes->remove('account-access');
        $of = DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->where('p.city_id', '!=', $damascus)->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_state_history as h')->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))->distinct()->count('p.id');
        $html = $this->get("/ar/projects/{$files[1]}?list={$token}")->assertOk()->getContent();
        $this->assertSame(1, preg_match('/hc-step-n">\d+ من (\d+)</u', $html, $m));
        $this->assertSame($of, (int) $m[1]);
        // A file deleted meanwhile is passed over.
        preg_match('#/ar/projects/(\d+)\?list=\w+" rel="next"#', $html, $next);
        DB::table('projects')->where('id', $next[1])->update(['deleted_at' => now()]);
        $html = $this->get("/ar/projects/{$files[1]}?list={$token}")->assertOk()->getContent();
        preg_match('#/ar/projects/(\d+)\?list=\w+" rel="next"#', $html, $after);
        $this->assertNotSame($next[1], $after[1]);
        $this->get("/ar/projects/{$after[1]}?list={$token}")->assertOk();
    }

    public function test_the_words_of_a_search_never_reach_the_address_and_the_order_is_read_once(): void
    {
        $this->as('role.administrator');
        [$a, $b] = $this->lent('ALP', 2);
        $names = DB::table('project_applicants as pa')->join('people as p', 'p.id', '=', 'pa.person_id')->where('pa.project_id', $a)->value('p.first_name');
        $list = Livewire::test(LoansList::class)->set('search', $names);
        preg_match('/data-file-order="(\w{16})"/', $list->html(), $m);
        $html = $this->get("/ar/projects/{$a}?list={$m[1]}")->assertOk()->getContent();
        preg_match('#href="([^"]+)" rel="next"#', $html, $next) || preg_match('#href="([^"]+)" rel="prev"#', $html, $next);
        $this->assertNotEmpty($next, 'Several people hold this name in the synthetic data.');
        $this->assertStringEndsWith('?list='.$m[1], $next[1]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get("/ar/projects/{$a}?list={$m[1]}");
        $this->assertSame([], array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'file_id'))));
    }

    public function test_back_returns_to_the_list_after_stepping(): void
    {
        $this->as('role.administrator');
        [$a, $b] = $this->lent('ALP', 2);
        $token = $this->token('/ar/loans?sort=number');
        $this->get("/ar/applications/{$a}/finance?list={$token}", ['referer' => url('/ar/loans?sort=number')])->assertSeeHtml('href="/ar/loans?sort=number"');
        $this->get("/ar/applications/{$b}/finance?list={$token}", ['referer' => url("/ar/applications/{$a}/finance?list={$token}")])->assertSeeHtml('href="/ar/loans?sort=number"');
        // From the file's own page to its finance page, then on: back leads to the file now open, and from it to the list.
        $this->get("/ar/projects/{$a}?list={$token}", ['referer' => url('/ar/loans?sort=number')]);
        $this->get("/ar/applications/{$a}/finance?list={$token}", ['referer' => url("/ar/projects/{$a}?list={$token}")])->assertSeeHtml('href="/ar/projects/'.$a.'?list='.$token.'"');
        $this->get("/ar/applications/{$b}/finance?list={$token}", ['referer' => url("/ar/applications/{$a}/finance?list={$token}")])->assertSeeHtml('href="/ar/projects/'.$b.'?list='.$token.'"');
        $this->get("/ar/projects/{$b}?list={$token}", ['referer' => url("/ar/applications/{$b}/finance?list={$token}")])->assertSeeHtml('href="/ar/loans?sort=number"');
    }

    public function test_the_empty_search_box_offers_the_last_five_files_still_visible(): void
    {
        $account = $this->as('role.administrator');
        $files = [...$this->lent('ALP', 4), ...$this->lent('DAM', 2)];
        foreach ([...$files, $files[1]] as $id) {
            $this->get('/ar/projects/'.$id)->assertOk();
        }
        $this->assertSame([$files[1], $files[5], $files[4], $files[3], $files[2], $files[0]], session('hc.files.recent'), 'Ids only.');
        $ids = fn (?int $open = null) => array_map(fn ($i) => (int) basename($i['url']), collect(app(SearchBox::class)->answer(auth()->user(), '', $open)['groups'])->firstWhere('key', 'files')['items'] ?? []);
        $this->assertSame([$files[1], $files[5], $files[4], $files[3], $files[2]], $ids());
        $this->assertSame([$files[5], $files[4], $files[3], $files[2], $files[0]], $ids($files[1]), 'The open file is not offered to itself.');
        $answer = app(SearchBox::class)->answer($account, '', null);
        $this->assertNull($answer['best']);
        Livewire::test(CommandPalette::class)->call('wake')->assertSee(__('hc.cmdk_files'))->assertSeeHtml('/ar/projects/'.$files[1].'"');

        DB::table('projects')->where('id', $files[5])->update(['deleted_at' => now()]);
        $this->assertSame([$files[1], $files[4], $files[3], $files[2], $files[0]], $ids());
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', DB::table('cities')->where('code', 'ALP')->value('id'))->update(['revoked_at' => now()]);
        app('request')->attributes->remove('account-access');
        $this->assertSame([$files[4]], $ids(), 'Only the files of the cities still held.');
    }

    public function test_every_screen_and_every_new_record_is_found_by_its_name_in_both_languages(): void
    {
        $missing = [];
        foreach (DB::table('web_accounts')->where('username', 'like', 'role.%')->pluck('username') as $name) {
            $account = $this->as($name);
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                $entries = array_map(fn ($e) => [$e['label'], $e['url']], NewMenu::for($account));
                foreach (Navigation::for($account) as $items) {
                    foreach ($items as $item) {
                        $item['url'] && $entries[] = [__('hc.nav_'.$item['key']), $item['url']];
                    }
                }
                foreach ($entries as [$label, $url]) {
                    $found = collect(app(SearchBox::class)->answer($account, $label, null)['groups'])->flatMap(fn ($g) => array_column($g['items'], 'url'))->contains($url);
                    $found || $missing[] = "{$name} {$locale}: {$label} {$url}";
                }
            }
        }
        $this->assertSame([], array_values(array_unique($missing)));
    }
}
