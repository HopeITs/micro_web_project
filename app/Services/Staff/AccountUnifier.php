<?php

declare(strict_types=1);

namespace App\Services\Staff;

use App\Services\AccessRoles;
use App\Services\AccountAuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One web account per person, named as on the desktop (owner decision, 3 December 2026; docs/operations/account-unification.md).
 *
 * After every city has been transferred and reconciled, desktop users whose names repeat (compared without letter case, after
 * trimming) are listed for the owner, who answers per row whether it is the same person and, optionally, which roles that person
 * holds in every city. Rows marked "yes" become one account linked to all their staff rows; rows marked "no" keep separate,
 * city-prefixed accounts; a name that appears once is simply renamed to its desktop spelling. A matching name is never by itself
 * proof: only the owner's "yes" merges. The decisions file is private (it holds names and e-mails) and never enters git.
 *
 * Output is counts and group numbers only.
 */
final class AccountUnifier
{
    public const DECISION = 'owner/2026-12-03/one-account-per-person';

    public const COLUMNS = [
        'group', 'needs your answer', 'why', 'desktop name', 'city', 'in service', 'roles in this city', 'desktop e-mail',
        'login name today', 'YOUR DECISION: same person? (yes / no)', 'YOUR DECISION: roles to use in all cities',
    ];

    private const SAME = 'YOUR DECISION: same person? (yes / no)';

    private const ROLES = 'YOUR DECISION: roles to use in all cities';

    private const OUT = 'out of service';

    /** Account tables whose rows are moved one by one (their unique keys include the account). */
    private const GRANT_TABLES = ['account_city_roles' => 'role', 'account_city_capabilities' => 'capability', 'account_city_tasks' => 'task_definition_id'];

    private string $now;

    /** @var ?list<array{0: string, 1: string, 2: list<list<string>>}> */
    private ?array $references = null;

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, list<string>> group numbers per reason the owner must look at */
    private array $owner = [];

    // ------------------------------------------------------------------ staff rows

    /** @return list<object> every desktop user (placeholder of deleted users excluded) with its account and roles in its city */
    public function staffRows(): array
    {
        $cities = DB::table('cities')->pluck('code', 'id')->all();
        $rows = DB::table('legacy_staff_users as u')->leftJoin('account_legacy_links as l', 'l.legacy_staff_user_id', '=', 'u.id')
            ->leftJoin('web_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('u.legacy_user_id', '<>', 0)->orderBy('u.city_id')->orderBy('u.legacy_user_id')->orderBy('u.id')
            ->get(['u.id', 'u.city_id', 'u.legacy_user_id', 'u.username', 'u.email', 'u.disabled_at', 'l.account_id', 'a.username as login']);
        $roles = [];
        foreach (DB::table('account_city_roles')->whereNull('revoked_at')->orderBy('id')->get(['account_id', 'city_id', 'role']) as $r) {
            $roles[$r->account_id.':'.$r->city_id][] = (string) $r->role;
        }
        // The name the transfer gave each account (unified:transfer, importStaff): it lets a decisions file written before an apply
        // still match afterwards, when the login names have changed.
        $transfer = [];
        $taken = [];
        $out = [];
        foreach ($rows as $row) {
            $code = (string) ($cities[$row->city_id] ?? '');
            $base = strtolower($code).'.'.(Str::slug((string) $row->username, '.') ?: 'user'.$row->legacy_user_id);
            $name = $base;
            for ($i = 2; isset($taken[$name]); $i++) {
                $name = $base.$i;
            }
            $taken[$name] = true;
            $out[] = (object) [
                'id' => (int) $row->id, 'city_id' => (int) $row->city_id, 'city' => $code, 'name' => self::trimName((string) $row->username),
                'email' => $row->email === null ? null : trim((string) $row->email), 'in_service' => $row->disabled_at === null,
                'account_id' => $row->account_id === null ? null : (int) $row->account_id, 'login' => $row->login === null ? '' : (string) $row->login,
                'transfer_login' => $name,
                'roles' => array_values(array_unique($roles[$row->account_id.':'.$row->city_id] ?? [])),
            ];
        }

        return $out;
    }

    public static function trimName(string $name): string
    {
        return (string) preg_replace('/\A[\s\p{Z}\x{200B}-\x{200F}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200F}\x{FEFF}]+\z/u', '', $name);
    }

    public static function key(string $name): string
    {
        return mb_strtolower(self::trimName($name));
    }

    /** @return array<string, list<object>> rows grouped by name (letter case ignored), sorted by that name */
    private function groups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[self::key($row->name)][] = $row;
        }
        ksort($groups, SORT_STRING);

