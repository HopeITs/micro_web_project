<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AccountAuditTrail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * X13.4 (schema v1.16): applies the reviewed table that matches checklist visitors (checklist_members) to site accounts. For each row with an
 * account it sets `checklist_members.account_id`, and gives the account the visitor's Arabic name as `display_name_ar` when it has none.
 * An account that already holds a different Arabic name keeps it and the row is reported. Nothing is written without --apply.
 * File, two shapes: `member_id,account_id` (ids of THIS database), or the stable `city,legacy_id,username[,name_ar]` (the desktop visitor id of
 * the city + the account's user name), which stays true after a fresh transfer of the desktop data: the owner's rule is that every real-data
 * sync re-applies it (docs/operations/account-unification.md). `--export=FILE` writes the stable file from the mapping now in the database.
 * No password is read or changed.
 */
final class MapChecklistVisitors extends Command
{
    protected $signature = 'visitors:map {file? : The reviewed CSV} {--apply : Write the mapping (otherwise only report)} {--decision= : Evidence reference recorded in the audit} {--export= : Write the stable file from the mapping now in the database, then stop}';

    protected $description = 'Match checklist visitors to site accounts from a reviewed table and copy their Arabic names to the accounts';

    public function handle(): int
    {
        $decision = (string) ($this->option('decision') ?: 'visitor-map:'.now('UTC')->format('Ymd'));
        if (! AccountAuditTrail::validDecision($decision)) {
            $this->error('The decision reference may use letters, digits and _ : / . - only.');

            return self::FAILURE;
        }
        if ((string) $this->option('export') !== '') {
            return $this->export((string) $this->option('export'));
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || ($handle = fopen($file, 'rb')) === false) {
            $this->error('The file was not found.');

            return self::FAILURE;
        }
        $header = array_map(fn ($h) => trim((string) $h, "\xEF\xBB\xBF \t"), (array) fgetcsv($handle));
        $mi = array_search('member_id', $header, true);
        $ai = array_search('account_id', $header, true);
        $rows = [];
        $skippedEarly = 0;
        if ($mi !== false && $ai !== false) {
            while (($r = fgetcsv($handle)) !== false) {
                if (trim((string) ($r[$ai] ?? '')) !== '') {
                    $rows[(int) $r[$mi]] = (int) $r[$ai];
                }
            }
        } elseif (count(array_intersect(['city', 'legacy_id', 'username'], $header)) === 3) {
            // The stable shape: survives a fresh transfer of the desktop data (desktop visitor id + user name, not database ids).
            $ci = array_search('city', $header, true);
            $li = array_search('legacy_id', $header, true);
            $ui = array_search('username', $header, true);
            $ni = array_search('name_ar', $header, true);
            $cities = DB::table('cities')->pluck('id', 'code');
            while (($r = fgetcsv($handle)) !== false) {
                $memberId = DB::table('lookup_legacy_map')->where('lookup_table', 'checklist_members')->where('city_id', $cities[$r[$ci] ?? ''] ?? 0)->where('legacy_id', (int) ($r[$li] ?? 0))->value('lookup_id');
                $account = DB::table('web_accounts')->where('username', (string) ($r[$ui] ?? ''))->value('id');
                $name = $ni === false ? '' : trim((string) ($r[$ni] ?? ''));
                if ($memberId === null || $account === null) {
                    $this->warn(($r[$ci] ?? '?').' desktop visitor '.($r[$li] ?? '?').' / '.($r[$ui] ?? '?').': not found, skipped');
                    $skippedEarly++;

                    continue;
                }
                if ($name !== '' && $name !== trim((string) DB::table('checklist_members')->where('id', $memberId)->value('name_ar'))) {
                    $this->warn(($r[$ci] ?? '?').' desktop visitor '.($r[$li] ?? '?').': the desktop name changed since the table was written, skipped');
                    $skippedEarly++;

                    continue;
                }
                $rows[(int) $memberId] = (int) $account;
            }
        } else {
            $this->error('The header must be member_id,account_id or city,legacy_id,username.');

            return self::FAILURE;
        }
        fclose($handle);

        $apply = (bool) $this->option('apply');
        $counts = ['mapped' => 0, 'names copied' => 0, 'name kept (different)' => 0, 'skipped' => $skippedEarly];
        DB::beginTransaction();
        try {
            foreach ($rows as $memberId => $accountId) {
                $member = DB::table('checklist_members')->where('id', $memberId)->first();
                $account = DB::table('web_accounts')->where('id', $accountId)->first();
                if ($member === null || $account === null) {
                    $this->warn("member {$memberId} / account {$accountId}: not found, skipped");
                    $counts['skipped']++;

                    continue;
                }
                $counts['mapped']++;
                DB::table('checklist_members')->where('id', $memberId)->update(['account_id' => $accountId, 'updated_at' => now()]);
                $name = trim((string) $member->name_ar);
                $held = trim((string) $account->display_name_ar);
                if ($held === '' && $name !== '') {
                    DB::table('web_accounts')->where('id', $accountId)->update(['display_name_ar' => $name, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                    $apply && app(AccountAuditTrail::class)->record(null, 'accounts.name_set', 'succeeded', subjectAccount: $accountId, subjectType: 'account', subjectId: $accountId, decision: $decision,
                        details: AccountAuditTrail::changes(['display_name_ar' => null], ['display_name_ar' => $name]));
                    $counts['names copied']++;
                } elseif ($held !== '' && $held !== $name) {
                    $this->line("account {$account->username} keeps «{$held}» (member {$memberId} is «{$name}»)");
                    $counts['name kept (different)']++;
                }
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($counts as $k => $v) {
            $this->line(sprintf('%-24s %d', $k, $v));
        }
        $this->info($apply ? 'Applied.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    /** The stable file: city code, the desktop id of the visitor, the account's user name, and the Arabic name to check against. */
    private function export(string $path): int
    {
        $rows = DB::table('checklist_members as m')->join('web_accounts as a', 'a.id', '=', 'm.account_id')->join('cities as c', 'c.id', '=', 'm.city_id')
            ->join('lookup_legacy_map as g', fn ($j) => $j->on('g.lookup_id', '=', 'm.id')->on('g.city_id', '=', 'm.city_id')->where('g.lookup_table', 'checklist_members'))
            ->orderBy('c.code')->orderBy('g.legacy_id')->get(['c.code', 'g.legacy_id', 'a.username', 'm.name_ar']);
        $h = fopen($path, 'wb');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, ['city', 'legacy_id', 'username', 'name_ar']);
        foreach ($rows as $r) {
            fputcsv($h, [$r->code, $r->legacy_id, $r->username, $r->name_ar]);
        }
        fclose($h);
        $this->info(count($rows).' rows written.');

        return self::SUCCESS;
    }
}
