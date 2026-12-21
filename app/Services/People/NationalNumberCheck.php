<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Support\ContactAccess;
use App\Support\Lookup\MicroLookup;
use App\Support\Lookup\ReliefLookup;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M4.4: is this national number known anywhere at Hope Center? It looks in every Micro Projects city and in the relief database
 * (read-only connection, config/national_check.php). Owner decision (20 Nov 2026): the name, city and state are shown for every
 * city, as the desktop did; a link to the record only where the account may read people. Numbers are compared without leading
 * zeros. The number itself is never logged.
 */
final class NationalNumberCheck
{
    public const ATTEMPTS_PER_MINUTE = 30;

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit) {}

    /** Digits 5–14 long once spaces, dashes and leading zeros are removed, or a validation error. */
    public static function normalize(string $number): string
    {
        $key = PeopleService::nationalKey($number);
        if (strlen($key) < 5 || strlen($key) > 14) {
            throw ValidationException::withMessages(['number' => __('national.errors.number')]);
        }

        return $key;
    }

    /**
     * @return array{micro: list<array<string, mixed>>, relief: array{status: string, matches: list<array<string, mixed>>}}
     */
    public function check(WebAccount $account, string $number): array
    {
        // The check is about the national number itself, so it belongs to those who see it (owner decision, 30 November 2026).
        $this->access->cities($account, ContactAccess::CAPABILITY)->isNotEmpty() || abort(403);
        $limit = 'national-check:'.$account->id;
        if (RateLimiter::tooManyAttempts($limit, self::ATTEMPTS_PER_MINUTE)) {
            throw ValidationException::withMessages(['number' => __('national.errors.too_many', ['seconds' => RateLimiter::availableIn($limit)])]);
        }
        RateLimiter::hit($limit, 60);
        $key = self::normalize($number);
        $result = ['micro' => $this->micro($account, $key), 'relief' => $this->relief($key)];
        $this->audit->record($account->id, 'national.checked', 'succeeded');

        return $result;
    }

    /** Every city of Micro Projects; a link only where the account may read people. @return list<array<string, mixed>> */
    private function micro(WebAccount $account, string $key): array
    {
        $readable = $this->access->cities($account, 'people.view')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $locale = app()->getLocale();

        return array_map(function (array $match) use ($readable, $locale) {
            if (! in_array($match['city_id'], $readable, true)) {
                return $match + ['note' => __('national.other_city'), 'note_hint' => __('national.other_city_hint')];
            }
            foreach ($match['memberships'] as &$membership) {
                foreach ($membership['lines'] as &$line) {
                    if (isset($line['project_id'])) {
                        $line['href'] = route('projects.show', ['locale' => $locale, 'project' => $line['project_id']]);
                    }
                }
            }
            unset($membership, $line);

            return $match + ['href' => route('people.show', ['locale' => $locale, 'person' => $match['person_id']])];
        }, (new MicroLookup)->find($key));
    }

    /** `status` = found | none | unavailable | off. @return array{status: string, matches: list<array<string, mixed>>} */
    private function relief(string $key): array
    {
        $config = config('national_check');
        if (! $config['enabled'] || ! $config['relief']['database']) {
            return ['status' => 'off', 'matches' => []];
        }
        try {
            $matches = (new ReliefLookup($config['relief']['connection'], $config['relief']['database']))->find($key);

            return ['status' => $matches === [] ? 'none' : 'found', 'matches' => $matches];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'matches' => []];
        }
    }
}
