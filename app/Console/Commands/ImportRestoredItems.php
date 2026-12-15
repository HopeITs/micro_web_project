<?php

namespace App\Console\Commands;

use App\Services\RestoredItems\RestoredItemsImport;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Final-stage import of a separately reviewed manifest. The default preview never writes business rows. */
class ImportRestoredItems extends Command
{
    protected $signature = 'restored:import {manifest : Path to the reviewed JSON manifest}
        {--account= : Existing active account id with permissions in every affected city}
        {--write : Commit the reviewed manifest instead of read-only preview}
        {--approval-sha= : Exact SHA-256 of the approved manifest file; required with --write}';

    protected $description = 'Validate a reviewed historical Restored Items manifest; write only with explicit matching approval SHA';

    public function handle(RestoredItemsImport $import): int
    {
        $account = (string) $this->option('account');
        if (! ctype_digit($account) || (int) $account < 1) {
            $this->error('Specify --account with an existing permitted account id.');

            return self::FAILURE;
        }
        try {
            $result = $import->importFile((string) $this->argument('manifest'), (int) $account, (bool) $this->option('write'), $this->option('approval-sha'));
        } catch (ValidationException $error) {
            foreach ($error->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->error($field.': '.$message);
                }
            }

            return self::FAILURE;
        } catch (HttpException $error) {
            $this->error('The selected account cannot access or manage an existing project required by the manifest ('.$error->getStatusCode().').');

            return self::FAILURE;
        }
        $this->info($result['mode'] === 'write' ? 'Reviewed historical import committed.' : 'Read-only preview passed; no rows were written.');
        $this->line('Manifest SHA-256: '.$result['sha256']);
        $this->table(['Entries', 'New items', 'Already imported', 'New dispositions', 'Existing dispositions', 'Historical purchases'], [[
            $result['entries'], $result['new_items'], $result['existing_items'], $result['new_dispositions'], $result['existing_dispositions'], $result['historical_purchases'],
        ]]);

        return self::SUCCESS;
    }
}
