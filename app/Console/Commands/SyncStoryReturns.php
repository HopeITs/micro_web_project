<?php

namespace App\Console\Commands;

use App\Services\Website\StoryService;
use Illuminate\Console\Command;

/** X12: takes in the stories the website dashboard returned (read only from the website database). Safe to run by cron every few minutes. */
class SyncStoryReturns extends Command
{
    protected $signature = 'story:sync-returns';

    protected $description = 'Mark the sent website stories that the dashboard returned with a note as returned';

    public function handle(StoryService $stories): int
    {
        $this->info('Stories returned: '.$stories->syncReturns());

        return self::SUCCESS;
    }
}
