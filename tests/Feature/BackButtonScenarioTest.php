<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Support\BackLink;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** X7 T9c: every back button returns to the page of this site the person came from, else to the logical parent; other sites are ignored. */
class BackButtonScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const H = 'http://127.0.0.1:8024';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(WebAccount::where('username', 'super.admin')->firstOrFail());
    }

    private function project(): int
    {
        return (int) DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))->orderBy('id')->value('id');
    }

    /** The href of the back button of a page opened with the given Referer (null = direct link). */
    private function back(string $path, ?string $referer): string
    {
        $this->flushHeaders();
        $response = $this->withHeaders($referer === null ? [] : ['Referer' => $referer])->get($path)->assertOk();
        preg_match('#<a class="hc-btn hc-btn-ghost hc-btn-sm" href="([^"]+)"><svg[^>]*hc-back-icon#', $response->getContent(), $m);

        return preg_replace('#^https?://[^/]+#', '', html_entity_decode($m[1] ?? ''));
    }

    public function test_special_case_review_returns_to_the_list_with_its_filters(): void
    {
        $id = $this->project();
        $page = '/ar/applications/'.$id.'/special-cases';
        $list = self::H.'/ar/special-cases?type=1&sort=date';

        $this->assertSame('/ar/special-cases?type=1&sort=date', $this->back($page, $list));
        $this->assertSame('/ar/special-cases?type=1&sort=date', $this->back($page, self::H.$page), 'a round trip on the page itself keeps the list');
        $this->assertSame('/ar/projects/'.$id, $this->back($page, null), 'a direct link goes to the logical parent');
    }

    public function test_the_label_names_the_place_and_the_language_follows_the_page(): void
    {
        $id = $this->project();
        $this->withHeaders(['Referer' => self::H.'/ar/special-cases'])->get('/ar/applications/'.$id.'/special-cases')->assertSee(__('hc.back_to.special-cases_index', [], 'ar'));
        $this->flushHeaders();
        $this->withHeaders(['Referer' => self::H.'/ar/special-cases?x=1'])->get('/en/applications/'.$id.'/special-cases')->assertSee('Back to special cases');
        $this->flushHeaders();
        $this->get('/ar/applications/'.$id.'/special-cases')->assertSee(__('special_cases.back', [], 'ar'));
    }

    public function test_the_referrer_is_kept_when_only_the_site_host_is_trusted(): void
    {
        // Online the trusted hosts hold the site's host alone; a probe request on "localhost" was refused and the referer dropped.
        \Symfony\Component\HttpFoundation\Request::setTrustedHosts(['^mp\.example\.org$']);
        try {
            $request = Request::create('https://mp.example.org/ar/applications/1/finance', 'GET', [], [], [], ['HTTP_REFERER' => 'https://mp.example.org/ar/loans']);
            $request->setLaravelSession(app('session.store'));
            app()->instance('request', $request);
            app()->setLocale('ar');
            $back = BackLink::resolve($request, 'https://mp.example.org/ar/projects/1', 'x');
            $this->assertSame('/ar/loans', $back['url']);
            $this->assertNotSame('x', $back['label']);
        } finally {
            \Symfony\Component\HttpFoundation\Request::setTrustedHosts([]);
        }
    }

    public function test_an_external_or_other_host_referrer_is_ignored(): void
    {
        $id = $this->project();
        $page = '/ar/applications/'.$id.'/special-cases';
        foreach (['https://evil.example/ar/special-cases', 'http://127.0.0.1.evil.example/ar/special-cases', '//evil.example/ar/special-cases', 'javascript:alert(1)', self::H.'/other/path', self::H.'/ar/login'] as $referer) {
            $this->assertSame('/ar/projects/'.$id, $this->back($page, $referer), $referer);
        }
        $this->assertStringNotContainsString('evil', $this->get($page)->getContent());
    }

    public function test_the_previous_page_being_the_same_page_or_a_stale_one_falls_back(): void
    {
        $id = $this->project();
        $page = '/ar/applications/'.$id.'/special-cases';
        $this->back($page, self::H.'/ar/special-cases?x=1');
        $this->assertSame('/ar/projects/'.$id, $this->back($page, null), 'no earlier page now: the stored place is dropped');
        $this->assertSame('/ar/projects/'.$id, $this->back($page, self::H.$page), 'the page itself and nothing stored');
    }

    public function test_a_page_and_its_child_do_not_send_each_other_back_and_forth(): void
    {
        $id = $this->project();
        $this->assertSame('/ar/projects?q=1', $this->back('/ar/projects/'.$id, self::H.'/ar/projects?q=1'));
        // from the project page into the special cases, then "back" returns to the project page, which still goes back to the list
        $this->assertSame('/ar/projects/'.$id, $this->back('/ar/applications/'.$id.'/special-cases', self::H.'/ar/projects/'.$id));
        $this->assertSame('/ar/projects?q=1', $this->back('/ar/projects/'.$id, self::H.'/ar/applications/'.$id.'/special-cases'));
    }

    public function test_checklist_and_finance_pages_return_to_their_lists(): void
    {
        $id = $this->project();
        $this->assertSame('/ar/checklists?sort=number', $this->back('/ar/applications/'.$id.'/checklist', self::H.'/ar/checklists?sort=number'));
        $this->assertSame('/ar/projects/'.$id, $this->back('/ar/applications/'.$id.'/checklist', null));
        $this->assertSame('/ar/projects/'.$id, $this->back('/ar/applications/'.$id.'/checklist', 'https://evil.example/ar/checklists'));

        $this->assertSame('/ar/loans?state=2', $this->back('/ar/applications/'.$id.'/finance', self::H.'/ar/loans?state=2'));
        $this->assertSame('/ar/payments?due=1', $this->back('/ar/applications/'.$id.'/finance', self::H.'/ar/payments?due=1'));
        $this->assertSame('/ar/projects/'.$id, $this->back('/ar/applications/'.$id.'/finance', null));
        $this->assertSame('/ar/projects/'.$id, $this->back('/ar/applications/'.$id.'/finance', 'http://127.0.0.1.evil.example/ar/loans'));
    }

    public function test_the_back_button_under_the_checklist_form_follows_the_one_above_it(): void
    {
        $id = $this->project();
        $html = $this->withHeaders(['Referer' => self::H.'/ar/checklists?sort=number'])->get('/ar/applications/'.$id.'/checklist')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="hc-btn hc-btn-ghost" href="[^"]*/ar/checklists\?sort=number">#', $html);
        $this->flushHeaders();
        $html = $this->get('/ar/applications/'.$id.'/checklist')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="hc-btn hc-btn-ghost" href="[^"]*/ar/projects/'.$id.'">#', $html);
    }

    public function test_person_and_application_pages_send_their_address_to_this_site_only(): void
    {
        $id = $this->project();
        $this->get('/ar/applications/'.$id.'/checklist')->assertOk()->assertHeader('Referrer-Policy', 'same-origin')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/ar/projects/'.$id)->assertOk()->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
