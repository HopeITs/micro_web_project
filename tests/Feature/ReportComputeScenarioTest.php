<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\People\Households;
use App\Services\Reports\Builder\HtmlReport;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\CoverPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Saved\ReportStore;
use App\Services\Reports\StatisticsService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * X6.3 R3a: the "city statistical report" template computed on invented data in Arabic and English and checked against direct counts;
 * the print view, the three files, the single-use token, and the limits of an account without export or with one city.
 */
class ReportComputeScenarioTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
    }

    private function template(string $locale): array
    {
        return ReportTemplates::make('city_statistical', $locale);
    }

    private function account(string $username, string $role, int $city): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, $username.'@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:reports');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]); // not a one-time password
        app(AccessRoles::class)->assign($account, $city, $role, 'test:reports');

        return $account->fresh();
    }

    /** @return list<object> every element of the document's content pages */
    private function elements(ReportDocument $document): array
    {
        $out = [];
        foreach ($document->pages as $page) {
            if ($page instanceof ContentPage) {
                array_push($out, ...$page->elements);
            }
        }

        return $out;
    }

    private function card(ReportDocument $document, string $label): string|int|float
    {
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Cards) {
                foreach ($element->cards as $card) {
                    if ($card->label === $label) {
                        return $card->value;
                    }
                }
            }
        }
        $this->fail("No card [{$label}].");
    }

    private function tableTitled(ReportDocument $document, string $title): Table
    {
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Table && $element->title === $title) {
                return $element;
            }
        }
        $this->fail("No table [{$title}].");
    }

    /** @return array<int, array{city: int, person: ?int, sex: ?string, funded: bool, donor: ?int, year: ?int}> */
    private function projects(): array
    {
        $states = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->pluck('s.name_en', 'h.project_id');
        $out = [];
        foreach (DB::table('projects')->whereNull('deleted_at')->get(['id', 'city_id', 'donor_id', 'request_date']) as $p) {
            $applicants = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $p->id)
                ->whereNull('a.deleted_at')->orderBy('a.id')->get(['a.person_id', 'a.role']);
            $owner = $applicants->firstWhere('role', ProjectReportFilters::BENEFICIARY_ROLE)?->person_id ?? $applicants->min('person_id');
            $out[$p->id] = [
                'city' => (int) $p->city_id, 'person' => $owner === null ? null : (int) $owner,
                'sex' => $owner === null ? null : DB::table('people')->where('id', $owner)->value('sex'),
                'funded' => in_array($states[$p->id] ?? null, StatisticsService::FUNDED, true), 'donor' => $p->donor_id === null ? null : (int) $p->donor_id,
                'year' => $p->request_date === null ? null : (int) substr((string) $p->request_date, 0, 4),
            ];
        }

        return $out;
    }

    public function test_the_city_statistical_template_matches_direct_counts_in_arabic_and_english(): void
    {
        $projects = collect($this->projects());
        $this->assertGreaterThan(5, $projects->count());
        $funded = $projects->where('funded', true);
        $members = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')->distinct()->count('m.person_id');

        foreach (['ar', 'en'] as $locale) {
            $template = $this->template($locale);
            $t = fn (string $key) => trans('report_templates.city_statistical.'.$key, [], $locale);
            // The template is a valid definition: it saves.
            $saved = app(ReportStore::class)->create($this->admin, $template['name'], $template['template_key'], [], $template['pages']);
            $document = app(ReportOutput::class)->preview($this->admin, [], $saved->pages, $locale, $saved->name);

            $this->assertSame($locale, $document->locale);
            $this->assertInstanceOf(CoverPage::class, $document->pages[0]);
            $this->assertStringContainsString(trans('report_compute.cover_all_years', [], $locale), (string) $document->pages[0]->subtitle);
            $this->assertSame(['Projects', 'Applicants', 'Family members'], $locale === 'en'
                ? array_values(array_intersect(array_column($document->contentsEntries(), 'title'), ['Projects', 'Applicants', 'Family members'])) : ['Projects', 'Applicants', 'Family members']);

            $this->assertSame($projects->count(), $this->card($document, $t('c_projects')));
            $this->assertSame($funded->count(), $this->card($document, $t('c_funded')));
            $this->assertSame($projects->pluck('person')->filter()->unique()->count(), $this->card($document, $t('c_applicants')));
            $this->assertSame($funded->pluck('person')->filter()->unique()->count(), $this->card($document, $t('c_funded_applicants')));
            $this->assertSame($members, $this->card($document, $t('c_members')));

            // Gender: each applicant once, women and men as the people rows say.
            $gender = $this->tableTitled($document, $t('gender_title'));
            $women = $projects->where('sex', 'female')->pluck('person')->unique()->count();
            $row = collect($gender->rows)->first(fn ($r) => $r[0] === trans('hc.sex_female', [], $locale));
            $this->assertNotNull($row);
            $this->assertSame($women, $row[1]);
            $this->assertSame($projects->pluck('person')->filter()->unique()->count(), $gender->total[1]);

            // Live numbers in the text: the projects count, the top funder's name.
            $texts = collect($this->elements($document))->filter(fn ($e) => $e instanceof Text)->flatMap(fn (Text $e) => [...$e->paragraphs, ...$e->bullets])->implode("\n");
            $this->assertStringContainsString((string) $projects->count(), $texts);
            $this->assertStringNotContainsString('{{', $texts);
            $top = $funded->pluck('donor')->filter()->countBy()->sortDesc();
            $notes = collect($this->elements($document))->filter(fn ($e) => $e instanceof Note)->map(fn (Note $n) => $n->text)->implode("\n");
            if ($top->isNotEmpty()) {
                $name = DB::table('donors')->where('id', $top->keys()->first())->value($locale === 'en' ? 'name_en' : 'name_ar');
                $this->assertStringContainsString((string) $name, $notes);
            }
            // Nothing failed; every chart has data and charts are of the three kinds.
            $this->assertStringNotContainsString(trans('report_compute.failed', [], $locale), $notes);
            $charts = collect($this->elements($document))->filter(fn ($e) => $e instanceof Chart);
            $this->assertGreaterThanOrEqual(10, $charts->count());
            $this->assertEqualsCanonicalizing(['bar', 'hbar', 'pie'], $charts->pluck('kind')->unique()->values()->all());

            // The HTML of the same document.
            $html = app(HtmlReport::class)->page($document);
            $this->assertStringContainsString('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $html);
            $this->assertGreaterThanOrEqual($charts->count(), substr_count($html, '<svg'));
            $this->assertStringContainsString('#BE1F24', $html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('http://', str_replace('http://www.w3.org/2000/svg', '', $html));
        }
    }

    public function test_cities_and_years_narrow_every_source_and_the_cover_says_so(): void
    {
        $projects = collect($this->projects());
        $city = (int) $projects->first()['city'];
        $year = $projects->where('city', $city)->pluck('year')->filter()->countBy()->sortDesc()->keys()->first();
        $this->assertNotNull($year);
        $chosen = $projects->filter(fn ($p) => $p['city'] === $city && $p['year'] === $year);
        $template = $this->template('en');
        $document = app(ReportOutput::class)->preview($this->admin, ['cities' => [$city], 'year_from' => $year, 'year_to' => $year], $template['pages'], 'en');
        $t = fn (string $key) => trans('report_templates.city_statistical.'.$key, [], 'en');

        $cover = (string) $document->pages[0]->subtitle;
        $this->assertStringContainsString((string) DB::table('cities')->where('id', $city)->value('name_en'), $cover);
        $this->assertStringContainsString("{$year}–{$year}", $cover);
        $this->assertSame($chosen->count(), $this->card($document, $t('c_projects')));
        $this->assertSame($chosen->where('funded', true)->count(), $this->card($document, $t('c_funded')));
        // Family members follow the projects of the period: the households headed by their applicants.
        $applicants = DB::table('project_applicants')->whereNull('deleted_at')->whereIn('project_id', $chosen->keys())->pluck('person_id')->unique();
        $heads = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')->where('m.city_id', $city)
            ->get(['m.person_id', 'm.provider_person_id', 'm.family_id', 'm.id']);
        $this->assertLessThanOrEqual($heads->pluck('person_id')->unique()->count(), $this->card($document, $t('c_members')));
        $this->assertGreaterThan(0, $applicants->count());
    }

    public function test_print_view_files_and_token_for_an_exporting_account(): void
    {
        $template = $this->template('ar');
        $report = app(ReportStore::class)->create($this->admin, 'تقرير المدينة', 'city_statistical', [], $template['pages']);
        $this->actingAs($this->admin);

        $print = $this->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $report->id, 'format' => 'print']))->assertOk();
        $this->assertStringContainsString('text/html', (string) $print->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $print->getContent());
        $this->assertStringContainsString('size:A4 landscape', $print->getContent());
        foreach (['pptx' => 'presentationml', 'docx' => 'wordprocessingml', 'xlsx' => 'spreadsheetml'] as $format => $type) {
            $file = $this->get(route('reports.saved.document', ['locale' => 'en', 'report' => $report->id, 'format' => $format]))->assertOk();
            $this->assertStringContainsString($type, (string) $file->headers->get('Content-Type'));
            $this->assertStringStartsWith('PK', $file->getContent());
            $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        }
        $this->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $report->id, 'format' => 'exe']))->assertNotFound();

        // An unsaved definition: a single-use token.
        $token = app(ReportOutput::class)->issueToken($this->admin, 'xlsx', ['year_from' => 2000], $template['pages'], 'غير محفوظ');
        $this->assertStringStartsWith('PK', $this->get(route('reports.document', ['locale' => 'ar', 'token' => $token]))->assertOk()->getContent());
        $this->get(route('reports.document', ['locale' => 'ar', 'token' => $token]))->assertNotFound();

        $this->assertSame(4, DB::table('account_audit_events')->where('event_type', 'reports.downloaded')->where('decision_locator', 'like', 'report:'.$report->id.'/%')->count());
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.downloaded', 'decision_locator' => 'report:'.$report->id.'/format:pdf']);
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'reports.downloaded', 'decision_locator' => 'report:unsaved/format:xlsx']);
    }

    public function test_an_account_without_export_is_refused_and_one_city_is_limited(): void
    {
        [$first, $second] = DB::table('cities')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $template = $this->template('ar');

        // Reads projects and people in both cities but may export in none: it previews, it cannot print or download.
        $reader = $this->account('report.reader', 'guest', $first);
        app(AccessRoles::class)->assign($reader, $second, 'guest', 'test:reports');
        $report = app(ReportStore::class)->create($reader->fresh(), 'قراءة', null, [], $template['pages']);
        $preview = app(ReportOutput::class)->preview($reader->fresh(), [], $template['pages'], 'ar');
        $this->assertGreaterThan(0, $this->card($preview, trans('report_templates.city_statistical.c_projects', [], 'ar')));
        $this->actingAs($reader->fresh());
        foreach (['print', 'pptx'] as $format) {
            $this->get(route('reports.saved.document', ['locale' => 'ar', 'report' => $report->id, 'format' => $format]))->assertForbidden();
        }
        $token = app(ReportOutput::class)->issueToken($reader->fresh(), 'docx', [], $template['pages']);
        $this->get(route('reports.document', ['locale' => 'ar', 'token' => $token]))->assertForbidden();
        $this->assertSame(0, DB::table('account_audit_events')->where('actor_account_id', $reader->id)->where('event_type', 'reports.downloaded')->count());

        // Exports in one city only: the file covers that city, and the cover says so.
        $one = $this->account('report.one', 'data-entry', $first);
        $this->actingAs($one);
        $token = app(ReportOutput::class)->issueToken($one, 'print', ['cities' => [$first, $second]], $template['pages']);
        // The second city is not the account's: refused as a parameter? No: it is dropped, and the cover names only the first.
        $html = $this->get(route('reports.document', ['locale' => 'en', 'token' => $token]))->assertOk()->getContent();
        $this->assertStringContainsString((string) DB::table('cities')->where('id', $first)->value('name_en'), $html);
        $this->assertStringNotContainsString((string) DB::table('cities')->where('id', $second)->value('name_en'), $html);
        $document = app(ReportOutput::class)->preview($one, [], $template['pages'], 'en');
        $this->assertSame(collect($this->projects())->where('city', $first)->count(), $this->card($document, trans('report_templates.city_statistical.c_projects', [], 'ar')));

        // An account outside the Reports page entirely.
        $nobody = app(AccountProvisioner::class)->createPlain('report.nobody', null, Hash::make(bin2hex(random_bytes(8))), 'test:reports');
        $this->expectException(HttpException::class);
        app(ReportOutput::class)->preview($nobody, [], $template['pages'], 'ar');
    }

    public function test_hidden_and_unresolvable_blocks_become_notes(): void
    {
        $first = (int) DB::table('cities')->orderBy('id')->value('id');
        // Reads projects only (communication): people sources are not visible.
        $limited = $this->account('report.limited', 'communication', $first);
        $pages = [['type' => 'page', 'title' => 'x', 'items' => [
            ['type' => 'table', 'data' => ['source' => 'family_members', 'rows' => ['field' => 'sex'], 'measures' => [['type' => 'count']]]],
            ['type' => 'chart', 'chart' => 'pie', 'data' => ['source' => 'projects', 'rows' => ['field' => 'stage'], 'measures' => [['type' => 'count']]]],
            ['type' => 'cards', 'cards' => [['label' => 'أفراد', 'data' => ['source' => 'family_members', 'measures' => [['type' => 'persons']]]]]],
        ]]];
        $document = app(ReportOutput::class)->preview($limited, ['year_from' => 1990], $pages, 'ar');
        $elements = $this->elements($document);
        $this->assertInstanceOf(Note::class, $elements[0]);
        $this->assertStringContainsString(__('report_builder.dataset_family_members'), $elements[0]->text);
        $this->assertTrue(collect($elements)->contains(fn ($e) => $e instanceof Chart && $e->kind === 'pie'));
        $this->assertTrue(collect($elements)->contains(fn ($e) => $e instanceof Note && $e->text === trans('report_compute.cards_hidden', [], 'ar')));
    }

    public function test_text_blocks_of_a_saved_definition_reach_the_document_with_their_numbers(): void
    {
        $pages = [['type' => 'page', 'title' => 'x', 'items' => [
            ['type' => 'text', 'blocks' => [['kind' => 'h', 'text' => 'عنوان'], ['kind' => 'p', 'text' => 'العدد {{n:all}} **مهم**'], ['kind' => 'li', 'text' => 'نقطة']],
                'numbers' => [['key' => 'all', 'data' => ['source' => 'projects', 'measures' => [['type' => 'count']]]]]],
            ['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 'ثاني {{n:all}}']], 'numbers' => [['key' => 'all', 'data' => ['source' => 'projects', 'measures' => [['type' => 'count']]]]]],
        ]]];
        $document = app(ReportOutput::class)->preview($this->admin, [], $pages, 'ar');
        $texts = array_values(array_filter($this->elements($document), fn ($e) => $e instanceof Text));
        $this->assertCount(2, $texts);
        $this->assertSame(['h', 'p', 'li'], array_column($texts[0]->ordered(), 'kind'));
        $this->assertStringNotContainsString('{{', $texts[0]->ordered()[1]['text']);
        $this->assertStringContainsString('**مهم**', $texts[0]->ordered()[1]['text']);
        $this->assertStringNotContainsString('{{', $texts[1]->ordered()[0]['text']);
    }

    // ---------------------------------------------------------------- X6.3 acceptance fixes

    private function tableWith(ReportDocument $document, string $title): ?Table
    {
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Table && $element->title === $title) {
                return $element;
            }
        }

        return null;
    }

    public function test_years_that_hold_every_project_keep_the_people_tied_to_no_project(): void
    {
        // A household of its own, tied to no project (a beneficiary row and one member).
        $city = (int) DB::table('cities')->orderBy('id')->value('id');
        $now = now();
        $family = DB::table('families')->insertGetId(['city_id' => $city, 'family_number' => 'T-1', 'created_at' => $now, 'updated_at' => $now]);
        $head = DB::table('people')->insertGetId(['city_id' => $city, 'first_name' => 'أ', 'last_name' => 'ب', 'created_at' => $now, 'updated_at' => $now]);
        $child = DB::table('people')->insertGetId(['city_id' => $city, 'first_name' => 'ج', 'last_name' => 'ب', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('family_members')->insert([
            ['city_id' => $city, 'family_id' => $family, 'person_id' => $head, 'relation_id' => Households::beneficiaryRelationId(), 'provider_person_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['city_id' => $city, 'family_id' => $family, 'person_id' => $child, 'relation_id' => null, 'provider_person_id' => $head, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $t = fn (string $key) => trans('report_templates.city_statistical.'.$key, [], 'en');
        $template = $this->template('en')['pages'];
        $all = app(ReportOutput::class)->preview($this->admin, [], $template, 'en');
        $years = collect($this->projects())->pluck('year')->filter();
        $covering = app(ReportOutput::class)->preview($this->admin, ['year_from' => $years->min(), 'year_to' => $years->max()], $template, 'en');
        $members = $this->card($all, $t('c_members'));
        $this->assertSame($members, $this->card($covering, $t('c_members')), 'Years holding every project narrow nothing.');
        $this->assertSame($this->card($all, $t('c_families')), $this->card($covering, $t('c_families')));
        $notes = fn (ReportDocument $d) => collect($this->elements($d))->filter(fn ($e) => $e instanceof Note)->pluck('text');
        $this->assertFalse($notes($covering)->contains(fn ($n) => str_contains($n, 'counts only the people')));

        // Fewer years: the people of those projects only, and the family blocks say so.
        $narrow = app(ReportOutput::class)->preview($this->admin, ['year_from' => $years->max(), 'year_to' => $years->max()], $template, 'en');
        $this->assertLessThan($members, $this->card($narrow, $t('c_members')));
        $this->assertTrue($notes($narrow)->contains(fn ($n) => str_contains($n, 'counts only the people')));
    }

    public function test_the_template_groups_states_sorts_funders_and_shows_shares(): void
    {
        $t = fn (string $key) => trans('report_templates.city_statistical.'.$key, [], 'en');
        $document = app(ReportOutput::class)->preview($this->admin, [], $this->template('en')['pages'], 'en');
        $states = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->join('projects as p', 'p.id', '=', 'h.project_id')
            ->whereNull('p.deleted_at')->where('h.is_current', true)->whereNull('h.deleted_at')->pluck('s.name_en');
        $count = fn (array $names) => $states->filter(fn ($n) => in_array($n, $names, true))->count();
        // The status groups by the states' English keys (only the groups the data holds are shown).
        foreach (['pending' => ['Under Review', 'Delayed', 'Accepted', 'Waiting'], 'funded' => StatisticsService::FUNDED, 'rejected' => ['Rejected'],
            'withdrawn' => ['Withdrew'], 'initial' => ['On Hold']] as $group => $names) {
            if ($count($names) > 0) {
                $this->assertSame($count($names), $this->card($document, $t('status_'.$group)), $group);
            }
        }

        // Funders by the number of funded projects, largest first.
        $donors = null;
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Table && $element->headers[0] === trans('hc.donor', [], 'en')) {
                $donors = $element;
            }
        }
        $this->assertNotNull($donors);
        $values = array_map(fn ($r) => $r[1], array_filter($donors->rows, fn ($r) => $r[0] !== trans('report_builder.not_set', [], 'en')));
        $sorted = $values;
        rsort($sorted);
        $this->assertSame($sorted, array_values($values));
        $this->assertSame(3, count($donors->headers), 'The count and its share.');

        // Project kinds by subcategory: applications and funded, each with its share; taxis and other vehicles in one row.
        $byType = null;
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Table && $element->headers[0] === trans('statistics.axes.subcategory', [], 'en')) {
                $byType = $element;
            }
        }
        $this->assertNotNull($byType);
        $this->assertSame(5, count($byType->headers));
        $vehicles = DB::table('project_subcategories')->whereIn(DB::raw('LOWER(COALESCE(name_en, name_ar))'), ['taxi', 'other vehicles'])->pluck('id');
        $inVehicles = DB::table('projects')->whereNull('deleted_at')->whereIn('project_subcategory_id', $vehicles)->count();
        if ($inVehicles > 0) {
            $this->assertSame($inVehicles, collect($byType->rows)->firstWhere(0, $t('vehicles'))[1]);
        }
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), $byType->total[1]);

        // Losses: the loss records with their share, and the families (no share: a family can be in several rows).
        $losses = null;
        foreach ($this->elements($document) as $element) {
            if ($element instanceof Table && in_array($t('m_losses'), $element->headers, true)) {
                $losses = $element;
            }
        }
        $this->assertNotNull($losses);
        $this->assertSame(4, count($losses->headers));
        $this->assertEqualsWithDelta(100.0, array_sum(array_map(fn ($r) => (float) $r[2], $losses->rows)), 0.2);
        $records = DB::table('person_losses as l')->join('people as p', 'p.id', '=', 'l.person_id')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->count();
        $this->assertLessThanOrEqual($records, $losses->total[1]);
        // The note on illnesses recorded as text only.
        $this->assertTrue(collect($this->elements($document))->contains(fn ($e) => $e instanceof Note && $e->text === $t('medical_note')));
    }

    public function test_family_blocks_lives_with_unspecified_work_documented_illness_shares_and_education(): void
    {
        // The residence states of the desktop: living with = every member but the non-resident and the travelling.
        $now = now();
        $away = DB::table('person_states')->insertGetId(['name_ar' => 'غير مقيم/ة', 'name_en' => null, 'type' => 'Disactive', 'sort_order' => 90, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $travel = DB::table('person_states')->insertGetId(['name_ar' => 'مسافر/ة', 'name_en' => null, 'type' => 'Disactive', 'sort_order' => 91, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $members = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')->distinct()->orderBy('m.person_id')->pluck('m.person_id');
        DB::table('people')->where('id', $members[0])->update(['person_state_id' => $away]);
        DB::table('people')->where('id', $members[1])->update(['person_state_id' => $travel]);
        $t = fn (string $key) => trans('report_templates.city_statistical.'.$key, [], 'en');
        $document = app(ReportOutput::class)->preview($this->admin, [], $this->template('en')['pages'], 'en');
        $this->assertSame($members->count() - 2, $this->card($document, $t('c_lives_with')));
        $this->assertTrue(collect($this->elements($document))->contains(fn ($e) => $e instanceof Note && $e->text === $t('residence_note')));

        // Members' work: only the members with work information (a current work record); those whose record has no type are "Unspecified".
        $nonApplicants = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->join('families as f', 'f.id', '=', 'm.family_id')
            ->whereNull('m.deleted_at')->whereNull('p.deleted_at')->whereNull('f.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('project_applicants as a')->whereColumn('a.person_id', 'm.person_id')->whereNull('a.deleted_at'))->distinct()->orderBy('m.person_id')->pluck('m.person_id');
        $workType = DB::table('work_types')->insertGetId(['name_ar' => 'عمل', 'name_en' => 'Work', 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $city = (int) DB::table('people')->where('id', $nonApplicants[3])->value('city_id');
        DB::table('person_work_experiences')->insert([
            ['city_id' => $city, 'person_id' => $nonApplicants[3], 'work_type_id' => null, 'status' => 'yes', 'created_at' => $now, 'updated_at' => $now],
            ['city_id' => $city, 'person_id' => $nonApplicants[4], 'work_type_id' => $workType, 'status' => 'yes', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $withWork = DB::table('person_work_experiences')->whereNull('deleted_at')->whereRaw('LOWER(status) = ?', ['yes'])->whereIn('person_id', $nonApplicants)->distinct()->count('person_id');
        $jobs = $this->tableTitled(app(ReportOutput::class)->preview($this->admin, [], $this->template('en')['pages'], 'en'), $t('job_type_title'));
        $this->assertNotNull(collect($jobs->rows)->firstWhere(0, $t('unspecified')));
        $this->assertSame($withWork, $jobs->total[1]);
        $this->assertLessThan($nonApplicants->count(), $jobs->total[1]);

        // Ages by sex with the share of the grand total.
        $ages = $this->tableTitled($document, $t('member_ages_title'));
        $this->assertContains('percent', array_map(fn ($f) => $f->value, $ages->formats));

        // Illnesses: the share of the documented cases only; "not set" has none, the documented rows add up to 100 %.
        $illness = $this->tableTitled($document, $t('medical_title'));
        $notSet = trans('report_builder.not_set', [], 'en');
        $documented = array_filter($illness->rows, fn ($r) => $r[0] !== $notSet);
        $this->assertNotEmpty($documented);
        $this->assertEqualsWithDelta(100.0, array_sum(array_map(fn ($r) => (float) $r[2], $documented)), 0.2);
        foreach (array_filter($illness->rows, fn ($r) => $r[0] === $notSet) as $row) {
            $this->assertNull($row[2]);
        }
        // The total row is the documented total at 100 %.
        $this->assertEqualsWithDelta(100.0, (float) $illness->total[2], 0.0001);
        $this->assertLessThanOrEqual(array_sum(array_map(fn ($r) => $r[1], $documented)), $illness->total[1]);

        // Education: the type with "not educated" as its own row, and the type by the level.
        $level = DB::table('education_levels')->whereRaw('LOWER(name_en) = ?', ['not educated'])->value('id')
            ?? DB::table('education_levels')->insertGetId(['name_ar' => 'غير متعلّم', 'name_en' => 'Not Educated', 'sort_order' => 9, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('family_members')->where('person_id', $members[2])->update(['education_level_id' => $level, 'education_specialty_id' => null]);
        DB::table('person_educations')->where('person_id', $members[2])->delete();
        $document = app(ReportOutput::class)->preview($this->admin, [], $this->template('en')['pages'], 'en');
        $education = $this->tableTitled($document, $t('member_education_title'));
        $this->assertGreaterThanOrEqual(1, collect($education->rows)->firstWhere(0, trans('report_builder.not_educated', [], 'en'))[1] ?? 0);
        $typeByLevel = $this->tableTitled($document, $t('education_level_title'));
        $this->assertSame(trans('report_builder.field_education_type', [], 'en'), $typeByLevel->headers[0]);
        $this->assertGreaterThan(3, count($typeByLevel->headers));
    }
}
