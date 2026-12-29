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

/** X11: what each account pinned to its home page; a stored layout never shows what the account may not read. */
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

    /** The cards are gone from the page (X17.1.4), but the stored arrangement keeps them, per account. */
    public function test_a_stored_arrangement_keeps_its_cards_and_opening_the_page_writes_nothing(): void
    {
        $other = WebAccount::where('username', 'role.financial')->firstOrFail();
        $me = $this->as('administrator');
        $this->assertSame(DeskArrangement::CARDS, $this->shown($me));
        $this->get('/ar')->assertOk();
        $this->assertSame(0, DB::table('desk_layouts')->count(), 'nothing is written before the first change');

        $project = (int) DB::table('projects')->whereNull('deleted_at')->value('id');
        DB::table('desk_layouts')->insert(['account_id' => $me->id, 'layout' => json_encode([['key' => 'recent', 'hidden' => false], ['key' => 'waiting', 'hidden' => false], ['key' => 'cities', 'hidden' => true]]),
            'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(app(DeskArrangement::class)->togglePin($me, $project));
        $this->assertSame(['recent', "project:{$project}", 'waiting', 'states', 'facts', 'files', 'agenda'], $this->shown($me));
        $this->assertSame(DeskArrangement::CARDS, $this->shown($other));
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

    public function test_the_desk_holds_a_limited_number_of_projects(): void
    {
        $me = $this->as('administrator');
        $arrangement = app(DeskArrangement::class);
        $ids = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(DeskArrangement::MAX_PINS + 1)->pluck('id')->all();
        foreach (array_slice($ids, 0, DeskArrangement::MAX_PINS) as $id) {
            $this->assertTrue($arrangement->togglePin($me, (int) $id));
        }
        $this->assertFalse($arrangement->togglePin($me, (int) end($ids)));
        $this->assertCount(DeskArrangement::MAX_PINS, array_filter($this->shown($me), fn ($key) => str_starts_with($key, 'project:')));
    }
}
