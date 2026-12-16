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
 * File: CSV with a header and the columns member_id, account_id (other columns are for the reader). No password is read or changed.
 */
final class MapChecklistVisitors extends Command
{
    protected $signature = 'visitors:map {file : The reviewed CSV} {--apply : Write the mapping (otherwise only report)} {--decision= : Evidence reference recorded in the audit}';

    protected $description = 'Match checklist visitors to site accounts from a reviewed table and copy their Arabic names to the accounts';

    public function handle(): int
    {
        $decision = (string) ($this->option('decision') ?: 'visitor-map:'.now('UTC')->format('Ymd'));
        if (! AccountAuditTrail::validDecision($decision)) {
            $this->error('The decision reference may use letters, digits and _ : / . - only.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || ($handle = fopen($file, 'rb')) === false) {
            $this->error('The file was not found.');

            return self::FAILURE;
        }
        $header = array_map(fn ($h) => trim((string) $h, "\xEF\xBB\xBF \t"), (array) fgetcsv($handle));
        $mi = array_search('member_id', $header, true);
        $ai = array_search('account_id', $header, true);
        if ($mi === false || $ai === false) {
            $this->error('The header must have member_id and account_id.');

            return self::FAILURE;
        }
        $rows = [];
        while (($r = fgetcsv($handle)) !== false) {
            if (trim((string) ($r[$ai] ?? '')) !== '') {
                $rows[(int) $r[$mi]] = (int) $r[$ai];
            }
        }
        fclose($handle);

        $apply = (bool) $this->option('apply');
        $counts = ['mapped' => 0, 'names copied' => 0, 'name kept (different)' => 0, 'skipped' => 0];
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
}
