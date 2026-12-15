<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\RestoredItems\RestoredItemsImport;
use App\Services\RestoredItems\RestoredItemsService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Reviewed synthetic manifests: dry-run isolation, approval binding, replay and recovery lineage. */
class RestoredItemsImportTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function account(): WebAccount
    {
        return WebAccount::where('username', 'role.administrator')->firstOrFail();
    }

    private function project(string $code): int
    {
        return (int) DB::table('projects')->where('city_id', DB::table('cities')->where('code', $code)->value('id'))->whereNull('deleted_at')->orderBy('id')->value('id');
    }

    private function refs(int $row): array
    {
        return [['sheet' => 'Synthetic', 'row' => $row, 'sha256' => hash('sha256', 'synthetic-row-'.$row)]];
    }

    private function manifest(): array
    {
        return ['version' => 1, 'entries' => [
            [
                'import_key' => hash('sha256', 'synthetic-first-item'), 'project_id' => $this->project('DAM'),
                'recovery' => ['item_name' => 'Synthetic chairs', 'purchase_quantity' => 2, 'purchase_price' => null, 'purchase_currency' => null, 'quantity' => 2, 'recovered_on' => null],
                'source_refs' => $this->refs(2),
                'dispositions' => [[
                    'import_key' => hash('sha256', 'synthetic-free-handover'), 'kind' => 'free', 'quantity' => 1,
                    'target_project_id' => $this->project('ALP'), 'occurred_on' => null, 'source_refs' => $this->refs(3),
                ]],
            ],
            [
                'import_key' => hash('sha256', 'synthetic-recovered-again'), 'project_id' => $this->project('ALP'),
                'recovery' => ['source_disposition_import_key' => hash('sha256', 'synthetic-free-handover'), 'quantity' => 1, 'recovered_on' => null],
                'source_refs' => $this->refs(4), 'dispositions' => [],
            ],
        ]];
    }

    private function file(array $manifest): string
    {
        $path = tempnam(sys_get_temp_dir(), 'x14-import-test-');
        $this->files[] = $path;
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $path;
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('The unapproved, conflicting or invalid manifest should have been refused.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
    }

    public function test_preview_resolves_virtual_lineage_without_inserts_updates_audits_or_guessed_data(): void
    {
        $counts = [DB::table('purchases')->count(), DB::table('restored_items')->count(), DB::table('restored_dispositions')->count(), DB::table('account_audit_events')->count()];
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/\A\s*(insert|update|delete)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $result = app(RestoredItemsImport::class)->importFile($this->file($this->manifest()), (int) $this->account()->id);
        $this->assertSame('dry-run', $result['mode']);
        $this->assertSame(2, $result['new_items']);
        $this->assertSame(1, $result['new_dispositions']);
        $this->assertSame(1, $result['historical_purchases']);
        $this->assertSame([], $writes);
        $this->assertSame($counts, [DB::table('purchases')->count(), DB::table('restored_items')->count(), DB::table('restored_dispositions')->count(), DB::table('account_audit_events')->count()]);
    }

    public function test_approved_import_is_atomic_preserves_nulls_tracks_source_and_replays_without_duplicates(): void
    {
        $file = $this->file($this->manifest());
        $account = $this->account();
        $import = app(RestoredItemsImport::class);
        $beforePurchases = DB::table('purchases')->count();
        $beforeLoans = DB::table('loans')->count();
        $beforePayments = DB::table('loan_installments')->count();
        $result = $import->importFile($file, (int) $account->id, true, hash_file('sha256', $file));
        $this->assertSame('write', $result['mode']);
        $this->assertSame(2, DB::table('restored_items')->count());
        $this->assertSame(1, DB::table('restored_dispositions')->count());
        $this->assertSame($beforePurchases + 1, DB::table('purchases')->count());
        $purchase = DB::table('purchases')->where('item_name', 'Synthetic chairs')->first();
        $this->assertTrue((bool) $purchase->is_historical);
        $this->assertNull($purchase->price);
        $this->assertNull($purchase->currency);
        $this->assertSame($beforeLoans, DB::table('loans')->count());
        $this->assertSame($beforePayments, DB::table('loan_installments')->count());
        $lots = DB::table('restored_items')->orderBy('id')->get();
        $disposition = DB::table('restored_dispositions')->first();
        $this->assertSame((int) $disposition->id, (int) $lots[1]->source_disposition_id);
        $this->assertSame((int) $purchase->id, (int) $lots[1]->purchase_id);
        $this->assertNull($lots[0]->recovered_on);
        $this->assertNull($disposition->occurred_on);
        $this->assertSame($this->refs(2), json_decode($lots[0]->source_refs, true)['rows']);
        $again = $import->importFile($file, (int) $account->id, true, hash_file('sha256', $file));
        $this->assertSame(0, $again['new_items']);
        $this->assertSame(2, $again['existing_items']);
        $this->assertSame($result['ids'], $again['ids']);
        $this->assertSame($beforePurchases + 1, DB::table('purchases')->count());
    }

    public function test_writes_require_exact_file_approval_and_a_changed_import_identity_is_not_overwritten(): void
    {
        $file = $this->file($this->manifest());
        $account = $this->account();
        $import = app(RestoredItemsImport::class);
        $this->invalid(fn () => $import->importFile($file, (int) $account->id, true));
        $this->invalid(fn () => $import->importFile($file, (int) $account->id, true, str_repeat('0', 64)));
        $this->assertSame(0, DB::table('restored_items')->count());
        $import->importFile($file, (int) $account->id, true, hash_file('sha256', $file));
        $changed = $this->manifest();
        $changed['entries'][0]['recovery']['notes'] = 'Changed after review';
        $changedFile = $this->file($changed);
        $this->invalid(fn () => $import->importFile($changedFile, (int) $account->id, true, hash_file('sha256', $changedFile)));
        $this->assertSame(2, DB::table('restored_items')->count());
        $this->assertNull(DB::table('restored_items')->orderBy('id')->value('notes'));
    }

    public function test_invalid_later_quantity_duplicate_keys_and_missing_projects_write_nothing(): void
    {
        $import = app(RestoredItemsImport::class);
        $account = $this->account();
        $before = DB::table('purchases')->count();
        $tooMany = $this->manifest();
        $tooMany['entries'][1]['recovery']['quantity'] = 2;
        $duplicate = $this->manifest();
        $duplicate['entries'][1]['import_key'] = $duplicate['entries'][0]['import_key'];
        $missing = $this->manifest();
        $missing['entries'][1]['project_id'] = 999999999;
        foreach ([$tooMany, $duplicate] as $manifest) {
            $file = $this->file($manifest);
            $this->invalid(fn () => $import->importFile($file, (int) $account->id, true, hash_file('sha256', $file)));
        }
        $this->artisan('restored:import', ['manifest' => $this->file($missing), '--account' => $account->id])->assertFailed();
        $this->assertSame(0, DB::table('restored_items')->count());
        $this->assertSame($before, DB::table('purchases')->count());
    }

    public function test_unknown_historical_sale_date_amount_and_recipient_do_not_relax_ordinary_ui_validation(): void
    {
        $manifest = $this->manifest();
        $manifest['entries'] = [$manifest['entries'][0]];
        $manifest['entries'][0]['dispositions'][0] = [
            'import_key' => hash('sha256', 'unknown-historical-sale'), 'kind' => 'sale', 'quantity' => 1,
            'occurred_on' => null, 'amount' => null, 'currency' => null, 'source_refs' => $this->refs(5),
        ];
        $file = $this->file($manifest);
        $account = $this->account();
        app(RestoredItemsImport::class)->importFile($file, (int) $account->id, true, hash_file('sha256', $file));
        $sale = DB::table('restored_dispositions')->first();
        $this->assertNull($sale->amount);
        $this->assertNull($sale->occurred_on);
        $this->assertNull($sale->recipient_name);
        $item = DB::table('restored_items')->first();
        $this->invalid(fn () => app(RestoredItemsService::class)->dispose($account, [[
            'item_id' => (int) $item->id, 'kind' => 'sale', 'quantity' => 1, 'recipient_name' => 'Synthetic new sale',
            'amount' => null, 'occurred_on' => null, 'lock_version' => (int) $item->lock_version,
        ]], hash('sha256', 'strict-ui-operation')));
        $this->assertSame(1, DB::table('restored_dispositions')->count());
    }
}
