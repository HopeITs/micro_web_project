<?php

namespace Tests\Feature;

use App\Http\Middleware\SetLocale;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The 403, 404, 419 and 429 pages, as the people who meet them: a wrong address, a closed page,
 * an old form and too many tries, in Arabic and English, signed in or not.
 */
class ErrorPageScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unknown_arabic_address_shows_the_arabic_page_in_the_sign_in_design(): void
    {
        app()->setLocale('en');

        $this->get('/ar/data')->assertNotFound()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('class="hc-auth"', false)
            ->assertSee(__('projects.error_404_title', [], 'ar'))
            ->assertSee(__('projects.error_404_message', [], 'ar'))
            ->assertSee('رمز الخطأ 404')
            ->assertSee('href="'.url('/ar').'"', false)
            ->assertSee('العودة إلى الصفحة الرئيسية')
            ->assertSee('href="'.url('/en/data').'"', false);
    }

    public function test_an_unknown_english_address_shows_the_english_page_even_when_arabic_is_the_default(): void
    {
        app()->setLocale('ar');

        $this->get('/en/nothing/here')->assertNotFound()
            ->assertSee('<html lang="en" dir="ltr">', false)
            ->assertSee('Page not found')
            ->assertSee('Error 404')
            ->assertSee('href="'.url('/en').'"', false)
            ->assertSee('Go to the home page')
            ->assertSee('href="'.url('/ar/nothing/here').'"', false);
    }

    public function test_an_address_without_a_language_offers_the_other_language_through_the_home_page(): void
    {
        app()->setLocale('ar');

        // "/archive" only looks like a language prefix: it must not become "/enchive".
        $this->get('/archive')->assertNotFound()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('href="'.url('/en').'"', false)
            ->assertDontSee('enchive');
    }

    public static function statuses(): array
    {
        return ['forbidden' => [403], 'not found' => [404], 'expired' => [419], 'too many requests' => [429]];
    }

    #[DataProvider('statuses')]
    public function test_each_error_page_is_complete_in_both_languages(int $status): void
    {
        Route::get('/{locale}/_error', fn () => abort($status))->middleware(SetLocale::class);

        foreach (['ar' => 'en', 'en' => 'ar'] as $locale => $other) {
            $this->get("/{$locale}/_error")->assertStatus($status)
                ->assertSee('<html lang="'.$locale.'"', false)
                ->assertSee(__("projects.error_{$status}_title", [], $locale))
                ->assertSee(__("projects.error_{$status}_message", [], $locale))
                ->assertSee(__('projects.back_home', [], $locale))
                ->assertSee('href="'.url("/{$locale}").'"', false)
                ->assertSee('href="'.url("/{$other}/_error").'"', false)
                ->assertDontSee('projects.error_');
        }
    }

    #[DataProvider('statuses')]
    public function test_every_class_on_an_error_page_has_a_style_rule(int $status): void
    {
        Route::get('/{locale}/_error', fn () => abort($status))->middleware(SetLocale::class);
        $css = file_get_contents(resource_path('css/app.css'));
        foreach (glob(resource_path('css/modules/*.css')) as $module) {
            $css .= file_get_contents($module);
        }

        preg_match_all('/class="([^"]+)"/', $this->get('/ar/_error')->assertStatus($status)->getContent(), $found);
        $classes = array_unique(preg_split('/\s+/', implode(' ', $found[1]), -1, PREG_SPLIT_NO_EMPTY));

        $this->assertNotEmpty($classes);
        foreach ($classes as $class) {
            $this->assertMatchesRegularExpression('/\.'.preg_quote($class, '/').'(?![\w-])/', $css, "No style rule for .{$class}");
        }
    }

    public function test_a_failed_form_post_switches_language_through_the_home_page(): void
    {
        Route::post('/{locale}/_error', fn () => abort(419))->middleware(SetLocale::class);

        $this->post('/en/_error')->assertStatus(419)
            ->assertSee('Your session has expired')
            ->assertSee('href="'.url('/ar').'"', false)
            ->assertDontSee('href="'.url('/ar/_error').'"', false);
    }

    public function test_the_home_button_sends_a_visitor_who_is_not_signed_in_to_the_sign_in_page(): void
    {
        $this->get('/en')->assertRedirect(route('auth.login', ['locale' => 'en']));
    }

    public function test_a_signed_in_user_on_a_closed_page_goes_back_to_their_home_page(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->post('/ar/login', ['login' => 'role.data-entry@hcsyria.org', 'password' => 'password'])->assertRedirect('/ar');

        $this->get('/ar/design')->assertForbidden()
            ->assertSee(__('projects.error_403_title', [], 'ar'))
            ->assertSee('href="'.url('/ar').'"', false)
            ->assertDontSee('تسجيل الدخول');
        $this->get('/ar')->assertOk();
    }
}
