<?php

namespace Tests\Feature;

use App\Services\AccessRoles;
use App\Services\AuthenticateAccount;
use App\Services\Staff\AccountUnifier;
use Database\Seeders\CitiesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** One account per person, named as on the desktop (owner decision, 3 Dec 2026). Invented names only. */
class AccountUnificationTest extends TestCase
{
    use RefreshDatabase;

    private const DECISION = 'transfer:synthetic';

    private string $dir;

    /** @var array<string, string> one desktop hash per password, so the slow PBKDF2 runs once per value */
    private static array $hashes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CitiesSeeder::class);
        $this->dir = sys_get_temp_dir().'/unify-test-'.Str::random(8);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function hash(string $password): string
    {
        if (! isset(self::$hashes[$password])) {
            $salt = random_bytes(16);
            self::$hashes[$password] = base64_encode($salt.hash_pbkdf2('sha256', $password, $salt, 100_000, 32, true));
        }

        return self::$hashes[$password];
    }

    /** A desktop user as unified:transfer writes it: staff row, disabled account `<city>.<slug>`, link, roles and capabilities. */
    private function staff(string $code, int $legacyId, string $name, array $roles = ['data-entry'], bool $inService = true, ?string $email = null, string $password = 'desk-pass-1'): int
    {
        $city = $this->city($code);
        $now = now('UTC')->format('Y-m-d H:i:s');
        $staff = DB::table('legacy_staff_users')->insertGetId(['city_id' => $city, 'legacy_user_id' => $legacyId, 'username' => $name, 'email' => $email,
            'password_hash' => $this->hash($password), 'legacy_role_id' => $inService ? 2 : 6, 'is_visitor' => false, 'is_me' => false, 'is_communication' => false,
            'is_cashier' => false, 'disabled_at' => $inService ? null : $now, 'created_at' => $now, 'updated_at' => $now]);
        $base = strtolower($code).'.'.(Str::slug($name, '.') ?: 'user'.$legacyId);
        $username = $base;
        for ($i = 2; DB::table('web_accounts')->where('username', $username)->exists(); $i++) {
            $username = $base.$i;
        }
        $account = DB::table('web_accounts')->insertGetId(['username' => $username, 'email' => null, 'password_hash' => null, 'password_changed_at' => null,
            'credential_legacy_user_id' => $staff, 'disabled_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('account_legacy_links')->insert(['account_id' => $account, 'city_id' => $city, 'legacy_staff_user_id' => $staff, 'decision_locator' => self::DECISION, 'reviewed_at' => $now, 'revoked_at' => null]);
        foreach ($inService ? $roles : [] as $role) {
            DB::table('account_city_roles')->insert(['account_id' => $account, 'city_id' => $city, 'role' => $role, 'decision_locator' => self::DECISION, 'assigned_at' => $now, 'revoked_at' => null]);
            foreach (AccessRoles::ROLES[$role] as $cap) {
                DB::table('account_city_capabilities')->insertOrIgnore(['account_id' => $account, 'city_id' => $city, 'capability' => $cap, 'decision_locator' => self::DECISION, 'granted_at' => $now, 'revoked_at' => null]);
            }
        }

        return $account;
    }

    private function accountOf(string $code, int $legacyId): ?object
    {
        return DB::table('web_accounts as a')->join('account_legacy_links as l', 'l.account_id', '=', 'a.id')->join('legacy_staff_users as u', 'u.id', '=', 'l.legacy_staff_user_id')
            ->where('u.city_id', $this->city($code))->where('u.legacy_user_id', $legacyId)->first(['a.*']);
    }

    /** @return list<string> */
    private function roles(int $account, string $code): array
    {
        return DB::table('account_city_roles')->where('account_id', $account)->where('city_id', $this->city($code))->whereNull('revoked_at')->orderBy('role')->pluck('role')->all();
    }

    private function capabilities(int $account, string $code): int
    {
        return DB::table('account_city_capabilities')->where('account_id', $account)->where('city_id', $this->city($code))->whereNull('revoked_at')->count();
    }

    /** Writes the review list, lets the test fill the answers row by row and saves it back in the same format. */
    private function decide(callable $answer): string
    {
        $review = $this->dir.'/review.csv';
        $this->artisan('accounts:unify-desktop-names', ['--review' => $review])->assertExitCode(0);
        $raw = file_get_contents($review);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $raw);
        $handle = fopen($review, 'rb');
        $header = fgetcsv($handle, null, ',', '"', '');
        $header[0] = substr($header[0], 3);
        $this->assertSame(AccountUnifier::COLUMNS, $header);
        $out = fopen($path = $this->dir.'/decisions.csv', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, AccountUnifier::COLUMNS, ',', '"', '', "\r\n");
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine(AccountUnifier::COLUMNS, $cells);
            [$same, $roles] = $answer($row) + [1 => ''];
            $cells[9] = $same;
            $cells[10] = $roles;
            fputcsv($out, $cells, ',', '"', '', "\r\n");
        }
        fclose($handle);
        fclose($out);

        return $path;
    }

    private function apply(string $decisions, bool $apply = true, int $exit = 0)
    {
        return $this->artisan('accounts:unify-desktop-names', ['--decisions' => $decisions] + ($apply ? ['--apply' => true] : []))->assertExitCode($exit);
    }

    private function snapshot(): array
    {
        return array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            ['web_accounts' => 'web_accounts', 'account_legacy_links' => 'account_legacy_links', 'account_city_roles' => 'account_city_roles', 'account_city_capabilities' => 'account_city_capabilities', 'account_city_tasks' => 'account_city_tasks', 'legacy_staff_users' => 'legacy_staff_users']);
    }

    public function test_a_single_city_user_gets_the_desktop_name_with_its_letter_case(): void
    {
        $id = $this->staff('DAM', 4, '  Nour Sample ');
        $this->apply($this->decide(fn () => ['']));
        $this->assertSame('Nour Sample', DB::table('web_accounts')->where('id', $id)->value('username'));
        $this->assertSame(1, DB::table('account_audit_events')->where('subject_account_id', $id)->where('event_type', 'account.provisioned')
            ->where('decision_locator', AccountUnifier::DECISION)->count());
    }

    public function test_three_cities_marked_yes_become_one_account_with_links_grants_and_references_moved(): void
    {
        $alp = $this->staff('ALP', 3, 'Rami Test', ['data-entry']);
        $dam = $this->staff('DAM', 8, 'Rami Test', ['data-entry']);
        $hms = $this->staff('HMS', 2, 'Rami Test', ['data-entry']);
        $before = DB::table('legacy_staff_users')->orderBy('id')->get(['id', 'password_hash', 'username', 'email', 'disabled_at'])->all();
        $task = DB::table('task_definitions')->insertGetId(['name_ar' => 'مهمة', 'sort_order' => 1, 'is_active' => true]);
        DB::table('account_city_tasks')->insert(['account_id' => $dam, 'city_id' => $this->city('DAM'), 'task_definition_id' => $task, 'assigned_at' => now(), 'revoked_at' => null]);
        DB::table('account_audit_events')->insert(['actor_account_id' => $hms, 'subject_account_id' => $hms, 'event_type' => 'login.denied', 'outcome' => 'denied', 'occurred_at' => now()]);

        $this->apply($this->decide(fn () => ['yes']));

        $this->assertSame(1, DB::table('web_accounts')->count());
        $this->assertSame(0, DB::table('web_accounts')->whereIn('id', [$dam, $hms])->count());
        $account = DB::table('web_accounts')->where('id', $alp)->first();
        $this->assertSame('Rami Test', $account->username);
        $this->assertSame(3, DB::table('account_legacy_links')->where('account_id', $alp)->count());
        foreach (['ALP', 'DAM', 'HMS'] as $code) {
            $this->assertSame(['data-entry'], $this->roles($alp, $code));
            $this->assertSame(count(AccessRoles::ROLES['data-entry']), $this->capabilities($alp, $code));
        }
        $this->assertSame(1, DB::table('account_city_tasks')->where('account_id', $alp)->count());
        $this->assertSame(1, DB::table('account_audit_events')->where('actor_account_id', $alp)->where('event_type', 'login.denied')->count());
        $this->assertNotNull($account->disabled_at, 'enabling stays a separate step');
        $this->assertEquals($before, DB::table('legacy_staff_users')->orderBy('id')->get(['id', 'password_hash', 'username', 'email', 'disabled_at'])->all());
    }

    public function test_rows_marked_no_stay_separate_accounts_with_a_city_prefix(): void
    {
        $alp = $this->staff('ALP', 3, 'Sami One');
        $dam = $this->staff('DAM', 3, 'sami one');
        $hms = $this->staff('HMS', 3, 'Sami One');
        $this->apply($this->decide(fn ($r) => [$r['city'] === 'DAM' ? 'no' : 'yes']));

        $this->assertSame('Sami One', DB::table('web_accounts')->where('id', $alp)->value('username'));
        $this->assertSame('DAM.sami one', DB::table('web_accounts')->where('id', $dam)->value('username'));
        $this->assertNull(DB::table('web_accounts')->where('id', $hms)->first());
        $this->assertSame(1, DB::table('account_legacy_links')->where('account_id', $dam)->count());
    }

    public function test_an_out_of_service_answer_removes_that_city_and_a_role_answer_applies_everywhere(): void
    {
        $alp = $this->staff('ALP', 1, 'Lina Demo', ['data-entry']);
        $this->staff('DAM', 1, 'Lina Demo', ['guest']);
        $this->staff('WAD', 1, 'Lina Demo', ['financial']);
        $this->apply($this->decide(fn ($r) => ['yes', match ($r['city']) {
            'WAD' => 'out of service', 'ALP' => 'guest', default => ''
        }]));

        $this->assertSame(['guest'], $this->roles($alp, 'ALP'));
        $this->assertSame(['guest'], $this->roles($alp, 'DAM'));
        $this->assertSame(count(AccessRoles::ROLES['guest']), $this->capabilities($alp, 'ALP'));
        $this->assertSame([], $this->roles($alp, 'WAD'));
        $this->assertSame(0, $this->capabilities($alp, 'WAD'));
        $this->assertGreaterThan(0, DB::table('account_city_roles')->where('account_id', $alp)->whereNotNull('revoked_at')->count(), 'revoked, not deleted');
    }

    public function test_a_person_out_of_service_everywhere_is_disabled_with_no_grants(): void
    {
        $alp = $this->staff('ALP', 1, 'Old Demo');
        $this->staff('DAM', 1, 'Old Demo');
        DB::table('web_accounts')->update(['disabled_at' => null]);
        $this->apply($this->decide(fn () => ['yes', 'out of service']));
        $this->assertNotNull(DB::table('web_accounts')->where('id', $alp)->value('disabled_at'));
        $this->assertSame(0, DB::table('account_city_capabilities')->where('account_id', $alp)->whereNull('revoked_at')->count());
    }

    public function test_different_roles_without_an_answer_are_kept_per_city_and_reported(): void
    {
        $alp = $this->staff('ALP', 1, 'Maya Demo', ['data-entry']);
        $this->staff('DAM', 1, 'Maya Demo', ['financial']);
        $this->apply($this->decide(fn () => ['yes']))->expectsOutputToContain('roles left per city, owner did not choose — 1 (groups 1)');
        $this->assertSame(['data-entry'], $this->roles($alp, 'ALP'));
        $this->assertSame(['financial'], $this->roles($alp, 'DAM'));
    }

    public function test_a_missing_answer_or_a_file_that_does_not_match_stops_without_any_change(): void
    {
        $this->staff('ALP', 1, 'Hadi Demo');
        $this->staff('DAM', 1, 'Hadi Demo');
        $this->staff('HMS', 1, 'Single Demo');
        $snapshot = $this->snapshot();

        $this->apply($this->decide(fn ($r) => [$r['city'] === 'ALP' ? 'yes' : '']), exit: 1)->expectsOutputToContain('no yes/no answer');
        $this->assertEquals($snapshot, $this->snapshot());

        // The database gained a repeated-name row after the owner answered: the file no longer covers it.
        $file = $this->decide(fn () => ['yes']);
        $this->staff('WAD', 9, 'Hadi Demo');
        $snapshot = $this->snapshot();
        $this->apply($file, exit: 1)->expectsOutputToContain('not in the file');
        $this->assertEquals($snapshot, $this->snapshot());

        // A file row that matches nothing in the database.
        $rows = file($file);
        $rows[] = str_replace(['ALP', 'alp.'], ['LAT', 'lat.'], $rows[1]);
        file_put_contents($file, implode('', $rows));
        $this->apply($file, exit: 1)->expectsOutputToContain('do not match the database');
        $this->assertEquals($snapshot, $this->snapshot());
    }

    public function test_a_person_with_two_accounts_already_used_online_is_stopped(): void
    {
        $alp = $this->staff('ALP', 1, 'Used Demo');
        $dam = $this->staff('DAM', 1, 'Used Demo');
        DB::table('web_accounts')->where('id', $alp)->update(['email' => 'a1@hcsyria.org']);
        DB::table('web_accounts')->where('id', $dam)->update(['password_hash' => Hash::make('x-web-pass-1')]);
        $this->apply($this->decide(fn () => ['yes']))->expectsOutputToContain('two or more accounts already used online — 1 (groups 1)');
        $this->assertSame(2, DB::table('web_accounts')->count());
        $this->assertSame('alp.used.demo', DB::table('web_accounts')->where('id', $alp)->value('username'));
    }

    public function test_the_used_account_is_kept_and_enabled_and_a_second_apply_changes_nothing(): void
    {
        $alp = $this->staff('ALP', 1, 'Keep Demo');
        $dam = $this->staff('DAM', 1, 'Keep Demo');
        DB::table('web_accounts')->where('id', $dam)->update(['email' => 'kd@hcsyria.org', 'password_hash' => Hash::make('x-web-pass-1'), 'disabled_at' => null]);
        $file = $this->decide(fn () => ['yes']);
        $this->apply($file);
        $this->assertNull(DB::table('web_accounts')->where('id', $alp)->first());
        $account = DB::table('web_accounts')->where('id', $dam)->first();
        $this->assertSame('Keep Demo', $account->username);
        $this->assertNull($account->disabled_at);
        $this->assertSame(2, DB::table('account_legacy_links')->where('account_id', $dam)->count());

        $snapshot = $this->snapshot();
        $events = DB::table('account_audit_events')->count();
        $this->apply($file)->expectsOutputToContain('Nothing to change');
        $this->assertEquals($snapshot, $this->snapshot());
        $this->assertSame($events, DB::table('account_audit_events')->count());
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $this->staff('ALP', 1, 'Dry Demo');
        $this->staff('DAM', 1, 'Dry Demo');
        $snapshot = $this->snapshot();
        $this->apply($this->decide(fn () => ['yes']), apply: false)->expectsOutputToContain('Dry run');
        $this->assertEquals($snapshot, $this->snapshot());
        $this->assertSame(0, DB::table('account_audit_events')->count());
    }

    public function test_the_review_list_is_read_back_and_pre_fills_answers(): void
    {
        $this->staff('ALP', 1, 'Round Demo');
        $this->staff('DAM', 1, 'ROUND demo');
        $file = $this->decide(fn ($r) => ['yes', $r['city'] === 'ALP' ? 'guest' : '']);
        $this->staff('HMS', 1, 'Round Demo');
        $again = $this->dir.'/again.csv';
        $this->artisan('accounts:unify-desktop-names', ['--review' => $again, '--decisions' => $file])->assertExitCode(0);
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_slice(file($again, FILE_IGNORE_NEW_LINES), 1));
        $byCity = array_column($lines, null, 4);
        $this->assertSame(['yes', 'guest'], [$byCity['ALP'][9], $byCity['ALP'][10]]);
        $this->assertSame('YES', $byCity['DAM'][1], 'spelling differs');
        $this->assertSame(['YES', ''], [$byCity['HMS'][1], $byCity['HMS'][9]]);
        $this->assertStringContainsString('new since the last review', $byCity['HMS'][2]);
    }

    public function test_sign_in_accepts_the_desktop_password_of_any_linked_in_service_city(): void
    {
        $alp = $this->staff('ALP', 1, 'Pass Demo', password: 'alp-pass-1');
        $this->staff('DAM', 1, 'Pass Demo', password: 'dam-pass-1');
        $this->staff('HMS', 1, 'Pass Demo', inService: false, password: 'hms-pass-1');
        $this->apply($this->decide(fn () => ['yes']));
        DB::table('web_accounts')->where('id', $alp)->update(['disabled_at' => null]);
        $auth = app(AuthenticateAccount::class);

        $this->assertNull($auth->attempt('Pass Demo', 'wrong-pass-1'));
        $this->assertNull($auth->attempt('Pass Demo', 'hms-pass-1'), 'an out-of-service row does not sign in');
        $this->assertNull($auth->attempt('pass demo', 'dam-pass-1'), 'the name is matched as written');
        $this->assertSame($alp, $auth->attempt('Pass Demo', 'dam-pass-1')?->id);
        $this->assertStringStartsWith('$argon2id$', (string) DB::table('web_accounts')->where('id', $alp)->value('password_hash'));

        // From now on only the web hash counts.
        $this->assertNull($auth->attempt('Pass Demo', 'alp-pass-1'));
        $this->assertSame($alp, $auth->attempt('Pass Demo', 'dam-pass-1')?->id);
    }
}
