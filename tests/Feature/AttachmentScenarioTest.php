<?php

namespace Tests\Feature;

use App\Livewire\AttachmentsIndex;
use App\Livewire\AttachmentsPanel;
use App\Livewire\ProjectFinance;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAuditTrail;
use App\Services\AccountProvisioner;
use App\Services\Attachments\AttachmentService;
use App\Services\Lifecycle\LifecycleService;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** M4.11 user scenarios: each role adds, opens and deletes only the attachment categories the desktop gave it; person photos; imported files. */
class AttachmentScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);
        app(CityContext::class)->restrictTo(DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'projects.view')->whereNull('revoked_at')->pluck('city_id'));

        return $account;
    }

    private function damascusOnly(string $role): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain('dam.'.$role, 'dam.'.$role.'@hcsyria.org', Hash::make('a-long-test-password'), 'test:dam');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account->fresh(), $this->city('DAM'), $role, 'test:dam');

        return $this->as('dam.'.$role);
    }

    private function project(string $code = 'ALP'): object
    {
        return DB::table('projects')->where('city_id', $this->city($code))->whereNull('deleted_at')->orderBy('id')->first();
    }

    private function type(string $nameEn): int
    {
        return (int) DB::table('attachment_types')->where('name_en', $nameEn)->value('id');
    }

    private function png(string $name = 'photo.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    private function pdf(string $name = 'contract.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    /** Uploads through the panel as the current account and returns the new attachment ids. */
    private function upload(string $owner, int $id, int $type, array $files): array
    {
        $before = (int) DB::table('attachments')->max('id');
        Livewire::test(AttachmentsPanel::class, ['owner' => $owner, 'ownerId' => $id])
            ->set('uploadType', (string) $type)->set('files', $files)->call('saveFiles')->assertHasNoErrors();

        return DB::table('attachments')->where('id', '>', $before)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    public function test_data_entry_uploads_ids_to_a_project_and_opens_them(): void
    {
        $account = $this->as('role.data-entry');
        $project = $this->project();
        $this->get('/ar/projects/'.$project->id)->assertOk()->assertSeeLivewire(AttachmentsPanel::class);

        $ids = $this->upload('project', $project->id, $this->type('IDs (Personal - Family - Military)'), [$this->png('هوية.png'), $this->pdf('دفتر عائلة.pdf')]);
        $this->assertCount(2, $ids);
        $row = DB::table('attachments')->find($ids[0]);
        $this->assertSame('هوية.png', $row->original_name);
        $this->assertSame($project->id, (int) $row->project_id);
        $this->assertSame($account->id, (int) $row->uploaded_by_account_id);
        $this->assertStringStartsWith('attachments/ALP/project-'.$project->id.'/', $row->stored_path);
        Storage::disk('local')->assertExists($row->stored_path);

        // The list shows both files with their type, and the counts per type.
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])
            ->assertSee('هوية.png')->assertSee('دفتر عائلة.pdf')->assertSee('هوية شخصية - دفتر عائلة - دفتر عسكرية');

        // Opening shows the image in the browser with safe headers; the download is recorded.
        $open = $this->get('/ar/attachments/'.$ids[0])->assertOk();
        $this->assertSame('image/png', $open->headers->get('Content-Type'));
        $this->assertSame('nosniff', $open->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', (string) $open->headers->get('Content-Disposition'));
        $download = $this->get('/ar/attachments/'.$ids[1].'?download=1')->assertOk();
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'attachments.view')->where('decision_locator', 'attachment:'.$ids[1])->exists());

        // The audit log keeps who uploaded what, with the file name and type (never the content).
        $event = DB::table('account_audit_events')->where('event_type', 'attachments.uploaded')->where('decision_locator', 'attachment:'.$ids[0])->first();
        $this->assertSame('application_entity', $event->subject_type);
        $this->assertSame($project->id, (int) $event->subject_id);
        $this->assertStringContainsString('هوية.png', $event->details);
    }

    /** A Financed project of Aleppo with a loan of 300 in two instalments, optionally with both paid and the payments saved on the website. */
    private function financedProject(bool $paid = false, bool $saved = true): object
    {
        $project = $this->project();
        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        DB::table('web_notices')->where('project_id', $project->id)->delete();
        app(LifecycleService::class)->recordInitial($project, 'Financed');
        $loan = DB::table('loans')->insertGetId(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => 300, 'returned_amount' => 300,
            'installment_amount' => 150, 'installments_count' => 2, 'taken_on' => '2026-01-10', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['2026-02-10', $paid], ['2026-03-10', $paid]] as [$due, $isPaid]) {
            DB::table('loan_installments')->insert(['city_id' => $project->city_id, 'loan_id' => $loan, 'amount' => 150, 'due_on' => $due, 'is_paid' => $isPaid,
                'received_on' => $isPaid ? $due : null, 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($saved) {
            app(AccountAuditTrail::class)->record((int) WebAccount::where('username', 'role.financial')->value('id'), 'finance.payments_saved', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $project->id);
        }

        return $project;
    }

    private function state(int $projectId): ?string
    {
        return DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.project_id', $projectId)->where('h.is_current', true)->value('s.name_en');
    }

    public function test_the_clearance_attachment_finishes_a_financed_project(): void
    {
        $project = $this->financedProject(paid: true);
        $this->as('role.legal');
        [$id] = $this->upload('project', $project->id, $this->type('Clearance'), [$this->pdf('براءة.pdf')]);
        $this->assertSame('Finished', $this->state($project->id));
        $this->assertSame(0, DB::table('web_notices')->where('project_id', $project->id)->where('kind', 'state')->count());
        $event = DB::table('account_audit_events')->where('event_type', 'attachments.uploaded')->where('decision_locator', 'attachment:'.$id)->first();
        $this->assertStringContainsString('"field":"state"', (string) $event->details);

        // Deleting it, or adding a second one, changes nothing.
        $this->as('role.administrator');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->call('delete', $id);
        $this->assertSame('Finished', $this->state($project->id));
        $this->assertSame(1, DB::table('project_state_history')->where('project_id', $project->id)->whereIn('project_state_id', DB::table('project_states')->where('name_en', 'Finished')->select('id'))->count());
    }

    public function test_the_clearance_attachment_finishes_a_project_with_unpaid_instalments_and_the_finance_page_says_so(): void
    {
        $project = $this->financedProject(paid: false);
        $this->as('role.legal');
        $this->upload('project', $project->id, $this->type('Clearance'), [$this->pdf()]);
        $this->assertSame('Finished', $this->state($project->id));
        $this->as('role.financial');
        Livewire::test(ProjectFinance::class, ['projectId' => $project->id])->assertSee(__('finance.completion.finished_not_repaid'));
    }

    public function test_other_attachments_and_other_states_do_not_change_the_state(): void
    {
        $project = $this->financedProject(paid: true);
        $this->as('role.legal');
        $this->upload('project', $project->id, $this->type('Contracts and Approvals'), [$this->pdf()]);
        $this->assertSame('Financed', $this->state($project->id));

        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        app(LifecycleService::class)->recordInitial($project, 'Accepted');
        $this->upload('project', $project->id, $this->type('Clearance'), [$this->pdf()]);
        $this->assertSame('Accepted', $this->state($project->id));
    }

    public function test_an_imported_finished_project_shows_no_clearance_notes(): void
    {
        $project = $this->financedProject(paid: true, saved: false);
        app(LifecycleService::class)->enterNamed($project, 'Finished');
        $this->as('role.financial');
        Livewire::test(ProjectFinance::class, ['projectId' => $project->id])->assertDontSee(__('finance.completion.no_clearance'))->assertDontSee(__('finance.completion.no_paper'));
    }

    public function test_files_that_are_not_allowed_are_refused(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $type = (string) $this->type('Certificates');
        $panel = fn () => Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->set('uploadType', $type);

        $panel()->set('files', [UploadedFile::fake()->createWithContent('setup.exe', 'MZ...')])->call('saveFiles')->assertHasErrors('files');
        // A program renamed to .jpg: the content is checked, not only the name.
        $panel()->set('files', [UploadedFile::fake()->createWithContent('photo.jpg', "MZ\x90\x00 not an image")])->call('saveFiles')->assertHasErrors('files');
        $panel()->set('files', [UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf')])->call('saveFiles')->assertHasErrors('files');
        // No type chosen, or the personal photo type (set only from the person page, as in the desktop).
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->set('files', [$this->png()])->call('saveFiles')->assertHasErrors('uploadType');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->set('uploadType', (string) $this->type('Profile'))->set('files', [$this->png()])->call('saveFiles')->assertHasErrors('uploadType');
        $this->assertSame(0, DB::table('attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_each_role_sees_only_its_categories(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        [$id] = $this->upload('project', $project->id, $this->type('Trust Deed'), [$this->pdf('سند.pdf')]);

        // Financial: only financial papers; the legal paper is hidden and its link does not exist for this account.
        $this->as('role.financial');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])
            ->assertDontSee('سند.pdf')->assertSee('إيصال')->assertDontSee('عقد آجار');
        $this->get('/ar/attachments/'.$id)->assertNotFound();
        [$receipt] = $this->upload('project', $project->id, $this->type('Reciept'), [$this->png('إيصال 1.png')]);
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->call('delete', $id)->assertNotFound();
        $this->assertNull(DB::table('attachments')->find($id)->deleted_at);

        // Legal: the legal paper, not the receipt.
        $this->as('role.legal');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertSee('سند.pdf')->assertDontSee('إيصال 1.png');
        $this->get('/ar/attachments/'.$receipt)->assertNotFound();

        // Guest and media: no attachments at all (the desktop refused them), not even the page.
        foreach (['role.guest', 'role.media'] as $who) {
            $this->as($who);
            Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertDontSee('سند.pdf')->assertDontSee(__('attachments.panel'));
            $this->get('/ar/attachments/'.$id)->assertNotFound();
            $this->get('/ar/attachments')->assertForbidden();
        }

        // Owner decision (21 Nov 2026): the administrator sees every category, financial included.
        $this->as('role.administrator');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertSee('سند.pdf')->assertSee('إيصال 1.png');
        $this->get('/ar/attachments/'.$receipt)->assertOk();
        $this->get('/ar/attachments/'.$id)->assertOk();
    }

    public function test_another_city_cannot_open_or_upload(): void
    {
        $this->as('role.data-entry');
        $project = $this->project('ALP');
        [$id] = $this->upload('project', $project->id, $this->type('Certificates'), [$this->pdf()]);

        $this->damascusOnly('data-entry');
        $this->get('/ar/attachments/'.$id)->assertNotFound();
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertNotFound();
        Livewire::test(AttachmentsIndex::class)->assertDontSee('contract.pdf');
    }

    public function test_delete_is_permanent_and_kept_in_the_log(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        [$id] = $this->upload('project', $project->id, $this->type('Contracts and Approvals'), [$this->pdf('عقد.pdf')]);
        $stored = DB::table('attachments')->where('id', $id)->value('stored_path');

        // The button asks first, since the delete cannot be undone (owner decision, 21 Nov 2026).
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertSeeHtml('wire:confirm="'.e(__('attachments.confirm_delete')).'"')
            ->call('delete', $id)->assertSee(__('attachments.deleted'))->assertDontSee('عقد.pdf');
        $this->assertNull(DB::table('attachments')->find($id), 'the row is gone, as in the desktop');
        Storage::disk('local')->assertMissing($stored);
        $this->get('/ar/attachments/'.$id)->assertNotFound();
        $event = DB::table('account_audit_events')->where('event_type', 'attachments.deleted')->first();
        $this->assertSame('attachment:'.$id, $event->decision_locator);
        $this->assertStringContainsString('عقد.pdf', $event->details);
        $this->assertStringContainsString('أوراق قانونية - Legal', $event->details);
        // The audit page lists the action in words, linked to the project.
        $this->as('role.administrator');
        $this->get('/ar/admin/audit?area=attachments')->assertOk()->assertSee('حذف مرفق')->assertSee('رفع مرفق');
    }

    public function test_person_photo_is_set_replaced_and_kept_out_of_the_list(): void
    {
        $this->as('role.data-entry');
        $person = DB::table('people')->where('city_id', $this->city('HMS'))->orderBy('id')->first();
        $this->get('/ar/people/'.$person->id)->assertOk()->assertSeeLivewire(AttachmentsPanel::class)->assertSee(__('attachments.photo'));

        Livewire::test(AttachmentsPanel::class, ['owner' => 'person', 'ownerId' => $person->id])->set('photo', $this->png('me.png'))->assertHasNoErrors()->assertSee(__('attachments.photo_saved'));
        $first = (int) DB::table('attachments')->where('person_id', $person->id)->value('id');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'person', 'ownerId' => $person->id])->set('photo', $this->png('me-2024.png'))->assertHasNoErrors();
        $photos = DB::table('attachments')->where('person_id', $person->id)->where('attachment_type_id', $this->type('Profile'))->orderBy('id')->get();
        $this->assertCount(2, $photos);
        $this->assertNotNull($photos[0]->deleted_at, 'the earlier photo is hidden');
        $this->assertNull($photos[1]->deleted_at);
        // The photo is shown on its own, not in the attachments list; a PDF is refused as a photo.
        Livewire::test(AttachmentsPanel::class, ['owner' => 'person', 'ownerId' => $person->id])
            ->assertSee(route('attachments.file', ['locale' => 'ar', 'attachment' => $photos[1]->id]))->assertDontSee('me-2024.png')
            ->set('photo', $this->pdf())->assertHasErrors('photo');
        $this->get('/ar/attachments/'.$first)->assertNotFound();

        // Legal may see the person, but not personal documents or the photo.
        $this->as('role.legal');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'person', 'ownerId' => $person->id])->assertDontSee(__('attachments.photo'))
            ->set('photo', $this->png())->assertForbidden();
    }

    public function test_imported_desktop_files_are_listed_until_moved(): void
    {
        $project = $this->project('DAM');
        $now = now();
        $base = ['city_id' => $project->city_id, 'project_id' => $project->id, 'attachment_type_id' => $this->type('Invoice'), 'legacy_source' => 'image', 'created_at' => $now, 'updated_at' => $now];
        $ftp = DB::table('attachments')->insertGetId($base + ['legacy_id' => 501, 'original_name' => '12_img20190101_فاتورة.jpg', 'stored_path' => 'ftp/damascus/12_img20190101_فاتورة.jpg', 'extension' => 'jpg']);
        $escape = DB::table('attachments')->insertGetId($base + ['legacy_id' => 502, 'original_name' => 'x.jpg', 'stored_path' => '../../.env', 'extension' => 'jpg']);

        $this->as('role.financial');
        Livewire::test(AttachmentsPanel::class, ['owner' => 'project', 'ownerId' => $project->id])->assertSee('12_img20190101_فاتورة.jpg')->assertSee(__('attachments.not_moved'));
        $this->get('/ar/attachments/'.$ftp)->assertNotFound();
        $this->get('/ar/attachments/'.$escape)->assertNotFound();

        // Once the migration copies the file under the same path, it opens.
        Storage::disk('local')->put('ftp/damascus/12_img20190101_فاتورة.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");
        $this->assertSame('image/jpeg', $this->get('/ar/attachments/'.$ftp)->assertOk()->headers->get('Content-Type'));
    }

    public function test_attachments_page_searches_across_permitted_cities(): void
    {
        $this->as('role.data-entry');
        $alp = $this->project('ALP');
        $lat = $this->project('LAT');
        $this->upload('project', $alp->id, $this->type('Certificates'), [$this->pdf('شهادة حلب.pdf')]);
        $this->upload('project', $lat->id, $this->type('Rent'), [$this->pdf('آجار اللاذقية.pdf')]);

        $this->get('/ar/attachments')->assertOk()->assertSeeLivewire(AttachmentsIndex::class);
        Livewire::test(AttachmentsIndex::class)->assertSee('شهادة حلب.pdf')->assertSee('آجار اللاذقية.pdf')
            ->set('search', 'حلب')->assertSee('شهادة حلب.pdf')->assertDontSee('آجار اللاذقية.pdf')
            ->set('search', '')->set('category', 'أوراق قانونية - Legal')->assertSee('آجار اللاذقية.pdf')->assertDontSee('شهادة حلب.pdf')
            ->set('category', '')->call('toggleCity', $this->city('ALP'))->assertSee('شهادة حلب.pdf')->assertDontSee('آجار اللاذقية.pdf');
        Livewire::test(AttachmentsIndex::class)->set('search', (string) $lat->project_number)->assertSee('آجار اللاذقية.pdf');

        $this->as('role.financial');
        Livewire::test(AttachmentsIndex::class)->assertDontSee('شهادة حلب.pdf')->assertDontSee('آجار اللاذقية.pdf');
    }

    /** X7 T10b: the list bar: tabs = the categories the account may open (with counts), multi-choice filters, one Excel export of names only. */
    public function test_attachments_list_bar_tabs_filters_and_export_follow_the_grants(): void
    {
        $this->as('role.administrator');
        $alp = $this->project('ALP');
        $lat = $this->project('LAT');
        $this->upload('project', $alp->id, $this->type('Certificates'), [$this->pdf('شهادة حلب.pdf')]);
        $this->upload('project', $lat->id, $this->type('Rent'), [$this->pdf('آجار اللاذقية.pdf')]);
        $legal = 'أوراق قانونية - Legal';

        $list = Livewire::test(AttachmentsIndex::class);
        $tabs = collect($list->viewData('listBar')['tabs'])->keyBy('key');
        $this->assertSame(2, $tabs['all']['count']);
        $this->assertSame(1, $tabs[$legal]['count']);
        $this->assertSame(count(app(AttachmentService::class)->categoryOptions(auth()->user())) + 1, $tabs->count());
        // A tab click narrows the list; a second click shows everything again.
        $list->call('selectTab', $legal)->assertSee('آجار اللاذقية.pdf')->assertDontSee('شهادة حلب.pdf')->assertSet('category', $legal);
        $list->call('selectTab', $legal)->assertSee('شهادة حلب.pdf')->assertSet('category', '');
        // A multi-choice filter (attachment type) and a chip for it; a value that is not offered is ignored.
        $list->call('togglePick', 'types', (string) $this->type('Rent'))->assertSee('آجار اللاذقية.pdf')->assertDontSee('شهادة حلب.pdf');
        $this->assertCount(1, $list->viewData('listBar')['chips']);
        $list->call('togglePick', 'types', '999999')->assertSee('آجار اللاذقية.pdf')->call('removeFilter', 'types')->assertSee('شهادة حلب.pdf');
        $list->call('togglePick', 'owners', 'person')->assertDontSee('شهادة حلب.pdf')->call('clearFilters')->assertSee('شهادة حلب.pdf');

        // The export holds exactly the rows the screen shows, as names and details only (never file contents), through a single-use token.
        $list->set('search', 'حلب')->call('exportTable', 'xlsx');
        $url = $list->effects['redirect'];
        $this->assertStringNotContainsString('q=', $url);
        $csv = $this->get($url.'&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('شهادة حلب.pdf', $csv);
        $this->assertStringNotContainsString('آجار اللاذقية.pdf', $csv);
        $this->assertStringNotContainsString('%PDF', $csv);
        $this->get($url)->assertNotFound();
        $this->get('/ar/attachments/export')->assertNotFound();

        // An account without the category grants of a city sees neither the tab nor the rows nor the export.
        $this->as('role.financial');
        $financial = Livewire::test(AttachmentsIndex::class);
        $this->assertSame(0, $financial->viewData('listBar')['tabs'][0]['count']);
        $financial->assertDontSee('شهادة حلب.pdf')->assertDontSee('آجار اللاذقية.pdf');
    }

    /** X17.3: a title sentence with the count, chips, order and conditions from the column names, one download button at the end of a row. */
    public function test_attachments_title_chips_order_and_the_row_button(): void
    {
        $this->as('role.administrator');
        $this->upload('project', $this->project('ALP')->id, $this->type('Certificates'), [$this->pdf('أ.pdf')]);
        $this->upload('project', $this->project('LAT')->id, $this->type('Rent'), [$this->pdf('ي.pdf')]);
        $this->assertSame(1, substr_count($this->get('/ar/attachments')->assertOk()->getContent(), '<h1'));

        $list = Livewire::test(AttachmentsIndex::class)->assertSee(__('attachments.all_title'))->assertSeeHtml('data-column="type"')->assertDontSeeHtml('hc-col-filters');
        $this->assertSame(2, substr_count($list->html(), 'data-row-action'));
        $first = fn (): bool => strpos($list->html(), 'أ.pdf') < strpos($list->html(), 'ي.pdf');
        $list->call('sortTo', 'name');
        $this->assertTrue($first());
        $list->call('sortTo', '-name');
        $this->assertFalse($first());

        $rent = (string) $this->type('Rent');
        $list->call('toggleColumnValue', 'types', $rent)->assertSet('types', [$rent])->assertSeeHtml('data-chip="types"')->assertDontSee('أ.pdf')->assertDontSee(__('attachments.all_title'));
        $list->call('toggleColumnValue', 'types', '999999')->assertSet('types', [$rent]);
        $list->call('setColumnFilter', 'types')->assertSet('types', [])->assertDontSeeHtml('data-chip=')->assertSee('أ.pdf')->assertSee(__('attachments.all_title'));
        $list->call('toggleColumnValue', 'city', (string) $this->city('LAT'))->assertDontSee('أ.pdf')->call('clearFilters')->assertSee('أ.pdf');

        // A role without these categories has no row and so no button.
        $this->as('role.financial');
        Livewire::test(AttachmentsIndex::class)->assertDontSeeHtml('data-row-action');
    }

    /** X7 T11b: «اسأل» on the attachments list (owner filter, category tab, city by name or code). */
    public function test_ask_in_words_sets_filters_tab_and_city(): void
    {
        $this->as('role.administrator');
        $alp = $this->project('ALP');
        $this->upload('project', $alp->id, $this->type('Certificates'), [$this->pdf('شهادة حلب.pdf')]);

        Livewire::test(AttachmentsIndex::class)->assertSeeHtml('data-ask="search"')
            ->set('search', __('attachments.owner_person').' ALP')->call('askSearch')
            ->assertSet('owners', ['person'])->assertSet('cities', [$this->city('ALP')])->assertSet('search', '')->assertSee(__('hc.list_bar.ask_understood'));
        Livewire::test(AttachmentsIndex::class)->set('search', 'أوراق قانونية')->call('askSearch')->assertSet('category', 'أوراق قانونية - Legal');
        Livewire::test(AttachmentsIndex::class)->set('search', 'qqzzx')->call('askSearch')->assertSet('owners', [])->assertSet('search', 'qqzzx')->assertSee(__('hc.list_bar.ask_nothing'));
    }
}
