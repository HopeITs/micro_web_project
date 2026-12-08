<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** AccountAccess remembers grants within a request: it must read once, and never answer with a permission that was taken away. */
class AccountAccessMemoTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $account;

    private AccountAccess $access;

    private int $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->account = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->access = app(AccountAccess::class);
        $this->city = (int) $this->access->cities($this->account)->first()->id;
    }

    public function test_repeated_questions_read_the_database_once(): void
    {
        AccountAccess::forget();
        DB::enableQueryLog();
        foreach (AccountAccess::CAPABILITIES as $capability) {
            $this->access->cities($this->account, $capability);
            $this->access->check($this->account, $this->city, $capability);
        }

        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_a_revoked_grant_and_a_disabled_account_are_seen_at_once(): void
    {
        $this->assertTrue($this->access->check($this->account, $this->city, 'people.view'));

        DB::table('account_city_capabilities')->where('account_id', $this->account->id)->where('capability', 'people.view')->update(['revoked_at' => now()]);
        $this->assertFalse($this->access->check($this->account, $this->city, 'people.view'));
        $this->assertTrue($this->access->active($this->account));

        DB::table('web_accounts')->where('id', $this->account->id)->update(['disabled_at' => now()]);
        $this->assertFalse($this->access->active($this->account));
        $this->assertTrue($this->access->cities($this->account)->isEmpty());
    }

    public function test_a_check_inside_a_new_transaction_reads_again(): void
    {
        $this->access->active($this->account);
        DB::enableQueryLog();

        DB::transaction(fn () => $this->access->active($this->account));

        $this->assertNotEmpty(DB::getQueryLog());
    }
}
