<?php

namespace Tests\Feature;

use App\Livewire\DeskPin;
use App\Livewire\MyDesk;
use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** X11: each account arranges its own desk, and a stored layout never shows what the account may not read. */
class MyDeskArrangementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** @return list<string> */
    private function shown(WebAccount $account): array
    {
        return array_column(array_filter(app(DeskArrangement::class)->layout($account), fn ($item) => ! $item['hidden']), 'key');
    }

    public function test_the_state_changes_card_lists_the_last_week_only(): void
    {
        $this->as('administrator');
        DB::table('project_state_history')->update(['changed_on' => now()->subDays(30)->toDateString()]);
        // Through the page: its middleware sets the account's cities.
        $this->get('/ar')->assertOk()->assertSee(__('desk.card.states'))->assertSee(__('desk.states_empty', ['days' => 7]));
        $row = DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->first();
        DB::table('project_state_history')->where('id', $row->id)->update(['changed_on' => now()->toDateString(),
            'project_state_id' => DB::table('project_states')->where('name_en', 'Accepted')->value('id')]);
        $this->get('/ar')->assertDontSee(__('desk.states_empty', ['days' => 7]))->assertSee('wire:key="state-'.$row->project_id.'"', false);
    }

    public function test_hiding_moving_and_presets_are_saved_per_account(): void
    {
        $other = WebAccount::where('username', 'role.financial')->firstOrFail();
        $me = $this->as('administrator');
        $this->assertSame(DeskArrangement::CARDS, $this->shown($me));
        $this->assertSame(0, DB::table('desk_layouts')->count(), 'nothing is written before the first change');

        $page = Livewire::test(MyDesk::class)->call('edit')->assertSeeHtml('data-desk-preset="work"')
            ->call('hide', 'cities')->assertSeeHtml('data-desk-show="cities"')->assertDontSee(__('hc.collected'))
            ->call('move', 'facts', -1);
        $this->assertSame(['waiting', 'facts', 'states', 'files', 'agenda', 'recent'], $this->shown($me));
        $this->assertSame(DeskArrangement::CARDS, $this->shown($other));

        $page->call('reorder', ['recent', 'waiting', 'nonsense', 'facts']);
        $this->assertSame(['recent', 'waiting', 'facts', 'states', 'files', 'agenda'], $this->shown($me));

        $page->call('preset', 'numbers');
        $this->assertSame(['facts', 'cities'], $this->shown($me));
        $page->call('preset', 'unknown')->call('resetLayout');
        $this->assertSame(DeskArrangement::CARDS, $this->shown($me));
    }

    public function test_a_followed_project_shows_only_while_the_account_may_read_it(): void
    {
        $me = $this->as('administrator');
        [$a, $b] = DB::table('cities')->orderBy('id')->pluck('id')->all();
        $project = (int) DB::table('projects')->where('city_id', $b)->whereNull('deleted_at')->value('id');

        $this->get("/ar/projects/{$project}")->assertOk()->assertSee('data-desk-pin', false);
        Livewire::test(DeskPin::class, ['projectId' => $project])->call('toggle')->assertSee(__('desk.pinned'));
        $this->assertContains("project:{$project}", $this->shown($me));
        Livewire::test(MyDesk::class)->assertSeeHtml('data-desk-project="'.$project.'"');

        DB::table('account_city_capabilities')->where('account_id', $me->id)->where('city_id', $b)->update(['revoked_at' => now()]);
        $this->assertNotContains("project:{$project}", $this->shown($me));
        Livewire::test(MyDesk::class)->assertDontSeeHtml('data-desk-project=');
        $this->assertFalse(app(DeskArrangement::class)->togglePin($me, (int) DB::table('projects')->where('city_id', $b)->orderByDesc('id')->value('id')));
    }

    public function test_the_desk_holds_a_limited_number_of_projects_and_reset_keeps_them(): void
    {
        $me = $this->as('administrator');
        $arrangement = app(DeskArrangement::class);
        $ids = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(DeskArrangement::MAX_PINS + 1)->pluck('id')->all();
        foreach (array_slice($ids, 0, DeskArrangement::MAX_PINS) as $id) {
            $this->assertTrue($arrangement->togglePin($me, (int) $id));
        }
        $this->assertFalse($arrangement->togglePin($me, (int) end($ids)));
        $arrangement->reset($me);
        $this->assertCount(DeskArrangement::MAX_PINS, array_filter($this->shown($me), fn ($key) => str_starts_with($key, 'project:')));
    }
}
