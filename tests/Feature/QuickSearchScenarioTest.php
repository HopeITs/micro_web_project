<?php

namespace Tests\Feature;

use App\Livewire\CommandPalette;
use App\Livewire\ExplorePage;
use App\Livewire\PaymentSchedule;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountProvisioner;
use App\Services\People\PeopleService;
use App\Services\Search\GlobalSearch;
use App\Services\Search\SearchBox;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** F3 Ctrl+K search and the path count tiles, per role (docs/planning/ux-borrowed-features-2026-11.md). */
class QuickSearchScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function account(string $username): WebAccount
    {
        return WebAccount::where('username', $username)->firstOrFail();
    }

    private function damascusDataEntry(): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain('test.dam.search', 'test.dam.search@hcsyria.org', Hash::make('a-long-test-password'), 'test:quick-search');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        app(AccessRoles::class)->assign($account->fresh(), $damascus, 'data-entry', 'test:quick-search');

        return $account->fresh();
    }

    public function test_data_entry_finds_a_project_while_typing_its_number_and_can_start_an_application(): void
    {
        $results = app(GlobalSearch::class)->search($this->account('role.data-entry'), 'DAM-100');

        $this->assertStringStartsWith('DAM-1001 · ', $results['projects'][0]['title'], 'The exact number comes first.');
        $this->assertTrue(collect($results['projects'])->every(fn ($p) => str_starts_with($p['title'], 'DAM-100')));
        $this->assertContains(__('hc.cmd_new_application'), array_column(app(GlobalSearch::class)->search($this->account('role.data-entry'), '')['commands'], 'title'));
    }

    public function test_a_damascus_user_only_ever_finds_damascus_people_and_projects(): void
    {
        $account = $this->damascusDataEntry();
        $search = app(GlobalSearch::class);

        $projects = $search->search($account, '1001')['projects'];
        $this->assertNotEmpty($projects);
        $this->assertTrue(collect($projects)->every(fn ($p) => str_starts_with($p['title'], 'DAM-')));

        $aleppoPerson = DB::table('people')->join('cities as c', 'c.id', '=', 'people.city_id')->where('c.code', 'ALP')->whereNotNull('national_number')->value('national_number');
        $this->assertSame([], $search->search($account, $aleppoPerson)['people']);
    }

    public function test_communication_cannot_find_people_or_start_records(): void
    {
        $account = $this->account('role.communication');
        $number = DB::table('people')->whereNotNull('national_number')->value('national_number');
        $results = app(GlobalSearch::class)->search($account, $number);

        $this->assertSame([], $results['people']);
        $commands = array_column(app(GlobalSearch::class)->search($account, '')['commands'], 'title');
        $this->assertNotContains(__('hc.cmd_new_application'), $commands);
        $this->assertNotContains(__('hc.cmd_new_person'), $commands);
        $this->assertContains(__('hc.cmd_change_password'), $commands);
    }

    public function test_the_palette_answers_a_name_without_putting_it_in_a_url(): void
    {
        $this->actingAs($this->account('role.data-entry'));
        $person = DB::table('people')->whereNotNull('national_number')->first();

        Livewire::test(CommandPalette::class)->set('term', $person->national_number)
            ->assertSee($person->first_name)->assertSee(route('people.show', ['locale' => 'ar', 'person' => $person->id]), false);
        Livewire::test(CommandPalette::class)->set('term', 'zzzz-no-such')->assertSee(__('hc.cmdk_nothing', ['term' => 'zzzz-no-such']))->assertDontSee('data-best', false)
            ->assertSee('data-in-list="projects"', false)->assertSee('data-in-list="people"', false);

        // The header carries the palette; the projects list keeps its search term out of the address.
        $this->get('/ar/explore')->assertOk()->assertSeeLivewire(CommandPalette::class);
        Livewire::withQueryParams(['q' => 'leak'])->test(ExplorePage::class)->assertSet('search', '');
    }

    public function test_arabic_letters_are_folded_so_spelling_variants_still_match(): void
    {
        $this->assertSame('احمد فاطمه مصطفي', ArabicSearch::fold('أحمد فاطمة مصطفى'));
        $this->assertSame('اسراء امال', ArabicSearch::fold('إسراء آمال'));

        $account = $this->account('role.data-entry');
        $person = (int) DB::table('people')->insertGetId([
            'city_id' => DB::table('cities')->where('code', 'DAM')->value('id'),
            'first_name' => 'أسامة', 'father_name' => 'مصطفى', 'last_name' => 'الحلبي', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Typed without hamza, with ه for ة and ي for ى: the quick search and the people list both find the person.
        foreach (['اسامه', 'مصطفي اسامه', 'أسامة'] as $typed) {
            $found = app(GlobalSearch::class)->search($account, $typed)['people'];
            $this->assertContains(route('people.show', ['locale' => 'ar', 'person' => $person]), array_column($found, 'url'), $typed);
        }
        $list = app(PeopleService::class)->search($account, ['q' => 'اسامه'])->items();
        $this->assertContains($person, array_map(fn ($p) => (int) $p->id, $list));

        // A page name is folded too: "الاشخاص" finds "الأشخاص والعائلات".
        $this->assertContains(__('hc.nav_people'), array_column(app(GlobalSearch::class)->search($account, 'الاشخاص')['pages'], 'title'));
    }

    public function test_the_path_tiles_count_every_project_once_and_filter_the_list(): void
    {
        $this->actingAs($this->account('role.data-entry'));
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        $component = Livewire::test(ExplorePage::class);
        $counts = collect($component->viewData('stageTiles'))->pluck('count', 'key')->all();
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), array_sum($counts));

        $component->call('toggleStage', 'financed');
        $this->assertSame(['financed'], collect($component->viewData('stageTiles'))->where('active', true)->pluck('key')->all());
        $this->assertSame($counts['financed'], $component->viewData('rowsPage')->total());
        // The tiles keep counting every stage while one is chosen.
        $this->assertSame($counts, collect($component->viewData('stageTiles'))->pluck('count', 'key')->all());
        $component->call('toggleStage', 'financed')->assertSet('filters', []);
        $component->call('toggleStage', 'nonsense')->assertSet('filters', []);
    }

    public function test_on_a_project_page_the_palette_offers_that_project_s_actions_and_each_one_opens(): void
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'DAM')->orderBy('p.project_number')->first(['p.id', 'p.project_number']);
        $offered = [];
        foreach (['super.admin', 'role.data-entry', 'role.financial', 'role.communication'] as $username) {
            $account = WebAccount::where('username', $username)->first();
            if ($account === null) {
                continue;
            }
            $this->actingAs($account);
            $context = app(GlobalSearch::class)->projectContext($account, (int) $project->id);
            if ($context === null) {
                continue;
            }
            $this->assertSame('DAM-'.$project->project_number, $context['number']);
            foreach ($context['actions'] as $action) {
                // Everything offered opens for this account: the palette never shows a door that answers 403.
                $status = $this->get($action['url'])->getStatusCode();
                $this->assertLessThan(400, $status, "{$username}: {$action['title']} answered {$status}");
                $offered[$username][] = $action['title'];
            }
        }
        $this->assertSame(array_values(__('hc.cmd_act')), $offered['super.admin'], 'The administrator gets every action, in the order of the work.');
        $this->assertSame(__('hc.cmd_act.visit'), $offered['super.admin'][0], 'Ctrl+K then Enter records a visit.');
        $this->assertNotContains(__('hc.cmd_act.edit'), $offered['role.communication'] ?? [], 'Only those who manage applications are offered to edit one.');

        // The page itself carries the palette; opening it shows this project's group, and nothing of it is read before.
        $this->actingAs($this->account('role.data-entry'));
        $this->get('/ar/projects/'.$project->id)->assertOk()->assertSeeLivewire(CommandPalette::class)->assertDontSee('data-cmdk-context', false)
            ->assertSee('&quot;projectId&quot;:'.$project->id, false);
        $groups = app(SearchBox::class)->answer($this->account('role.data-entry'), '', (int) $project->id)['groups'];
        $this->assertSame(['context', __('hc.cmd_this_project', ['number' => 'DAM-'.$project->project_number])], [$groups[0]['key'], $groups[0]['label']]);
    }

    public function test_a_word_narrows_the_project_actions_and_another_city_s_project_offers_none(): void
    {
        $admin = $this->account('super.admin');
        $project = (int) DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->value('p.id');
        $search = app(GlobalSearch::class);

        $this->assertSame([__('hc.cmd_act.payment')], array_column($search->projectContext($admin, $project, 'دفعة')['actions'], 'title'));
        $this->assertSame([__('hc.cmd_act.visit')], array_column($search->projectContext($admin, $project, 'زياره')['actions'], 'title'), 'Folded: ة and ه match.');
        app()->setLocale('en');
        $this->assertSame([__('hc.cmd_act.payment')], array_column($search->projectContext($admin, $project, 'payment')['actions'], 'title'));
        app()->setLocale('ar');

        // Typing the number offers the same actions; a Damascus account neither finds the Aleppo project nor gets its actions.
        $this->assertContains(__('hc.cmd_act.visit').' · ALP-'.DB::table('projects')->where('id', $project)->value('project_number'), array_column($search->search($admin, 'ALP-'.DB::table('projects')->where('id', $project)->value('project_number'))['commands'], 'title'));
        $this->assertNull($search->projectContext($this->damascusDataEntry(), $project));
    }

    public function test_new_application_is_offered_only_where_the_form_opens(): void
    {
        $account = $this->damascusDataEntry();
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $label = __('hc.cmd_new_application');
        $offers = function () use ($account, $label): array {
            $this->actingAs($account->fresh());

            return [
                'bar' => in_array($label, array_column(app(GlobalSearch::class)->search($account->fresh(), '')['commands'], 'title'), true),
                'menu' => collect(Navigation::for($account->fresh()))->flatten(1)->contains(fn ($item) => $item['key'] === 'new_application'),
                'page' => $this->get('/ar/applications/create')->getStatusCode(),
            ];
        };
        $this->assertSame(['bar' => true, 'menu' => true, 'page' => 200], $offers());

        // applications.manage without people.manage: the form answers 403, so no door to it is shown.
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $damascus)->where('capability', 'people.manage')->update(['revoked_at' => now()]);
        $this->assertTrue(app(AccountAccess::class)->check($account->fresh(), $damascus, 'applications.manage'));
        $this->assertSame(['bar' => false, 'menu' => false, 'page' => 403], $offers());
    }

    /** The id of the entry Enter opens, or null. */
    private function best(string $term): ?string
    {
        return Livewire::test(CommandPalette::class)->set('term', $term)->viewData('best');
    }

    /** The one entry of a group whose id is given. */
    private function entry(string $term, string $id): array
    {
        return collect(Livewire::test(CommandPalette::class)->set('term', $term)->viewData('groups'))->flatMap(fn ($g) => $g['items'])->firstWhere('id', $id);
    }

    /** How many rows the page behind an address of the box shows. */
    private function listed(string $url): int
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (str_contains($url, '/payments')) {
            return Livewire::withQueryParams($query)->test(PaymentSchedule::class)->viewData('rows')->total();
        }

        return Livewire::withQueryParams($query)->test(ExplorePage::class)->viewData('rowsPage')->total();
    }

    public function test_the_box_asks_the_database_nothing_until_it_is_opened(): void
    {
        $this->actingAs($this->account('super.admin'));
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $palette = Livewire::test(CommandPalette::class);
        $this->assertSame(0, $queries);
        $palette->assertSet('awake', false)->call('wake')->assertSee(__('hc.nav_requests'))->assertSee('data-example', false);
        $this->assertGreaterThan(0, $queries);
    }

    public function test_enter_opens_one_exact_answer_and_never_one_of_several(): void
    {
        $this->actingAs($this->account('super.admin'));
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'DAM')->where('p.project_number', 1001)->value('p.id');

        // A whole number of one project: that project first, what can be done on it under it.
        $page = Livewire::test(CommandPalette::class)->set('term', 'dam 1001');
        $this->assertSame('projects', $page->viewData('groups')[0]['key']);
        $this->assertSame($page->viewData('best'), $page->viewData('groups')[0]['items'][0]['id']);
        $this->assertStringContainsString('/projects/'.$project, $page->viewData('groups')[0]['items'][0]['url']);
        $this->assertContains('actions', array_column($page->viewData('groups'), 'key'));

        // The same number in several cities, and the beginning of a number: no file is opened by itself, and no action of a file is offered.
        $cities = DB::table('projects')->where('project_number', 1001)->whereNull('deleted_at')->count();
        $this->assertGreaterThan(1, $cities);
        $this->assertSame('projects-all', $this->best('1001'));
        $this->assertNull($this->best('DAM-100'));
        $this->assertNotContains('actions', array_column(Livewire::test(CommandPalette::class)->set('term', '1001')->viewData('groups'), 'key'));

        // The name of a page, with its article or without.
        $this->assertStringContainsString('/agenda', $this->entry(__('hc.nav_agenda'), $this->best(__('hc.nav_agenda')))['url']);
        // A new kind of record.
        $this->assertStringStartsWith('commands-', (string) $this->best(__('hc.cmd_new_application')));
    }

    public function test_the_number_beside_an_answer_is_the_number_of_rows_of_its_list(): void
    {
        $this->actingAs($this->account('super.admin'));
        $name = (string) DB::table('people')->select('last_name')->groupBy('last_name')->orderByRaw('COUNT(*) DESC')->value('last_name');
        foreach (['projects' => $name, 'people' => $name] as $source => $term) {
            $entry = $this->entry($term, $source.'-all');
            $palette = Livewire::test(CommandPalette::class)->set('term', $term)->call('openAll', $source);
            $url = $palette->effects['redirect'];
            $this->assertStringNotContainsString($term, urldecode($url), 'The name waits in the session, never in the address.');
            $this->assertStringContainsString((string) $this->listed($url), $entry['count']);
        }
        $this->assertSame('projects-all', $this->best($name));

        foreach (['المشاريع الممولة في حلب', 'مشاريع مقبولة أو قيد الدراسة في حمص', 'أقساط متأخرة في دمشق', 'الأقساط المدفوعة في حلب'] as $question) {
            $page = Livewire::test(CommandPalette::class)->set('term', $question);
            $this->assertSame('question', $page->viewData('best'), $question);
            $count = (int) preg_replace('/\D/', '', (string) $page->viewData('question')['count']);
            $url = $page->call('openAsk')->effects['redirect'];
            $this->assertSame($this->listed($url), $count, $question.' '.$url);
        }
    }

    public function test_what_was_not_understood_is_said_and_then_nothing_opens_by_itself(): void
    {
        $this->actingAs($this->account('super.admin'));
        $page = Livewire::test(CommandPalette::class)->set('term', 'المشاريع الممولة في حلب بزبلوك')->assertSee('data-unknown', false)->assertSee('بزبلوك');
        $this->assertNull($page->viewData('best'));
        $this->assertSame(['بزبلوك'], $page->viewData('question')['unknown']);
        $page->assertDontSee('data-best', false);
    }

    public function test_the_box_offers_only_what_the_account_may_open(): void
    {
        // No finance right: a question about instalments never answers with a list of them.
        $this->actingAs($this->damascusDataEntry());
        $page = Livewire::test(CommandPalette::class)->set('term', 'أقساط متأخرة في دمشق');
        $this->assertStringNotContainsString(__('lists.noun.installments'), (string) ($page->viewData('question')['title'] ?? ''));
        // One city: its own numbers only.
        $this->assertStringStartsWith('projects-', (string) $this->best('1001'));
        $this->assertStringStartsWith('DAM-1001', $this->entry('1001', $this->best('1001'))['title']);

        // Not allowed to read people: no person, and the list of people is not offered or opened.
        $this->actingAs($this->account('role.communication'));
        Livewire::test(CommandPalette::class)->set('term', 'zzzz-no-such')->assertDontSee('data-in-list="people"', false)
            ->call('openAll', 'people')->assertNoRedirect()->call('openAll', 'installments')->assertNoRedirect();
    }
}
