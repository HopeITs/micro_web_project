<?php

namespace App\Console\Commands;

use App\Services\Staff\NotificationInboxService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Empties every notification box (owner, 21 December 2026; repeat after every data transfer, including the final cut-over): the unseen
 * notices addressed to an account and dated up to the box's horizon become seen. The shared visit and clearance copies are left alone
 * ("seen" there means the visit was done), and so are notices dated later, which are reminders nobody has been shown yet.
 */
class MarkNoticesSeen extends Command
{
    protected $signature = 'notices:mark-all-seen {--apply : write; without it only the counts are shown}';

    protected $description = 'Marks every notification already in an account\'s box as seen';

    public function handle(): int
    {
        $query = fn () => DB::table('web_notices')->whereNotNull('account_id')->where('seen', false)
            ->where('notice_date', '<=', now()->addDays(NotificationInboxService::AHEAD_DAYS)->toDateString());

        $this->table(['kind', 'unseen'], $query()->groupBy('kind')->orderBy('kind')->selectRaw('kind, COUNT(*) as n')->get()->map(fn ($r) => [$r->kind, $r->n])->all());
        $total = $query()->count();
        if (! $this->option('apply') || $total === 0) {
            $this->info("Unseen in boxes: {$total}. Nothing written.");

            return self::SUCCESS;
        }

        // The ids are kept (private storage) so the step can be undone.
        $ids = $query()->orderBy('id')->pluck('id');
        $file = 'notices-seen/'.now()->format('Ymd-His').'.txt';
        Storage::disk('local')->put($file, $ids->implode("\n")) || throw new \RuntimeException('The undo list could not be written; nothing changed.');
        DB::transaction(fn () => $ids->chunk(5000)->each(fn ($chunk) => DB::table('web_notices')->whereIn('id', $chunk->all())->update(['seen' => true])));
        $this->info("Marked seen: {$ids->count()}. Undo list: ".Storage::disk('local')->path($file));

        return self::SUCCESS;
    }
}
