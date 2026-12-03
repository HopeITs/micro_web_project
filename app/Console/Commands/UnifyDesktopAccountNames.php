<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Staff\AccountUnifier;
use App\Services\Staff\UnifyStopped;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One account per person, named as on the desktop (owner decision, 3 December 2026). Run after every city is transferred and
 * reconciled; see docs/operations/account-unification.md. Prints counts and group numbers only, never names or e-mails.
 */
final class UnifyDesktopAccountNames extends Command
{
    protected $signature = 'accounts:unify-desktop-names
        {--review= : Write the review list of repeated desktop names (CSV) to this private path}
        {--decisions= : The owner\'s answered review list (CSV); required to apply, optional with --review to pre-fill answers}
        {--apply : Change the database (the default is a dry run that changes nothing)}
        {--dry-run : Report what would change and change nothing (default)}';

    protected $description = 'Give every web account its desktop user name and merge the accounts the owner confirmed as one person';

    public function handle(AccountUnifier $unifier): int
    {
        $review = $this->option('review');
        $decisions = $this->option('decisions');
        if ($this->option('apply') && $this->option('dry-run')) {
            $this->error('Choose --apply or --dry-run, not both.');

            return self::FAILURE;
        }
        try {
            if ($review !== null) {
                $counts = $unifier->writeReview((string) $review, $decisions === null ? null : (string) $decisions);
                $this->table(['review list', 'count'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
                $this->info('Review list written. It holds names and e-mails: keep it in the private run folder, never in git.');

                return self::SUCCESS;
            }
            if ($decisions === null) {
                $this->error('Give --review=<path.csv> to write the review list, or --decisions=<path.csv> to apply the owner\'s answers.');

                return self::FAILURE;
            }
            $apply = (bool) $this->option('apply');
            DB::beginTransaction();
            try {
                $result = $unifier->apply((string) $decisions);
                $apply ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (UnifyStopped $stopped) {
            $this->error('Stopped, nothing was changed:');
            foreach ($stopped->reasons as $reason) {
                $this->line('  - '.$reason);
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $counts = $result['counts'];
        $this->table(['account unification', 'count'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        foreach ($result['owner'] as $reason => $groups) {
            $groups = array_values(array_unique($groups));
            sort($groups, SORT_NATURAL);
            $this->warn(sprintf('For the owner: %s — %d (groups %s)', $reason, count($groups), implode(', ', $groups)));
        }
        if (($counts['accounts changed'] ?? 0) === 0) {
            $this->info('Nothing to change: the accounts are already unified.');
        }
        $this->info($apply ? 'Applied.' : 'Dry run: nothing was changed. Add --apply to change the database.');

        return self::SUCCESS;
    }
}
