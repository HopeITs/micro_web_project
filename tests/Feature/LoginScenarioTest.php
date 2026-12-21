<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCode;
use App\Mail\PasswordResetLink;
use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Sign-in page user scenarios (21 Nov 2026): institution e-mail login, remember me, forgot password by e-mail, adding a missing e-mail. */
class LoginScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Mail::fake();
    }

    public function test_the_login_page_offers_email_remember_me_forgot_and_show_password(): void
    {
        $this->get('/ar/login')->assertOk()
            ->assertSee('name="login"', false)->assertSee('name@hcsyria.org', false)
            ->assertSee('name="remember"', false)->assertSee(__('hc.remember_me', [], 'ar'))
            ->assertSee('/ar/forgot-password', false)->assertSee('data-password-toggle', false)->assertSee('data-caps-warning', false);
    }

    public function test_staff_sign_in_with_the_institution_email_in_any_letter_case(): void
    {
        $this->post('/ar/login', ['login' => ' Role.Data-Entry@HCSYRIA.org ', 'password' => 'password'])->assertRedirect('/ar');
        $this->assertAuthenticated();
        $this->get('/ar')->assertOk()->assertSee(__('hc.first_login_welcome', [], 'ar'));
    }

    /** Owner decision, 3 Dec 2026: the user name keeps signing in beside the e-mail, whatever its capitals. */
    public function test_an_account_with_an_email_still_signs_in_with_its_user_name_in_any_letter_case(): void
    {
        $this->post('/ar/login', ['login' => 'role.data-entry', 'password' => 'password'])->assertRedirect('/ar');
        $this->assertAuthenticated();
        auth()->logout();

        $this->post('/ar/login', ['login' => ' ROLE.Data-Entry ', 'password' => 'password'])->assertRedirect('/ar');
        $this->assertAuthenticated();
        auth()->logout();

        // A wrong password with the user name gets the generic error only (nothing about the account is revealed).
        $this->from('/ar/login')->post('/ar/login', ['login' => 'Role.Data-Entry', 'password' => 'wrong'])->assertRedirect('/ar/login');
        $this->assertGuest();
        $this->get('/ar/login')->assertSee(__('hc.login_error', [], 'ar'));
    }

    public function test_a_name_that_fits_two_accounts_when_capitals_are_ignored_signs_in_only_as_written(): void
    {
        $twin = DB::table('web_accounts')->where('username', 'role.guest')->first();
        DB::table('web_accounts')->insert(['username' => 'Role.Guest', 'email' => null, 'password_hash' => $twin->password_hash, 'created_at' => $twin->created_at, 'updated_at' => $twin->updated_at]);

        $this->from('/ar/login')->post('/ar/login', ['login' => 'ROLE.GUEST', 'password' => 'password'])->assertRedirect('/ar/login');
        $this->assertGuest();
        $this->post('/ar/login', ['login' => 'role.guest', 'password' => 'password'])->assertRedirect('/ar');
        $this->assertSame((int) $twin->id, (int) auth()->id());
    }

    public function test_an_email_of_another_domain_is_refused_and_its_account_must_add_an_institution_email(): void
    {
        DB::table('web_accounts')->where('username', 'role.guest')->update(['email' => 'role.guest@gmail.com']);
        $this->post('/ar/login', ['login' => 'role.guest@gmail.com', 'password' => 'password'])->assertSessionHasErrors('login');
        $this->assertGuest();

        // Not locked out: the user name still works once and leads to the "add your e-mail" step.
        $this->post('/ar/login', ['login' => 'role.guest', 'password' => 'password'])->assertRedirect('/ar');
        $this->get('/ar/projects')->assertRedirect('/ar/explore?s=requests&ds=projects');
    }

    public function test_remember_me_keeps_the_device_signed_in_and_logout_forgets_it(): void
    {
        $response = $this->post('/ar/login', ['login' => 'role.financial@hcsyria.org', 'password' => 'password', 'remember' => '1'])->assertRedirect('/ar');
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_'));
        $this->assertNotNull($cookie, 'remember-me cookie is set');
        $this->assertGreaterThan(now()->addDays(29)->getTimestamp(), $cookie->getExpiresTime());
        $this->assertLessThan(now()->addDays(31)->getTimestamp(), $cookie->getExpiresTime());
        $token = WebAccount::where('username', 'role.financial')->value('remember_token');
        $this->assertNotEmpty($token);

        $this->post('/ar/logout');
        $this->assertNotSame($token, WebAccount::where('username', 'role.financial')->value('remember_token'));

        $plain = $this->post('/ar/login', ['login' => 'role.financial@hcsyria.org', 'password' => 'password']);
        $this->assertNull(collect($plain->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_') && $c->getExpiresTime() > time()));
    }

    public function test_the_second_sign_in_shows_when_the_last_one_was(): void
    {
        $this->post('/ar/login', ['login' => 'role.media@hcsyria.org', 'password' => 'password']);
        $this->post('/ar/logout');
        $this->post('/ar/login', ['login' => 'role.media@hcsyria.org', 'password' => 'password']);
        $this->get('/ar')->assertOk()->assertSee('data-last-login', false)->assertSee('آخر دخول لك كان');
    }

    public function test_forgot_password_emails_a_single_use_link_and_answers_the_same_for_unknown_addresses(): void
    {
        $this->post('/ar/forgot-password', ['email' => 'nobody@hcsyria.org'])->assertRedirect('/ar/forgot-password')->assertSessionHas('sent');
        Mail::assertNothingSent();

        $this->post('/ar/forgot-password', ['email' => 'role.legal@hcsyria.org'])->assertRedirect('/ar/forgot-password')->assertSessionHas('sent');
        $link = null;
        Mail::assertSent(PasswordResetLink::class, function (PasswordResetLink $mail) use (&$link) {
            $link = $mail->link;

            return $mail->hasTo('role.legal@hcsyria.org');
        });
        $this->assertMatchesRegularExpression('#/ar/reset-password/[A-Za-z0-9]{40}$#', $link);

        // A second request within a minute sends nothing more.
        $this->post('/ar/forgot-password', ['email' => 'role.legal@hcsyria.org']);
        Mail::assertSentCount(1);

        $path = parse_url($link, PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('name="password_confirmation"', false);
        $this->post($path, ['password' => '', 'password_confirmation' => ''])->assertSessionHasErrors('password');
        $this->post($path, ['password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password'])->assertRedirect('/ar/login');
        $this->get($path)->assertOk()->assertSee(__('account.expired', [], 'ar'));

        $this->post('/ar/login', ['login' => 'role.legal@hcsyria.org', 'password' => 'password'])->assertSessionHasErrors('login');
        $this->post('/ar/login', ['login' => 'role.legal@hcsyria.org', 'password' => 'a-brand-new-password'])->assertRedirect('/ar');
    }

    public function test_changing_the_password_signs_out_remembered_devices(): void
    {
        $this->post('/ar/login', ['login' => 'role.monitoring@hcsyria.org', 'password' => 'password', 'remember' => '1']);
        $token = WebAccount::where('username', 'role.monitoring')->value('remember_token');
        $this->post('/ar/account/password', ['password' => 'monitoring-new-pass', 'password_confirmation' => 'monitoring-new-pass'])->assertRedirect();
        $this->assertNotSame($token, WebAccount::where('username', 'role.monitoring')->value('remember_token'));
    }

    public function test_an_account_without_email_signs_in_once_with_its_user_name_and_must_add_its_email(): void
    {
        $this->assertNull(WebAccount::where('username', 'judy')->value('email'));
        $this->post('/ar/login', ['login' => 'judy', 'password' => 'password'])->assertRedirect('/ar');
        $this->get('/ar')->assertOk(); // no e-mail is demanded at sign-in (owner, 17 Dec 2026)
        $this->get('/ar/projects')->assertRedirect('/ar/explore?s=requests&ds=projects');
        $this->get('/ar/account/email')->assertOk()->assertSee(__('account.email_title', [], 'ar'));

        // Only the institution domain, and not an address another account uses.
        $this->post('/ar/account/email', ['email' => 'judy@gmail.com'])->assertSessionHasErrors('email');
        $this->post('/ar/account/email', ['email' => 'role.guest@hcsyria.org'])->assertSessionHasErrors('email');
        Mail::assertNothingSent();

        $this->post('/ar/account/email', ['email' => 'Judy@hcsyria.org'])->assertRedirect('/ar/account/email');
        $code = null;
        Mail::assertSent(EmailVerificationCode::class, function (EmailVerificationCode $mail) use (&$code) {
            $code = $mail->code;

            return $mail->hasTo('judy@hcsyria.org');
        });
        $this->get('/ar/account/email')->assertSee('judy@hcsyria.org')->assertSee('name="code"', false);
        $wrong = $code === '111111' ? '222222' : '111111';
        $this->post('/ar/account/email/confirm', ['code' => $wrong])->assertSessionHasErrors('code');
        $this->assertNull(WebAccount::where('username', 'judy')->value('email'));

        $this->post('/ar/account/email/confirm', ['code' => $code])->assertRedirect('/ar');
        $this->assertSame('judy@hcsyria.org', WebAccount::where('username', 'judy')->value('email'));
        $this->get('/ar')->assertOk();
        $this->assertDatabaseHas('account_audit_events', ['event_type' => 'accounts.email_set', 'actor_account_id' => WebAccount::where('username', 'judy')->value('id')]);

        // From now on both the e-mail and the user name sign in (owner, 3 Dec 2026).
        $this->post('/ar/logout');
        $this->post('/ar/login', ['login' => 'Judy', 'password' => 'password'])->assertRedirect('/ar');
        $this->post('/ar/logout');
        $this->post('/ar/login', ['login' => 'judy@hcsyria.org', 'password' => 'password'])->assertRedirect('/ar');
    }

    public function test_the_email_form_is_prefilled_with_the_institution_email_the_desktop_program_holds(): void
    {
        $account = WebAccount::where('username', 'judy')->firstOrFail();
        $city = (int) DB::table('cities')->orderBy('id')->value('id');
        $time = now('UTC')->format('Y-m-d H:i:s.u');
        $user = fn (int $legacy, ?string $email, ?string $disabled = null) => DB::table('legacy_staff_users')->insertGetId(['city_id' => $city, 'legacy_user_id' => 9000 + $legacy,
            'username' => 'judy', 'email' => $email, 'password_hash' => null, 'disabled_at' => $disabled, 'created_at' => $time, 'updated_at' => $time]);
        $link = fn (int $id) => DB::table('account_legacy_links')->insert(['account_id' => $account->id, 'city_id' => $city, 'legacy_staff_user_id' => $id,
            'decision_locator' => 'test', 'reviewed_at' => $time, 'revoked_at' => null]);
        $link($user(1, 'Judy.Desk@HCSYRIA.org', $time)); // out of service: never suggested
        $link($user(2, 'judy@gmail.com'));                // another domain: never suggested

        $this->post('/ar/login', ['login' => 'judy', 'password' => 'password'])->assertRedirect('/ar');
        $this->get('/ar/account/email')->assertOk()->assertDontSee('judy.desk@hcsyria.org')->assertDontSee('judy@gmail.com');

        $link($user(3, ' Judy.Desk@HCSYRIA.org '));
        $this->get('/ar/account/email')->assertOk()->assertSee('value="judy.desk@hcsyria.org"', false);
    }

    public function test_a_refused_sign_in_logs_its_reason_without_the_name_or_password(): void
    {
        Log::spy();
        $this->post('/ar/login', ['login' => 'nobody-here', 'password' => 'secret-typed'])->assertSessionHasErrors('login');
        $this->post('/ar/login', ['login' => 'judy', 'password' => 'wrong-one'])->assertSessionHasErrors('login');
        Log::shouldHaveReceived('warning')->with('login.denied', ['reason' => 'unknown_login', 'by' => 'name'])->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'login.denied' && in_array($c['reason'], ['wrong_web_password', 'wrong_desktop_password'], true)
            && ! str_contains(json_encode($c), 'judy') && ! str_contains(json_encode($c), 'wrong-one'))->once();
    }

    public function test_the_email_code_stops_after_five_wrong_attempts(): void
    {
        $this->post('/ar/login', ['login' => 'judy', 'password' => 'password']);
        $this->post('/ar/account/email', ['email' => 'judy@hcsyria.org']);
        $code = null;
        Mail::assertSent(EmailVerificationCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $wrong = $code === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->post('/ar/account/email/confirm', ['code' => $wrong]);
        }
        $this->post('/ar/account/email/confirm', ['code' => $code])->assertSessionHasErrors('email');
        $this->assertNull(WebAccount::where('username', 'judy')->value('email'));
    }

    public function test_administrators_may_only_store_institution_emails(): void
    {
        $this->post('/ar/login', ['login' => 'super.admin@hcsyria.org', 'password' => 'password']);
        $guest = WebAccount::where('username', 'role.guest')->value('id');
        $this->post("/ar/admin/accounts/{$guest}/email", ['email' => 'someone@example.org'])->assertSessionHasErrors('email');
        $this->post("/ar/admin/accounts/{$guest}/email", ['email' => 'guest.two@hcsyria.org'])->assertSessionHasNoErrors();
        $this->assertSame('guest.two@hcsyria.org', WebAccount::find($guest)->email);
    }
}
