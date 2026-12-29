<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Support\Datasets\ProjectsDataset;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** X7 T1c: the six-dot mini path beside the state chip in project lists. */
class MiniPathTest extends TestCase
{
    use RefreshDatabase;

    /** state => [filled, current, hollow, mode class, stage number, stage key] */
    private const CASES = [
        'On Hold' => [0, 1, 5, 'now', 1, 'intake'],
        'Waiting' => [0, 1, 5, 'now', 1, 'intake'],
        'Under Review' => [1, 1, 4, 'now', 2, 'assessment'],
        'Delayed' => [2, 1, 3, 'paused', 3, 'decision'],
        'Rejected' => [2, 1, 3, 'stopped', 3, 'decision'],
        'Accepted' => [3, 1, 2, 'now', 4, 'funding'],
        'Financed' => [4, 1, 1, 'now', 5, 'followup'],
        'Canceled' => [4, 1, 1, 'stopped', 5, 'followup'],
        'Finished' => [6, 0, 0, 'complete', 6, 'closing'],
        'Closed' => [6, 0, 0, 'complete', 6, 'closing'],
    ];

    public function test_every_state_draws_its_dots_and_text_alternative_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach (self::CASES as $state => [$done, $here, $todo, $mode, $n, $stage]) {
                $html = Blade::render('<x-hc.mini-path :state="$s"/>', ['s' => $state]);
                $this->assertSame(6, substr_count($html, '<i '), $state);
                $this->assertSame($done, substr_count($html, 'is-done'), "$state filled");
                $this->assertSame($here, substr_count($html, 'is-here'), "$state current");
                $this->assertSame($todo, substr_count($html, 'is-todo'), "$state hollow");
                $this->assertStringContainsString('hc-mini-path is-'.$mode, $html);
                $this->assertStringContainsString('aria-hidden="true"', $html);
                $this->assertStringContainsString(__('hc.path_mini', ['n' => $n, 'total' => 6, 'stage' => __('hc.path_'.$stage)]), html_entity_decode($html), "$state $locale");
            }
        }
        app()->setLocale('en');
        $this->assertStringContainsString('Stage 3 of 6: Decision (paused)', html_entity_decode(Blade::render('<x-hc.mini-path state="Delayed"/>')));
    }

    public function test_a_withdrawal_stops_where_it_was_and_without_history_claims_no_stage(): void
    {
        app()->setLocale('en');
        $with = Blade::render('<x-hc.mini-path state="Withdrew" :earlier="[\'On Hold\', \'Under Review\']"/>');
        $this->assertStringContainsString('is-withdrawn', $with);
        $this->assertSame(1, substr_count($with, 'is-done'));
        $this->assertSame(1, substr_count($with, 'is-here'));
        $without = Blade::render('<x-hc.mini-path state="Withdrew"/>');
        $this->assertSame(6, substr_count($without, 'is-todo'));
        $this->assertStringContainsString('the beneficiary withdrew here', $without);
    }

    public function test_an_unknown_state_draws_nothing(): void
    {
        $this->assertSame('', trim(Blade::render('<x-hc.mini-path :state="null"/>')));
        $this->assertSame('', trim(Blade::render('<x-hc.mini-path state="Nope"/>')));
    }

    public function test_the_data_page_projects_list_names_the_state_with_its_icon_and_the_export_text_is_unchanged(): void
    {
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('en');
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        $html = $this->get('/en/explore')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="hc-l-state [^"]*"\s+data-state="[A-Za-z ]+"\s*>.*?<svg data-icon=#s', $html);
        $field = (new ProjectsDataset)->field('state');
        $cell = $field->cell((object) ['col_state' => 'Waiting', 'row_state_en' => 'Waiting']);
        $this->assertSame('Waiting', $cell['export']);
        $this->assertSame('Waiting', $cell['state_en']);
    }
}
