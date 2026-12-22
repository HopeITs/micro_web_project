<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Support\ReadyReports;
use App\Support\Sections;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** X16 M4: the ready reports tab of a section lists only what the account reads. */
class ReadyReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    public function test_each_section_has_its_tab_and_page_for_an_account_that_reads_its_sources(): void
    {
        $admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        foreach (array_keys(ReadyReports::SOURCES) as $section) {
            $this->assertNotEmpty(ReadyReports::for($section, $admin), $section);
            $this->assertContains('ready', array_column(Sections::tabs($section, $admin), 'key'), $section);
            $this->actingAs($admin)->get("/ar/ready/{$section}")->assertOk()->assertSee('data-ready-report', false);
        }
    }

    public function test_an_account_without_the_sources_gets_neither_tab_nor_page(): void
    {
        $guest = WebAccount::where('username', 'role.guest')->firstOrFail();
        $this->assertSame([], ReadyReports::for('finance', $guest));
        $this->assertNotContains('ready', array_column(Sections::tabs('finance', $guest), 'key'));
        $this->actingAs($guest)->get('/ar/ready/finance')->assertNotFound();
        $this->actingAs($guest)->get('/ar/ready/nothing')->assertNotFound();
    }
}
