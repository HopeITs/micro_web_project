<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\AccountPasswords;
use App\Services\AccountProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Applies the owner's reviewed plan of who holds which role in which city (16 Dec 2026), and creates the accounts that do not exist yet.
 * File: CSV `username,email,cities,role,action,name_ar`. `cities` is ALL or city codes separated by `|`. Actions:
 *   grant   gives the role in those cities;      revoke  ends the role there (a role not held is only reported);
 *   disable stops the whole account (cities and role are ignored);   enable  lets a stopped account sign in again;
 *   create  makes the account when the user name is free (needs e-mail, role and cities), then grants the role.
 * A new account gets a one-time password that its user must replace at first sign-in. The password is asked here, hidden, when the plan
 * has accounts to create: it is never read from a file, an option or the shell history. Nothing is written without --apply, and the whole
 * plan is one transaction. The file lives outside git (it holds e-mail addresses); it is re-applied after every fresh real-data transfer.
 */
final class ApplyStaffPlan extends Command
{
    protected $signature = 'staff:apply-plan {file : The reviewed plan (CSV)} {--apply : Write the plan (otherwise only report)} {--decision= : Evidence reference recorded in the audit}';

    protected $description = 'Apply the reviewed table of roles per city, account stops and new accounts';

    public function handle(AccessRoles $roles, AccountProvisioner $provisioner, AccountPasswords $passwords): int
    {
        $decision = (string) ($this->option('decision') ?: 'staff-plan:'.now('UTC')->format('Ymd'));
        if (! AccountAuditTrail::validDecision($decision)) {
            $this->error('The decision reference may use letters, digits and _ : / . - only.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || ($h = fopen($file, 'rb')) === false) {
            $this->error('The file was not found.');

            return self::FAILURE;
        }
        $header = array_map(fn ($x) => trim((string) $x, "\xEF\xBB\xBF \t"), (array) fgetcsv($h));
        $col = fn (string $n) => array_search($n, $header, true);
        foreach (['username', 'cities', 'role', 'action'] as $need) {
            if ($col($need) === false) {
                $this->error("The header needs the column {$need}.");

                return self::FAILURE;
            }
        }
        $rows = [];
        while (($r = fgetcsv($h)) !== false) {
            if (trim((string) ($r[0] ?? '')) === '') {
                continue;
            }
            $get = fn (string $n) => ($c = $col($n)) === false ? '' : trim((string) ($r[$c] ?? ''));
            $rows[] = ['username' => $get('username'), 'email' => strtolower($get('email')), 'cities' => $get('cities'), 'role' => $get('role'), 'action' => strtolower($get('action')), 'name_ar' => $get('name_ar')];
        }
        fclose($h);

        $cities = DB::table('cities')->pluck('id', 'code')->all();
        $problems = [];
        foreach ($rows as $i => $row) {
            $line = $i + 2;
            in_array($row['action'], ['grant', 'revoke', 'disable', 'enable', 'create'], true) || $problems[] = "line {$line}: unknown action";
            ! in_array($row['action'], ['disable', 'enable'], true) && ! isset(AccessRoles::ROLES[$row['role']]) && $problems[] = "line {$line}: unknown role {$row['role']}";
            foreach ($this->cityIds($row['cities'], $cities) ?? [null] as $c) {
                $c === null && ! in_array($row['action'], ['disable', 'enable'], true) && $problems[] = "line {$line}: unknown city in {$row['cities']}";
            }
            $row['action'] === 'create' && filter_var($row['email'], FILTER_VALIDATE_EMAIL) === false && $problems[] = "line {$line}: a new account needs a valid e-mail";
        }
        if ($problems !== []) {
            array_map(fn ($p) => $this->error($p), $problems);

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $hash = null;
        if ($apply && $this->needsPassword($rows)) {
            $first = (string) $this->secret('One-time password for the NEW accounts (hidden; they must change it at first sign-in)');
            if ($passwords->violation('', $first) !== null || $this->secret('Type it again') !== $first) {
                $this->error('The two entries differ or the password is too short. Nothing was written.');

                return self::FAILURE;
            }
            $hash = Hash::make($first);
            unset($first);
        }

        $count = ['granted' => 0, 'revoked' => 0, 'disabled' => 0, 'enabled' => 0, 'created' => 0, 'not held / nothing to do' => 0, 'not found' => 0];
        DB::beginTransaction();
        try {
            foreach ($rows as $row) {
                $account = $this->account($row['username']);
                if ($row['action'] === 'create') {
                    if ($account === null) {
                        $this->line("create  {$row['username']} <{$row['email']}> {$row['role']} in {$row['cities']}");
                        if (DB::table('web_accounts')->whereRaw('LOWER(username) = ?', [mb_strtolower($row['username'])])->exists() || DB::table('web_accounts')->where('email', $row['email'])->exists()) {
                            throw new \RuntimeException("{$row['username']}: a similar user name or the e-mail is already used by another account; fix the plan");
                        }
                        $apply && $account = $provisioner->createPlain($row['username'], $row['email'], (string) $hash, $decision);
                        $apply && $row['name_ar'] !== '' && DB::table('web_accounts')->where('id', $account->id)->update(['display_name_ar' => $row['name_ar']]);
                        $count['created']++;
                    } else {
                        $this->line("exists  {$row['username']} (id {$account->id}): roles only");
                        $apply && $account->email === null && $row['email'] !== '' && ! DB::table('web_accounts')->where('email', $row['email'])->exists()
                            && DB::table('web_accounts')->where('id', $account->id)->update(['email' => $row['email']]);
                    }
                    $row['action'] = 'grant';
                } elseif ($account === null) {
                    $this->warn("not found {$row['username']}");
                    $count['not found']++;

                    continue;
                }
                if ($row['action'] === 'enable') {
                    if ($account->disabled_at === null) {
                        $count['not held / nothing to do']++;

                        continue;
                    }
                    $this->line("enable  {$account->username}");
                    $apply && $provisioner->setDisabled($account, false, null, $decision);
                    $count['enabled']++;

                    continue;
                }
                if ($row['action'] === 'disable') {
                    if ($account->disabled_at !== null) {
                        $count['not held / nothing to do']++;

                        continue;
                    }
                    $this->line("disable {$account->username}");
                    $apply && $provisioner->setDisabled($account, true, null, $decision);
                    $count['disabled']++;

                    continue;
                }
                $ids = $this->cityIds($row['cities'], $cities) ?? [];
                foreach ($ids as $code => $cityId) {
                    $held = $account === null ? false : in_array($row['role'], $roles->roles($account, $cityId), true);
                    if ($row['action'] === 'grant') {
                        if ($held) {
                            $count['not held / nothing to do']++;

                            continue;
                        }
                        $this->line("grant   {$row['username']} {$row['role']} in {$code}");
                        $apply && $roles->assign($account, $cityId, $row['role'], $decision);
                        $count['granted']++;
                    } else {
                        if (! $held) {
                            $count['not held / nothing to do']++;

                            continue;
                        }
                        $this->line("revoke  {$row['username']} {$row['role']} in {$code}");
                        $apply && $roles->revoke($account, $cityId, $row['role'], $decision);
                        $count['revoked']++;
                    }
                }
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Nothing was written: '.$e->getMessage());

            return self::FAILURE;
        }
        AccountAccess::forget();
        foreach ($count as $k => $v) {
            $this->line(str_pad($k, 26).$v);
        }
        $this->info($apply ? 'Applied.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    /** Whether the plan creates an account that does not exist yet. */
    private function needsPassword(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['action'] === 'create' && $this->account($row['username']) === null) {
                return true;
            }
        }

        return false;
    }

    /** The account with this user name, exactly as written; a user name that differs only in letter case is a different spelling and is reported, not guessed. */
    private function account(string $username): ?WebAccount
    {
        return WebAccount::query()->where('username', $username)->first();
    }

    /** @return array<string, int>|null code => id, or null when a code is unknown */
    private function cityIds(string $spec, array $cities): ?array
    {
        if (strtoupper($spec) === 'ALL') {
            return $cities;
        }
        $out = [];
        foreach (array_filter(array_map('trim', explode('|', $spec))) as $code) {
            if (! isset($cities[strtoupper($code)])) {
                return null;
            }
            $out[strtoupper($code)] = $cities[strtoupper($code)];
        }

        return $out;
    }
}