        return $groups;
    }

    // ------------------------------------------------------------------ review list

    /**
     * Writes the review list of every repeated desktop name. With a previous decisions file, matching rows keep their answers and
     * rows that are new since that file are marked as needing an answer.
     *
     * @return array<string, int>
     */
    public function writeReview(string $path, ?string $previous = null): array
    {
        $rows = $this->staffRows();
        $repeated = array_filter($this->groups($rows), fn ($g) => count($g) > 1);
        $prior = [];
        if ($previous !== null) {
            $file = $this->readFile($previous);
            [$prior] = $this->match(array_merge(...array_values($repeated ?: [[]])), $file['rows']);
        }
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write the review file.');
        }
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::COLUMNS, ',', '"', '', "\r\n");
        $number = 0;
        $counts = ['groups' => 0, 'rows' => 0, 'needing an answer' => 0, 'pre-filled' => 0, 'new since the last file' => 0];
        foreach ($repeated as $group) {
            $number++;
            [$needs, $why] = $this->needs($group);
            foreach ($group as $row) {
                $answer = $prior[$row->id] ?? null;
                $rowNeeds = $needs;
                $rowWhy = $why;
                if ($previous !== null && $answer === null) {
                    $rowNeeds = 'YES';
                    $rowWhy = trim('new since the last review; '.$why, '; ');
                    $counts['new since the last file']++;
                } elseif ($answer !== null) {
                    $counts['pre-filled']++;
                }
                $rowNeeds === 'YES' && $counts['needing an answer']++;
                fputcsv($handle, [
                    (string) $number, $rowNeeds, $rowWhy, $row->name, $row->city, $row->in_service ? 'yes' : 'no',
                    $row->in_service ? implode('+', $row->roles) : self::OUT, (string) $row->email, $row->login,
                    $answer['same_raw'] ?? '', $answer['roles_raw'] ?? '',
                ], ',', '"', '', "\r\n");
                $counts['rows']++;
            }
        }
        fclose($handle);
        $counts['groups'] = $number;

        return $counts;
    }

    /** @return array{0: string, 1: string} "needs your answer" and "why" of one repeated name */
    private function needs(array $group): array
    {
        $why = [];
        $active = array_values(array_filter($group, fn ($r) => $r->in_service));
        if (count($active) > 1) {
            $emails = array_unique(array_map(fn ($r) => mb_strtolower((string) $r->email), array_filter($active, fn ($r) => filled($r->email))));
            count($emails) > 1 && $why[] = 'different e-mails';
            count(array_filter($active, fn ($r) => blank($r->email))) > 0 && $why[] = 'e-mail missing in a city';
            $sets = array_unique(array_map(function ($r) {
                $roles = $r->roles;
                sort($roles);

                return implode('+', $roles);
            }, $active));
            count($sets) > 1 && $why[] = 'roles differ between cities';
        }
        $perCity = array_count_values(array_map(fn ($r) => $r->city, $group));
        max($perCity) > 1 && $why[] = 'name repeated inside one city';
        count(array_unique(array_map(fn ($r) => $r->name, $group))) > 1 && $why[] = 'spelling differs';
        if ($why !== []) {
            return ['YES', implode('; ', $why)];
        }

        return match (count($active)) {
            0 => ['no', 'out of service in every city'],
            1 => ['no', 'in service in one city only (old copies elsewhere)'],
            default => ['no (same e-mail and roles)', ''],
        };
    }

    // ------------------------------------------------------------------ decisions file

    /** @return array{rows: list<array<string, mixed>>, errors: int} */
    public function readFile(string $path): array
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new RuntimeException('The decisions file cannot be read.');
        }
        $header = fgetcsv($handle, null, ',', '"', '');
        if (! is_array($header)) {
            throw new RuntimeException('The decisions file is empty.');
        }
        $header[0] = preg_replace('/\A\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map(fn ($h) => trim((string) $h), $header);
        $index = [];
        foreach (self::COLUMNS as $column) {
            $at = array_search($column, $header, true);
            if ($at === false) {
                throw new RuntimeException('The decisions file does not have the expected columns.');
            }
            $index[$column] = $at;
        }
        $rows = [];
        $errors = 0;
        $line = 1;
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map('strval', $cells)) === '') {
                continue;
            }
            $cell = fn (string $column) => (string) ($cells[$index[$column]] ?? '');
            $same = mb_strtolower(trim($cell(self::SAME)));
            $rolesRaw = trim($cell(self::ROLES));
            $roles = $this->parseRoles($rolesRaw);
            if ($roles === false) {
                $errors++;
            }
            $rows[] = [
                'line' => $line, 'group' => trim($cell('group')), 'name' => self::trimName($cell('desktop name')), 'city' => trim($cell('city')),
                'login' => trim($cell('login name today')), 'same' => in_array($same, ['yes', 'no'], true) ? $same : null,
                'same_raw' => trim($cell(self::SAME)), 'roles_raw' => $rolesRaw, 'roles' => $roles === false ? null : $roles,
            ];
        }
        fclose($handle);

        return ['rows' => $rows, 'errors' => $errors];
    }

    /** @return string|list<string>|null|false null = keep, 'out' = out of service, a role list, or false when not understood */
    private function parseRoles(string $value): string|array|null|false
    {
        $value = mb_strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        if ($value === self::OUT) {
            return 'out';
        }
        $roles = array_map('trim', explode('+', $value));
        foreach ($roles as $role) {
            if (! array_key_exists($role, AccessRoles::ROLES)) {
                return false;
            }
        }
        $roles = array_values(array_unique($roles));
        sort($roles);

        return $roles;
    }

    /**
     * Pairs database rows with file rows: same desktop name (exact, trimmed) and city, then the login name (today's or the one the
     * transfer gave). Rows that stay ambiguous are paired only when their answers are identical.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int, 2: int} matches by staff id, file rows unmatched, database rows unmatched
     */
    private function match(array $dbRows, array $fileRows): array
    {
        $buckets = [];
        foreach ($dbRows as $row) {
            $buckets[$row->name."\0".$row->city]['db'][] = $row;
        }
        foreach ($fileRows as $row) {
            $buckets[$row['name']."\0".$row['city']]['file'][] = $row;
        }
        $matches = [];
        $fileLeft = 0;
        $dbLeft = 0;
        foreach ($buckets as $bucket) {
            $db = $bucket['db'] ?? [];
            $file = $bucket['file'] ?? [];
            foreach ($file as $f => $fileRow) {
                $hits = array_keys(array_filter($db, fn ($d) => $fileRow['login'] !== '' && ($d->login === $fileRow['login'] || $d->transfer_login === $fileRow['login'])));
                if (count($hits) === 1) {
                    $matches[$db[$hits[0]]->id] = $fileRow;
                    unset($db[$hits[0]], $file[$f]);
                }
            }
            $answers = array_unique(array_map(fn ($r) => $r['same'].'|'.json_encode($r['roles']), $file));
            if (count($db) === count($file) && count($answers) <= 1) {
                foreach (array_values($db) as $i => $d) {
                    $matches[$d->id] = array_values($file)[$i];
                }
            } else {
                $fileLeft += count($file);
                $dbLeft += count($db);
            }
        }

        return [$matches, $fileLeft, $dbLeft];
    }

    // ------------------------------------------------------------------ apply

    /**
     * Applies the owner's decisions. Throws when the run must stop without changing anything; the caller owns the transaction
     * (rolled back for a dry run).
     *
     * @return array{counts: array<string, int>, owner: array<string, list<string>>}
     */
    public function apply(string $decisionsPath): array
    {
        $this->now = now('UTC')->format('Y-m-d H:i:s.u');
        $this->counts = [];
        $this->owner = [];
        $rows = $this->staffRows();
        $groups = $this->groups($rows);
        $repeated = array_filter($groups, fn ($g) => count($g) > 1);
        $file = $this->readFile($decisionsPath);
        $stop = [];
        $file['errors'] > 0 && $stop[] = "{$file['errors']} file rows have a role answer that is not understood";
        $unanswered = array_filter($file['rows'], fn ($r) => $r['same'] === null);
        $unanswered && $stop[] = count($unanswered).' file rows have no yes/no answer (groups '.$this->groupList($unanswered).')';
        [$matches, $fileLeft, $dbLeft] = $this->match($repeated === [] ? [] : array_merge(...array_values($repeated)), $file['rows']);
        $fileLeft > 0 && $stop[] = "{$fileLeft} file rows do not match the database";
        $dbLeft > 0 && $stop[] = "{$dbLeft} repeated-name rows of the database are not in the file";

        $persons = [];
        foreach ($groups as $group) {
            if (count($group) === 1) {
                $persons[] = ['kind' => 'single', 'group' => null, 'rows' => $group, 'decisions' => []];

                continue;
            }
            $yes = [];
            foreach ($group as $row) {
                $answer = $matches[$row->id] ?? null;
                if ($answer === null) {
                    continue;
                }
                if ($answer['same'] === 'yes') {
                    $yes[] = $row;
                } else {
                    $persons[] = ['kind' => 'no', 'group' => $answer['group'], 'rows' => [$row], 'decisions' => [$row->id => $answer['roles']]];
                }
            }
            if ($yes !== []) {
                $decisions = [];
                foreach ($yes as $row) {
                    $decisions[$row->id] = $matches[$row->id]['roles'];
                }
                $persons[] = ['kind' => 'yes', 'group' => $matches[$yes[0]->id]['group'], 'rows' => $yes, 'decisions' => $decisions];
            }
        }
        foreach ($persons as &$person) {
            $sets = array_unique(array_map(fn ($d) => implode('+', $d), array_filter($person['decisions'], 'is_array')));
            if (count($sets) > 1) {
                $stop[] = 'different role answers inside one person (group '.$person['group'].')';
            }
            $person['role_set'] = $sets === [] ? null : explode('+', reset($sets));
        }
        unset($person);
        if ($stop !== []) {
            throw new UnifyStopped($stop);
        }

        $this->count('accounts before', DB::table('web_accounts')->count());
        $plans = $this->plan($persons);
        $this->names($plans);
        foreach ($plans as $plan) {
            $this->merge($plan);
        }
        $this->rename($plans);
        foreach ($plans as $plan) {
            $this->finish($plan);
        }
        $this->count('accounts after', DB::table('web_accounts')->count());

        return ['counts' => $this->counts, 'owner' => $this->owner];
    }

    private function groupList(array $fileRows): string
    {
        $groups = array_unique(array_map(fn ($r) => (string) $r['group'], $fileRows));
        sort($groups, SORT_NATURAL);

        return implode(', ', $groups);
    }

    private function count(string $what, int $by = 1): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $by;
    }

    private function flag(string $reason, ?string $group): void
    {
        $this->owner[$reason][] = $group ?? 'single';
    }

    /** @return list<array<string, mixed>> */
    private function plan(array $persons): array
    {
        $plans = [];
        foreach ($persons as $person) {
            $rows = array_values(array_filter($person['rows'], fn ($r) => $r->account_id !== null));
            if (count($rows) !== count($person['rows'])) {
                $this->count('staff rows without an account (left alone)', count($person['rows']) - count($rows));
            }
            if ($rows === []) {
                continue;
            }
            $staffIds = array_map(fn ($r) => $r->id, $rows);
            $accountIds = array_values(array_unique(array_map(fn ($r) => $r->account_id, $rows)));
            $accounts = DB::table('web_accounts')->whereIn('id', $accountIds)->orderBy('id')->get()->keyBy('id');
            $foreign = DB::table('account_legacy_links')->whereIn('account_id', $accountIds)->whereNotIn('legacy_staff_user_id', $staffIds)->exists();
            if ($foreign) {
                $this->count('persons stopped: an account is linked to someone else');
                $this->flag('stopped: an account is also linked to another person', $person['group']);

                continue;
            }
            $used = $accounts->filter(fn ($a) => $a->email !== null || $a->password_hash !== null);
            if ($used->count() > 1) {
                $this->count('persons stopped: two or more accounts already used');
                $this->flag('stopped: two or more accounts already used online', $person['group']);

                continue;
            }
            $out = [];
            foreach ($rows as $row) {
                $out[$row->id] = ! $row->in_service || ($person['decisions'][$row->id] ?? null) === 'out';
            }
            $active = array_values(array_filter($rows, fn ($r) => ! $out[$r->id]));
            $kept = $used->isNotEmpty() ? (int) $used->keys()->first() : ($active[0] ?? $rows[0])->account_id;
            $plans[] = $person + [
                'rows' => $rows, 'out' => $out, 'active' => $active, 'kept' => $kept, 'accounts' => $accounts,
                'absorbed' => array_values(array_diff($accountIds, [$kept])),
            ];
        }

        return $plans;
    }

    /** Chooses every account's new name: the desktop spelling, city-prefixed for a person marked "no" or when the bare name is taken. */
    private function names(array &$plans): void
    {
        $involved = [];
        foreach ($plans as $plan) {
            foreach ($plan['accounts']->keys() as $id) {
                $involved[(int) $id] = true;
            }
        }
        $taken = [];
        foreach (DB::table('web_accounts')->get(['id', 'username']) as $a) {
            if (! isset($involved[(int) $a->id])) {
                $taken[mb_strtolower((string) $a->username)] = true;
            }
        }
        // Persons marked "yes" and single names first, so a bare name goes to them before any prefixed one is chosen.
        uksort($plans, fn ($a, $b) => [$plans[$a]['kind'] === 'no', $a] <=> [$plans[$b]['kind'] === 'no', $b]);
        foreach ($plans as &$plan) {
            $current = (string) $plan['accounts'][$plan['kept']]->username;
            $spellings = [];
            foreach ($plan['rows'] as $row) {
                $spellings[$row->name] = ($spellings[$row->name] ?? 0) + 1;
            }
            if (count($spellings) > 1) {
                $best = max($spellings);
                $top = array_keys(array_filter($spellings, fn ($n) => $n === $best));
                if (count($top) === 1) {
                    $spelling = (string) $top[0];
                    $this->count('spellings differed: majority spelling used');
                } else {
                    $first = array_values(array_filter($plan['active'] ?: $plan['rows'], fn ($r) => in_array($r->name, $top, true)))[0] ?? $plan['rows'][0];
                    $spelling = $first->name;
                    $this->count('spellings differed: spelling of the lowest city used');
                }
            } else {
                $spelling = (string) array_key_first($spellings);
            }
            $city = (($plan['active'][0] ?? null) ?? $plan['rows'][0])->city;
            $prefixed = $city.'.'.$spelling;
            if (! self::validName($spelling)) {
                $target = $current;
                $this->count('kept their old name: desktop name not accepted as a login name');
                $this->flag('desktop name not accepted as a login name (old name kept)', $plan['group']);
            } elseif ($plan['kind'] === 'no') {
                $target = $prefixed;
            } else {
                $target = isset($taken[mb_strtolower($spelling)]) ? $prefixed : $spelling;
                if ($target === $prefixed) {
                    $this->count('kept a city prefix: bare name taken');
                }
            }
            if ($target !== $current && ! self::validName($target)) {
                $target = $current;
                $this->count('kept their old name: desktop name not accepted as a login name');
                $this->flag('desktop name not accepted as a login name (old name kept)', $plan['group']);
            }
            if ($target !== $current && isset($taken[mb_strtolower($target)])) {
                $target = $current;
                $this->count('kept their old name: new name taken');
                $this->flag('new name already taken (old name kept)', $plan['group']);
            }
            if (isset($taken[mb_strtolower($target)])) {
                throw new UnifyStopped(['two accounts would share a login name (group '.($plan['group'] ?? 'single').')']);
            }
            $taken[mb_strtolower($target)] = true;
            $plan['target'] = $target;
            $plan['prefixed'] = $target === $prefixed;
        }
        unset($plan);
    }

    /** The login rules of the site: trimmed, 1–200 characters, valid UTF-8, no control characters, and no @ (that signs in by e-mail). */
    public static function validName(string $name): bool
    {
        return $name !== '' && $name === trim($name) && preg_match('//u', $name) === 1 && mb_strlen($name) <= 200 && strlen($name) <= 800
            && ! str_contains($name, '@') && preg_match('/\p{Cc}/u', $name) !== 1;
    }

    /** @return list<array{0: string, 1: string, 2: list<list<string>>}> every column holding a web account id, with its unique keys */
    private function references(): array
    {
        if ($this->references !== null) {
            return $this->references;
        }
        $approved = require base_path('database/schema/approved.php');
        $schema = json_decode((string) file_get_contents(base_path($approved['file'])), true, flags: JSON_THROW_ON_ERROR);
        $cache = [];
        foreach ($schema['tables'] as $table => $definition) {
            if (isset(self::GRANT_TABLES[$table]) || $table === 'account_legacy_links' || ! Schema::hasTable($table)) {
                continue;
            }
            foreach ($definition['columns'] as $column) {
                if (($column['references'] ?? null) === 'web_accounts') {
                    $uniques = array_values(array_filter($definition['unique'] ?? [], fn ($u) => in_array($column['name'], $u, true)));
                    $cache[] = [$table, $column['name'], $uniques];
                }
            }
        }

        return $this->references = $cache;
    }

    /** Moves everything of the absorbed accounts to the kept account, then deletes them. */
    private function merge(array $plan): void
    {
        if ($plan['absorbed'] === []) {
            return;
        }
        $kept = $plan['kept'];
        $this->count('persons merged');
        foreach ($plan['absorbed'] as $from) {
            $this->count('accounts absorbed');
            $this->count('links moved', DB::table('account_legacy_links')->where('account_id', $from)->update(['account_id' => $kept]));
            foreach (self::GRANT_TABLES as $table => $key) {
                $stamp = $table === 'account_city_capabilities' ? 'granted_at' : 'assigned_at';
                foreach (DB::table($table)->where('account_id', $from)->orderBy('id')->get() as $row) {
                    $mine = DB::table($table)->where('account_id', $kept)->where('city_id', $row->city_id)->where($key, $row->{$key})->first();
                    if ($mine === null) {
                        DB::table($table)->where('id', $row->id)->update(['account_id' => $kept]);
                    } else {
                        if ($row->revoked_at === null && $mine->revoked_at !== null) {
                            $values = [$stamp => $row->{$stamp}, 'revoked_at' => null];
                            $table !== 'account_city_tasks' && $values['decision_locator'] = $row->decision_locator;
                            DB::table($table)->where('id', $mine->id)->update($values);
                        }
                        DB::table($table)->where('id', $row->id)->delete();
                    }
                    $this->count('grant rows moved');
                }
            }
            foreach ($this->references() as [$table, $column, $uniques]) {
                if ($uniques === []) {
                    $this->count('other references repointed', DB::table($table)->where($column, $from)->update([$column => $kept]));

                    continue;
                }
                foreach (DB::table($table)->where($column, $from)->orderBy('id')->get() as $row) {
                    $clash = false;
                    foreach ($uniques as $unique) {
                        $query = DB::table($table)->where($column, $kept);
                        foreach (array_diff($unique, [$column]) as $other) {
                            $query->where($other, $row->{$other});
                        }
                        $clash = $clash || $query->exists();
                    }
                    if ($clash) {
                        DB::table($table)->where('id', $row->id)->delete();
                        $this->count('duplicate rows dropped ('.$table.')');
                    } else {
                        DB::table($table)->where('id', $row->id)->update([$column => $kept]);
                        $this->count('other references repointed');
                    }
                }
            }
            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->where('user_id', $from)->delete();
            }
            $left = DB::table('account_legacy_links')->where('account_id', $from)->exists();
            foreach ([...array_keys(self::GRANT_TABLES)] as $table) {
                $left = $left || DB::table($table)->where('account_id', $from)->exists();
            }
            foreach ($this->references() as [$table, $column]) {
                $left = $left || DB::table($table)->where($column, $from)->exists();
            }
            if ($left) {
                DB::table('web_accounts')->where('id', $from)->update(['disabled_at' => $this->now, 'updated_at' => $this->now]);
                $this->count('absorbed accounts left disabled (still referenced)');
            } else {
                DB::table('web_accounts')->where('id', $from)->delete();
                $this->count('absorbed accounts deleted');
            }
        }
    }

    /** Two steps, so a new name never clashes with an old one that is about to change. */
    private function rename(array $plans): void
    {
        $changing = array_filter($plans, fn ($p) => $p['target'] !== (string) $p['accounts'][$p['kept']]->username);
        foreach ($changing as $plan) {
            DB::table('web_accounts')->where('id', $plan['kept'])->update(['username' => 'unify.tmp.'.$plan['kept'].'.'.bin2hex(random_bytes(6))]);
        }
        foreach ($changing as $plan) {
            DB::table('web_accounts')->where('id', $plan['kept'])->update(['username' => $plan['target'], 'updated_at' => $this->now]);
            $this->count('accounts renamed');
            $plan['prefixed'] && $this->count('renamed with a city prefix');
        }
    }

    /** Credential, enabled state, grants per city and the audit event of the kept account. */
    private function finish(array $plan): void
    {
        $kept = $plan['kept'];
        $before = $plan['accounts'][$kept];
        $account = DB::table('web_accounts')->where('id', $kept)->first();
        $details = [];
        $changed = $plan['absorbed'] !== [] || (string) $before->username !== (string) $account->username;
        $details[] = ['field' => 'username', 'before' => (string) $before->username, 'after' => (string) $account->username];
        if ($plan['absorbed'] !== []) {
            $details[] = ['field' => 'absorbed_accounts', 'before' => null, 'after' => implode(',', $plan['absorbed'])];
            $details[] = ['field' => 'linked_desktop_users', 'before' => null, 'after' => (string) count($plan['rows'])];
        }

        // The credential is one of the person's in-service staff rows.
        $staff = array_map(fn ($r) => $r->id, $plan['active']);
        if ($staff !== [] && ! in_array((int) $account->credential_legacy_user_id, $staff, true)) {
            DB::table('web_accounts')->where('id', $kept)->update(['credential_legacy_user_id' => $staff[0], 'updated_at' => $this->now]);
            $details[] = ['field' => 'credential_legacy_user_id', 'before' => $account->credential_legacy_user_id, 'after' => $staff[0]];
            $changed = true;
            $this->count('credentials moved to an in-service row');
        }

        // Enabled when someone is still in service (an administrator's deliberate disable online is kept).
        $inService = $plan['active'] !== [];
        $enabled = $before->disabled_at === null;
        if ($inService && ! $enabled) {
            $sibling = $plan['accounts']->except([$kept])->contains(fn ($a) => $a->disabled_at === null);
            $deliberate = DB::table('account_audit_events')->where('subject_account_id', $kept)->where('event_type', 'accounts.disabled')->exists();
            $enabled = $sibling && ! $deliberate;
        }
        $enabled = $inService && $enabled;
        if ($enabled !== ($account->disabled_at === null)) {
            DB::table('web_accounts')->where('id', $kept)->update(['disabled_at' => $enabled ? null : $this->now, 'updated_at' => $this->now]);
            $details[] = ['field' => 'disabled', 'before' => $account->disabled_at === null ? 'no' : 'yes', 'after' => $enabled ? 'no' : 'yes'];
            $changed = true;
            $this->count($enabled ? 'accounts enabled' : 'accounts disabled');
        }

        // Grants per city.
        $cities = [];
        foreach ($plan['rows'] as $row) {
            $cities[$row->city_id]['code'] = $row->city;
            $cities[$row->city_id]['out'] = ($cities[$row->city_id]['out'] ?? true) && $plan['out'][$row->id];
        }
        if (! $inService) {
            // No row in service: no active grant is left in any city.
            foreach (array_keys(self::GRANT_TABLES) as $table) {
                foreach (DB::table($table)->where('account_id', $kept)->whereNull('revoked_at')->distinct()->pluck('city_id') as $city) {
                    $cities[(int) $city] ??= ['code' => (string) DB::table('cities')->where('id', $city)->value('code'), 'out' => true];
                }
            }
        }
        ksort($cities);
        $perCity = [];
        foreach ($cities as $city => $info) {
            $rolesBefore = $this->activeRoles($kept, $city);
            if ($info['out']) {
                $revoked = $this->revokeAll($kept, $city);
                $revoked > 0 && $this->count('cities emptied: out of service');
            } elseif ($plan['role_set'] !== null) {
                $this->rebuild($kept, $city, $plan['role_set']) && $this->count('cities with roles rebuilt');
            } else {
                $perCity[] = implode('+', $rolesBefore);
            }
            $rolesAfter = $this->activeRoles($kept, $city);
            if ($rolesBefore !== $rolesAfter) {
                $details[] = ['field' => 'roles.'.strtolower($info['code']), 'before' => implode('+', $rolesBefore), 'after' => implode('+', $rolesAfter)];
                $changed = true;
            }
        }
        if (count(array_unique($perCity)) > 1 && count($plan['rows']) > 1) {
            $this->count('persons with roles left per city, owner did not choose');
            $this->flag('roles left per city, owner did not choose', $plan['group']);
        }

        if ($changed) {
            $this->count('accounts changed');
            app(AccountAuditTrail::class)->record(null, 'account.provisioned', 'succeeded', subjectAccount: $kept, subjectType: 'account', subjectId: $kept,
                decision: self::DECISION, details: array_values(array_filter($details, fn ($d) => ($d['before'] ?? null) !== ($d['after'] ?? null))));
        }
    }

    /** @return list<string> */
    private function activeRoles(int $account, int $city): array
    {
        return DB::table('account_city_roles')->where('account_id', $account)->where('city_id', $city)->whereNull('revoked_at')
            ->orderBy('role')->pluck('role')->map(fn ($r) => (string) $r)->unique()->values()->all();
    }

    private function revokeAll(int $account, int $city): int
    {
        $n = 0;
        foreach (['account_city_roles' => 'roles revoked', 'account_city_capabilities' => 'capabilities revoked', 'account_city_tasks' => 'tasks revoked'] as $table => $what) {
            $done = DB::table($table)->where('account_id', $account)->where('city_id', $city)->whereNull('revoked_at')->update(['revoked_at' => $this->now]);
            $done > 0 && $this->count($what, $done);
            $n += $done;
        }

        return $n;
    }

    /** The person holds exactly these roles in the city, with the capabilities AccessRoles derives from them (as the transfer does). */
    private function rebuild(int $account, int $city, array $roles): bool
    {
        $changed = false;
        $capabilities = [];
        foreach ($roles as $role) {
            $capabilities = [...$capabilities, ...AccessRoles::capabilities($role)];
        }
        $capabilities = array_values(array_unique($capabilities));
        foreach ([['account_city_roles', 'role', $roles, 'assigned_at', 'roles'], ['account_city_capabilities', 'capability', $capabilities, 'granted_at', 'capabilities']] as [$table, $key, $wanted, $stamp, $what]) {
            $rows = DB::table($table)->where('account_id', $account)->where('city_id', $city)->get()->keyBy(fn ($r) => (string) $r->{$key});
            foreach ($rows as $value => $row) {
                if ($row->revoked_at === null && ! in_array($value, $wanted, true)) {
                    DB::table($table)->where('id', $row->id)->update(['revoked_at' => $this->now]);
                    $this->count("{$what} revoked");
                    $changed = true;
                }
            }
            foreach ($wanted as $value) {
                $row = $rows[$value] ?? null;
                if ($row === null) {
                    DB::table($table)->insert(['account_id' => $account, 'city_id' => $city, $key => $value, 'decision_locator' => self::DECISION, $stamp => $this->now, 'revoked_at' => null]);
                } elseif ($row->revoked_at !== null) {
                    DB::table($table)->where('id', $row->id)->update(['decision_locator' => self::DECISION, $stamp => $this->now, 'revoked_at' => null]);
                } else {
                    continue;
                }
                $this->count("{$what} added");
                $changed = true;
            }
        }

        return $changed;
    }
}
