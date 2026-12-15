<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RestoredItems\RestoredItemsWorkbookReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

final class ReviewRestoredItemsWorkbook extends Command
{
    protected $signature = 'restored:review {file : Original XLSX workbook; read only}';

    protected $description = 'Write a private review report from every restored-items workbook sheet without importing anything';

    public function handle(RestoredItemsWorkbookReview $review): int
    {
        $report = $review->review((string) $this->argument('file'));
        $directory = storage_path('app/private/restored-items-review/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory, 0700, true);
        $path = $directory.'/review.json';
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        chmod($path, 0600);
        $this->table(['Sheet', 'Candidate rows', 'Incomplete rows', 'Reference rows'], array_map(fn ($name, $s) => [$name, $s['material_candidates'], $s['incomplete_rows'], $s['reference_rows']], array_keys($report['sheets']), $report['sheets']));
        $this->info('Review candidates: '.$report['candidate_count'].'. No rows imported.');
        $this->line('Private report: '.$path);

        return self::SUCCESS;
    }
}
