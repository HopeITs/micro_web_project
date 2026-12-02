<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Applications\ApplicationService;
use App\Services\Attachments\AttachmentService;
use App\Services\Reports\ApplicationDetailsExport;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * M4.18 user scenarios: the "all application details" export has one row per project of the applications search with every form field and
 * table as names (no ids), follows the filters and cities, is token based and audited; accounts without reports.export do not get it.
 */
class ApplicationDetailsExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** The file the workspace Downloads give (FullExtract uses the same export), as CSV text, for one city. */
    private function csv(WebAccount $account, int $city): string
    {
        [$headings, $rows] = app(ApplicationDetailsExport::class)->export($account, ['cities' => [$city]]);
        $stream = fopen('php://memory', 'r+');
        fputcsv($stream, $headings);
        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    public function test_the_export_has_one_row_per_project_with_names_and_is_audited(): void
    {
        $admin = $this->as('role.administrator');
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $before = DB::table('account_audit_events')->where('event_type', 'reports.exported')->count();
        $csv = $this->csv($admin, $dam);
        $projects = DB::table('projects')->where('city_id', $dam)->whereNull('deleted_at')->count();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $records = [];
        while (($r = fgetcsv($stream)) !== false) {
            $records[] = $r;
        }
        $this->assertGreaterThan(40, count($records[0]), 'Every form field is a column.');
        $this->assertContains(__('applications.grids.family'), $records[0]);
        $this->assertCount($projects + 1, $records, 'Header plus one row per project of the city.');
        $this->assertSame(array_unique(array_column(array_slice($records, 1), 0)), [DB::table('cities')->where('id', $dam)->value('name_ar')], 'Only the chosen city.');
        $this->assertSame(count($records[0]), count($records[1]));
        $this->assertDoesNotMatchRegularExpression('/\b(project_|_id)\b/', implode(' ', $records[0]), 'Headings are labels, not column names.');
        $this->assertSame($before + 1, DB::table('account_audit_events')->where('event_type', 'reports.exported')->count());
        $event = DB::table('account_audit_events')->where('event_type', 'reports.exported')->latest('id')->first();
        $this->assertStringStartsWith('search:applications-details/rows:', $event->decision_locator);
        $this->assertSame($admin->id, (int) $event->actor_account_id);
    }

    public function test_only_with_the_export_right(): void
    {
        $this->as('role.administrator');
        $this->assertTrue(app(ApplicationDetailsExport::class)->canExport(auth()->user()));

        $this->as('role.guest');
        $this->assertFalse(app(ApplicationDetailsExport::class)->canExport(auth()->user()));
        $this->expectException(HttpException::class);
        app(ApplicationDetailsExport::class)->export(auth()->user(), []);
    }

    public function test_the_photo_column_links_to_the_personal_photo_only_when_there_is_one(): void
    {
        Storage::fake('local');
        $admin = $this->as('role.administrator');
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $link = DB::table('project_applicants as b')->join('projects as p', 'p.id', '=', 'b.project_id')->where('p.city_id', $dam)->where('b.role', ApplicationService::BENEFICIARY)->whereNull('p.deleted_at')->whereNull('b.deleted_at')->orderBy('p.id')->first(['b.person_id']);
        $this->assertNotNull($link);
        $png = UploadedFile::fake()->createWithContent('me.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        app(AttachmentService::class)->setPhoto($admin, (int) $link->person_id, $png);
        $photoId = (int) DB::table('attachments')->where('person_id', $link->person_id)->whereNull('deleted_at')->value('id');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $this->csv($admin, $dam));
        rewind($stream);
        $records = [];
        while (($r = fgetcsv($stream)) !== false) {
            $records[] = $r;
        }
        $col = array_search(__('search.columns.photo'), $records[0], true);
        $this->assertNotFalse($col);
        $links = array_filter(array_column(array_slice($records, 1), $col));
        $this->assertCount(1, $links, 'Only the beneficiary with a photo has a link.');
        $this->assertStringEndsWith('/ar/attachments/'.$photoId, (string) reset($links));
    }
}
