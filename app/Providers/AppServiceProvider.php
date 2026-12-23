<?php

namespace App\Providers;

use App\Http\Middleware\RequireCurrentAccount;
use App\Http\Middleware\RestrictToPermittedCities;
use App\Http\Middleware\SetLocale;
use App\Services\AccountAccess;
use App\Support\CityContext;
use App\Support\CountCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One city context per request (or per queued job).
        $this->app->scoped(CityContext::class);
    }

    public function boot(): void
    {
        // Livewire update requests re-run these, so components see the same locale and city limits as the page.
        Livewire::addPersistentMiddleware([
            SetLocale::class,
            RequireCurrentAccount::class,
            RestrictToPermittedCities::class,
        ]);

        // AccountAccess remembers grants within a request: forget them as soon as they could differ.
        Event::listen([TransactionBeginning::class, TransactionRolledBack::class], fn () => AccountAccess::forget());
        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if (preg_match('/^\s*(insert|update|delete|replace|truncate)\b/i', $query->sql) && preg_match('/web_accounts|account_city_capabilities|account_city_roles|cities|people|project_follow_steps|follow_steps|checklists|checklist_member_opinions|skills_tests|price_quotes|price_quote_items|disbursement_requests|equipment_receipts|partnership_contracts|attachments|website_stories|me_visits|visits|projects/i', $query->sql)) {
                AccountAccess::forget();
            }
            if (preg_match('/^\s*(insert|update|delete|replace|truncate)\b/i', $query->sql) && preg_match('/\b('.CountCache::TABLES.')\b/i', $query->sql)) {
                CountCache::bump();
            }
        });

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(30)->by('login-ip:'.hash('sha256', (string) $request->ip())),
            Limit::perMinute(6)->by('login-identity:'.hash('sha256', json_encode([mb_strtolower(trim((string) $request->input('login', $request->input('email')))), $request->ip()]))),
        ]);
    }
}
