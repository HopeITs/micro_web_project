<?php

namespace App\Services;

use App\Models\WebAccount;
use App\Security\LegacyPasswordVerifier;
use App\Support\InstitutionEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Login with the institution e-mail or the desktop user name, and the password (owner decision of 3 Dec 2026, replacing the rule
 * of 21 Nov that the user name stops working once an e-mail exists): both always sign in, the name whatever its capitals. An
 * account without an e-mail must still add its institution e-mail before using the site. An account either has its own Argon2id hash, or — until its
 * first web login — the desktop PBKDF2 hash of any of its linked, in-service legacy_staff_users (credential first). Every path does the same hashing
 * work so timing does not reveal which accounts exist.
 */
final class AuthenticateAccount
{
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=3,p=1$N3NJMHBGVWRUMFMyRUJ5Lg$sHlNUI9jVD2cZBUk/Xd47YpTn75rN+5zeqZrLRksEYU';

    private const DUMMY_LEGACY = 'AAECAwQFBgcICQoLDA0OD6rirHkgJUrCARvhwiO9AlEz7NUBCDqkiw29w+5zjOOk';

    public function __construct(private LegacyPasswordVerifier $legacy, private AccountAuditTrail $audit) {}

    /** Kept for the login page; no refusal names a reason since 3 Dec 2026 (the user name keeps signing in beside the e-mail). */
    public ?string $refusal = null;

    /** @param  string  $login  the institution e-mail, or the desktop user name of an account without an e-mail */
    public function attempt(string $login, string $password): ?WebAccount
    {
        $this->refusal = null;

        return DB::transaction(function () use ($login, $password) {
            $legacyPerformed = false;
            $modernPerformed = false;
            $completeWork = function () use ($password, &$legacyPerformed, &$modernPerformed) {
                if (! $legacyPerformed) {
                    $this->legacy->verify(substr($password, 0, 4096), self::DUMMY_LEGACY);
                    $legacyPerformed = true;
                }
                if (! $modernPerformed) {
                    password_verify(substr($password, 0, 4096), self::DUMMY_HASH);
                    $modernPerformed = true;
                }
            };
            // The reason goes to the server log only (no name, e-mail or password), so a refused team sign-in can be explained.
            $deny = function (string $reason) use ($completeWork, &$byEmail) {
                $completeWork();
                $this->audit->record(null, 'login.denied', 'denied');
                Log::warning('login.denied', ['reason' => $reason, 'by' => ($byEmail ?? false) ? 'email' : 'name']);

                return null;
            };
            $byEmail = false;
            $login = trim($login);
            if ($login === '' || strlen($login) > 800 || mb_strlen($login) > 200 || strlen($password) > 4096
                || preg_match('//u', $login) !== 1 || preg_match('//u', $password) !== 1) {
                return $deny('invalid_input');
            }
            $byEmail = InstitutionEmail::looksLikeEmail($login);
            if ($byEmail) {
                $email = InstitutionEmail::normalize($login);
                $account = $email === null ? null : WebAccount::where('email', $email)->lockForUpdate()->first();
            } else {
                $account = WebAccount::where('username', $login)->lockForUpdate()->first();
                if ($account === null) {
                    // Owner decision, 3 Dec 2026: the user name signs in whatever the capitals. The column is binary, so the
                    // names are compared here; a name that fits two accounts when capitals are ignored signs in neither.
                    $wanted = mb_strtolower($login);
                    $ids = DB::table('web_accounts')->pluck('username', 'id')->filter(fn ($name) => mb_strtolower((string) $name) === $wanted)->keys();
                    $account = $ids->count() === 1 ? WebAccount::whereKey($ids->first())->lockForUpdate()->first() : null;
                }
            }
            if ($account === null) {
                return $deny('unknown_login');
            }
            if ($account->disabled_at !== null) {
                return $deny('account_disabled');
            }
            $hash = $account->password_hash;
            $legacyHashes = [];
            if ($hash === null) {
                // One account may carry the desktop users of several cities (owner decision, 3 Dec 2026): until it has its own
                // hash, the desktop password of any of its linked, unrevoked, in-service users is accepted, credential first.
                $legacyHashes = DB::table('account_legacy_links as l')->join('legacy_staff_users as u', 'u.id', '=', 'l.legacy_staff_user_id')
                    ->where('l.account_id', $account->id)->whereNull('l.revoked_at')->whereNull('u.disabled_at')->whereNotNull('u.password_hash')
                    ->orderByRaw('CASE WHEN u.id = ? THEN 0 ELSE 1 END', [(int) $account->credential_legacy_user_id])
                    ->orderBy('u.city_id')->orderBy('u.id')->sharedLock()->pluck('u.password_hash')->unique()->values()->all();
                if ($legacyHashes === []) {
                    return $deny('no_desktop_password');
                }
            }
            try {
                if ($hash !== null) {
                    $modernPerformed = str_starts_with($hash, '$argon2id$');
                    $algorithm = password_get_info($hash)['algoName'];
                    $valid = $algorithm !== 'unknown' && ! ($algorithm === 'bcrypt' && strlen($password) > 72)
                        && password_verify($password, $hash);
                } else {
                    $valid = false;
                    foreach ($legacyHashes as $legacyHash) {
                        $encoded = str_replace([' ', "\t", "\r", "\n"], '', (string) $legacyHash);
                        $legacyPerformed = $legacyPerformed || preg_match('/\A[A-Za-z0-9+\/]{64}\z/', $encoded) === 1;
                        if ($this->legacy->verify($password, (string) $legacyHash)) {
                            $valid = true;
                            break;
                        }
                    }
                }
            } catch (RuntimeException) {
                return $deny('hash_error');
            }
            if (! $valid) {
                return $deny($hash === null ? 'wrong_desktop_password' : 'wrong_web_password');
            }
            if ($account->password_hash === null || Hash::needsRehash($account->password_hash)) {
                $account->password_hash = Hash::make($password);
                $modernPerformed = true;
                $account->save();
                $this->audit->record($account->id, 'password.rehashed', 'succeeded', subjectAccount: $account->id, subjectType: 'account', subjectId: $account->id);
            }
            $completeWork();
            $this->audit->record($account->id, 'login.succeeded', 'succeeded', subjectAccount: $account->id, subjectType: 'account', subjectId: $account->id);

            return $account;
        }, attempts: 3);
    }
}
