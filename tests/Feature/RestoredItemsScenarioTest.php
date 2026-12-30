<?php

namespace Tests\Feature;

use App\Livewire\RestoredItemsEditor;
use App\Livewire\RestoredItemsList;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Finance\Money;
use App\Services\Finance\PurchasingService;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Papers\FinancePaper;
use App\Services\Papers\SaleContractPaper;
use App\Services\RestoredItems\RestoredItemsService;
use App\Services\RestoredItems\RestoredWorkbookPreview;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RestoredMaterialCategoriesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** X14: independent synthetic user scenarios for quantities, recovery lineage, city access and financial isolation. */
class RestoredItemsScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $operationSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function account(string $role = 'data-entry'): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function project(string $city = 'DAM'): object
    {
        return DB::table('projects')->where('city_id', DB::table('cities')->where('code', $city)->value('id'))
            ->where('application_stage', 'full')->whereNull('deleted_at')->orderBy('id')->first();
    }

    private function purchase(object $project, int $quantity = 5, ?string $price = '100'): int
    {
        return (int) DB::table('purchases')->insertGetId([
            'project_id' => $project->id, 'city_id' => $project->city_id, 'item_name' => 'كراسٍ تجريبية',
            'quantity' => $quantity, 'price' => $price, 'currency' => 'SYP', 'invoice_number' => 'X14-SYNTHETIC',
            'invoice_date' => '2026-01-02', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function operation(): string
    {
        return hash('sha256', 'x14-synthetic-operation-'.++$this->operationSequence);
    }

    private function recovery(int $purchase, int $quantity = 5, array $extra = []): array
    {
        return array_replace([
            'purchase_id' => $purchase, 'quantity' => (string) $quantity, 'recovered_on' => '2026-02-01',
            'description' => 'جيد', 'current_new_price' => '200', 'current_used_price' => '80',
            'currency' => 'SYP', 'priced_on' => '2026-02-01', 'notes' => 'مادة تجريبية',
        ], $extra);
    }

    private function disposition(int $item, string $kind, int $quantity, array $extra = []): array
    {
        return array_replace([
            'item_id' => $item, 'kind' => $kind, 'quantity' => (string) $quantity,
            'occurred_on' => '2026-03-01', 'lock_version' => (int) DB::table('restored_items')->where('id', $item)->value('lock_version'),
            'target_project_id' => null, 'recipient_name' => $kind === 'destroy' ? '' : 'جهة تجريبية',
            'amount' => $kind === 'sale' ? '150' : null, 'currency' => $kind === 'sale' ? 'SYP' : null,
            'notes' => 'عملية تجريبية',
        ], $extra);
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid inventory operation was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function denied(callable $action): void
    {
        try {
            $action();
            $this->fail('Unauthorized inventory operation was accepted.');
        } catch (HttpException $exception) {
            $this->assertContains($exception->getStatusCode(), [403, 404]);
        }
    }

    public function test_partial_sale_free_handover_and_destruction_preserve_the_remaining_quantity(): void
    {
        $account = $this->account();
        $project = $this->project();
        $purchase = $this->purchase($project, 7);
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($account, $project->id, [$this->recovery($purchase, 7)], $this->operation());

        foreach ([['sale', 2], ['free', 1], ['destroy', 1]] as [$kind, $quantity]) {
            $service->dispose($account, [$this->disposition($item, $kind, $quantity)], $this->operation());
        }

        $this->assertSame(7, (int) DB::table('restored_items')->where('id', $item)->value('quantity'));
        $used = (int) DB::table('restored_dispositions')->where('restored_item_id', $item)->whereNull('deleted_at')->sum('quantity');
        $this->assertSame(3, 7 - $used);
        $this->assertSame(['destroy' => 1, 'free' => 1, 'sale' => 2], DB::table('restored_dispositions')->where('restored_item_id', $item)->orderBy('kind')->pluck('quantity', 'kind')->map(fn ($n) => (int) $n)->all());
        $before = DB::table('restored_dispositions')->count();
        $this->invalid(fn () => $service->dispose($account, [$this->disposition($item, 'sale', 4)], $this->operation()));
        $this->assertSame($before, DB::table('restored_dispositions')->count());
    }

    public function test_first_recoveries_cannot_exceed_original_purchase_and_multiple_rows_are_atomic(): void
    {
        $account = $this->account();
        $project = $this->project();
        $purchase = $this->purchase($project, 5);
        $other = $this->purchase($project, 1);
        $service = app(RestoredItemsService::class);
        $this->invalid(fn () => $service->recover($account, $project->id, [$this->recovery($purchase, 2), $this->recovery($other, 2)], $this->operation()));
        $this->assertSame(0, DB::table('restored_items')->count());

        $service->recover($account, $project->id, [$this->recovery($purchase, 3)], $this->operation());
        $this->invalid(fn () => $service->recover($account, $project->id, [$this->recovery($purchase, 3)], $this->operation()));
        $this->assertSame(3, (int) DB::table('restored_items')->where('purchase_id', $purchase)->sum('quantity'));
    }

    public function test_multi_item_disposition_rolls_back_every_row_when_one_exceeds_stock(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        $items = $service->recover($account, $project->id, [$this->recovery($this->purchase($project, 2), 2), $this->recovery($this->purchase($project, 1), 1)], $this->operation());
        $this->invalid(fn () => $service->dispose($account, [$this->disposition($items[0], 'free', 1), $this->disposition($items[1], 'free', 2)], $this->operation()));
        $this->assertSame(0, DB::table('restored_dispositions')->count());
    }

    public function test_paid_and_free_reuse_can_be_recovered_again_without_a_new_purchase_or_expense(): void
    {
        $account = $this->account();
        $source = $this->project('DAM');
        $target = $this->project('ALP');
        $purchase = $this->purchase($source, 6);
        $service = app(RestoredItemsService::class);
        $counts = ['purchases' => DB::table('purchases')->count(), 'loans' => DB::table('loans')->count(), 'loan_installments' => DB::table('loan_installments')->count()];
        [$original] = $service->recover($account, $source->id, [$this->recovery($purchase, 6)], $this->operation());

        foreach (['sale', 'free'] as $kind) {
            [$delivery] = $service->dispose($account, [$this->disposition($original, $kind, 2, ['target_project_id' => $target->id, 'recipient_name' => ''])], $this->operation());
            [$returned] = $service->recover($account, $target->id, [$this->recovery($purchase, 1, ['source_disposition_id' => $delivery, 'recovered_on' => '2026-04-01'])], $this->operation());
            $record = DB::table('restored_items')->where('id', $returned)->first();
            $this->assertSame((int) $target->id, (int) $record->source_project_id);
            $this->assertSame((int) $target->city_id, (int) $record->city_id);
            $this->assertSame($purchase, (int) $record->purchase_id);
            $this->assertSame($delivery, (int) $record->source_disposition_id);
            $this->invalid(fn () => $service->recover($account, $target->id, [$this->recovery($purchase, 2, ['source_disposition_id' => $delivery, 'recovered_on' => '2026-04-01'])], $this->operation()));
        }
        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table.' changed while reusing stock.');
        }
    }

    public function test_idempotent_retry_reuses_result_but_changed_payload_cannot_reuse_key(): void
    {
        $account = $this->account();
        $project = $this->project();
        $purchase = $this->purchase($project, 5);
        $service = app(RestoredItemsService::class);
        $key = $this->operation();
        $row = $this->recovery($purchase, 4);
        $first = $service->recover($account, $project->id, [$row], $key);
        $this->assertSame($first, $service->recover($account, $project->id, [$row], $key));
        $this->assertSame(1, DB::table('restored_items')->count());
        $this->invalid(fn () => $service->recover($account, $project->id, [array_replace($row, ['quantity' => '1'])], $key));
        $this->invalid(fn () => $service->recover($account, $project->id, [$row, $row], $key));

        $movementKey = $this->operation();
        $movement = $this->disposition($first[0], 'sale', 1);
        $ids = $service->dispose($account, [$movement], $movementKey);
        $this->assertSame($ids, $service->dispose($account, [$movement], $movementKey));
        $this->invalid(fn () => $service->dispose($account, [array_replace($movement, ['amount' => '999'])], $movementKey));
        $this->assertSame(1, DB::table('restored_dispositions')->count());
    }

    public function test_cross_city_move_requires_management_in_both_cities(): void
    {
        $admin = $this->account('administrator');
        $source = $this->project('DAM');
        $target = $this->project('ALP');
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($admin, $source->id, [$this->recovery($this->purchase($source), 5)], $this->operation());
        $limited = app(AccountProvisioner::class)->createPlain('restored.dam', 'restored.dam@hcsyria.org', Hash::make('only-a-test-password'), 'test:x14');
        app(AccessRoles::class)->assign($limited, (int) $source->city_id, 'data-entry', 'test:x14');
        $this->actingAs($limited);
        $this->denied(fn () => $service->dispose($limited, [$this->disposition($item, 'free', 1, ['target_project_id' => $target->id, 'recipient_name' => ''])], $this->operation()));
        $this->assertSame(0, DB::table('restored_dispositions')->count());

        app(AccessRoles::class)->assign($limited, (int) $target->city_id, 'data-entry', 'test:x14');
        $service->dispose($limited, [$this->disposition($item, 'free', 1, ['target_project_id' => $target->id, 'recipient_name' => ''])], $this->operation());
        $this->assertSame(1, DB::table('restored_dispositions')->count());
    }

    public function test_only_owner_approved_roles_manage_restored_items_without_expanding_purchasing_rights(): void
    {
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        foreach (['administrator', 'data-entry', 'financial', 'logistics'] as $role) {
            $account = $this->account($role);
            $this->assertTrue($service->canManage($account, (int) $project->city_id), $role);
        }
        $this->assertNotContains('purchasing.manage', AccessRoles::capabilities('financial'));
        foreach (['legal', 'guest', 'media', 'monitoring', 'communication'] as $role) {
            $account = $this->account($role);
            $this->assertFalse($service->canManage($account, (int) $project->city_id), $role);
            $this->denied(fn () => $service->recover($account, $project->id, [$this->recovery($this->purchase($project), 1)], $this->operation()));
        }
        $this->assertSame(0, DB::table('restored_items')->count());
    }

    public function test_missing_or_unrelated_projects_and_deleted_projects_are_refused(): void
    {
        $account = $this->account();
        $source = $this->project('DAM');
        $other = $this->project('ALP');
        $service = app(RestoredItemsService::class);
        $purchase = $this->purchase($source);
        $this->denied(fn () => $service->recover($account, 99999999, [$this->recovery($purchase)], $this->operation()));
        $this->invalid(fn () => $service->recover($account, $other->id, [$this->recovery($purchase)], $this->operation()));
        [$item] = $service->recover($account, $source->id, [$this->recovery($purchase)], $this->operation());
        $this->denied(fn () => $service->dispose($account, [$this->disposition($item, 'free', 1, ['target_project_id' => 99999999, 'recipient_name' => ''])], $this->operation()));
        DB::table('projects')->where('id', $other->id)->update(['deleted_at' => now()]);
        $this->denied(fn () => $service->dispose($account, [$this->disposition($item, 'free', 1, ['target_project_id' => $other->id, 'recipient_name' => ''])], $this->operation()));
        $this->assertSame(0, DB::table('restored_dispositions')->count());
    }

    public function test_invalid_currencies_negative_quantities_and_precisions_are_rejected(): void
    {
        $account = $this->account();
        $project = $this->project();
        $purchase = $this->purchase($project);
        $service = app(RestoredItemsService::class);
        foreach ([['currency' => 'EUR'], ['quantity' => '-1'], ['quantity' => '1.5'], ['current_used_price' => '1.234'], ['current_used_price' => '-1']] as $invalid) {
            $this->invalid(fn () => $service->recover($account, $project->id, [$this->recovery($purchase, 1, $invalid)], $this->operation()));
        }
        $this->assertSame(0, DB::table('restored_items')->count());
        [$item] = $service->recover($account, $project->id, [$this->recovery($purchase, 5)], $this->operation());
        $this->invalid(fn () => $service->dispose($account, [$this->disposition($item, 'sale', 1, ['currency' => 'EUR'])], $this->operation()));
        $service->dispose($account, [$this->disposition($item, 'sale', 1, ['currency' => 'USD', 'amount' => '12.50'])], $this->operation());
        $this->assertSame('USD', DB::table('restored_dispositions')->where('restored_item_id', $item)->value('currency'));
        $this->assertSame('12.5', Money::canonical(DB::table('restored_dispositions')->where('restored_item_id', $item)->value('amount')));
    }

    public function test_stale_valuation_edit_cannot_overwrite_a_newer_edit(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($account, $project->id, [$this->recovery($this->purchase($project), 5)], $this->operation());
        $version = (int) DB::table('restored_items')->where('id', $item)->value('lock_version');
        $service->update($account, $item, ['notes' => 'تسعير أول', 'current_used_price' => '90', 'currency' => 'SYP'], $version);
        $this->invalid(fn () => $service->update($account, $item, ['notes' => 'صفحة قديمة', 'current_used_price' => '99', 'currency' => 'SYP'], $version));
        $this->assertSame('تسعير أول', DB::table('restored_items')->where('id', $item)->value('notes'));
        $this->assertSame(5, (int) DB::table('restored_items')->where('id', $item)->value('quantity'));
    }

    public function test_missing_historical_purchase_preserves_unknown_price_and_does_not_change_financial_papers(): void
    {
        $account = $this->account('administrator');
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        $beforeFinance = app(FinancePaper::class)->forPrint($account, $project->id, 'disbursement-request');
        $beforeSale = app(SaleContractPaper::class)->page($account, $project->id);
        $beforeLoan = DB::table('loans')->where('project_id', $project->id)->get()->toJson();
        $beforeInstalments = DB::table('loan_installments')->get()->toJson();

        $base = [
            'purchase_id' => null, 'item_name' => 'آلة تاريخية تجريبية', 'purchase_quantity' => '2', 'purchase_currency' => 'SYP',
            'purchase_price' => '', 'quantity' => '1', 'recovered_on' => '2026-02-01', 'current_new_price' => '',
            'current_used_price' => '', 'currency' => 'SYP', 'description' => 'بيانات تاريخية',
        ];
        [$unknown] = $service->recover($account, $project->id, [$base], $this->operation());
        $purchase = DB::table('purchases')->find(DB::table('restored_items')->where('id', $unknown)->value('purchase_id'));
        $this->assertNull($purchase->price, 'Unknown cost must not become a zero-cost purchase.');
        $this->assertTrue((bool) $purchase->is_historical);
        $this->assertSame(2, (int) $purchase->quantity);

        $service->recover($account, $project->id, [array_replace($base, ['item_name' => 'آلة قديمة بسعر معروف', 'purchase_price' => '7000000'])], $this->operation());
        $service->recover($account, $project->id, [array_replace($base, ['item_name' => 'آلة قديمة بسعر صفر', 'purchase_price' => '0'])], $this->operation());
        $zero = DB::table('purchases')->where('project_id', $project->id)->where('item_name', 'آلة قديمة بسعر صفر')->value('price');
        $this->assertSame('0', Money::canonical($zero));
        $afterFinance = app(FinancePaper::class)->forPrint($account, $project->id, 'disbursement-request');
        $this->assertSame($beforeFinance['invoice_total'], $afterFinance['invoice_total']);
        $this->assertSame($beforeFinance['invoices'], $afterFinance['invoices']);
        $this->assertSame($beforeSale, app(SaleContractPaper::class)->page($account, $project->id));
        $this->assertSame($beforeLoan, DB::table('loans')->where('project_id', $project->id)->get()->toJson());
        $this->assertSame($beforeInstalments, DB::table('loan_installments')->get()->toJson());
    }

    public function test_purchasing_cannot_delete_or_reduce_a_purchase_below_recovered_quantity(): void
    {
        $account = $this->account();
        $project = $this->project();
        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        app(LifecycleService::class)->recordInitial($project, LifecycleService::FINANCED);
        $purchase = $this->purchase($project, 5);
        app(RestoredItemsService::class)->recover($account, $project->id, [$this->recovery($purchase, 4)], $this->operation());
        $purchasing = app(PurchasingService::class);
        $items = $purchasing->items($project->id);
        $version = $purchasing->version($items);
        $this->invalid(fn () => $purchasing->delete($account, $project->id, $purchase, $version));
        $this->assertNull(DB::table('purchases')->where('id', $purchase)->value('deleted_at'));
        $rows = $items->map(fn ($item) => [
            'id' => $item->id, 'item_name' => $item->item_name, 'brand' => $item->brand,
            'category_id' => $item->purchasing_category_id, 'quantity' => (int) $item->id === $purchase ? '3' : (string) $item->quantity,
            'price' => (string) $item->price, 'currency' => $item->currency, 'invoice_date' => $item->invoice_date,
            'invoice_number' => $item->invoice_number, 'trader_name' => $item->trader_name,
        ])->all();
        $this->invalid(fn () => $purchasing->save($account, $project->id, $rows, $version));
        $this->assertSame(5, (int) DB::table('purchases')->where('id', $purchase)->value('quantity'));
    }

    public function test_saving_the_purchase_grid_preserves_unknown_historical_price_and_its_tracking_marker(): void
    {
        $account = $this->account();
        $project = $this->project();
        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        app(LifecycleService::class)->recordInitial($project, LifecycleService::FINANCED);
        $regular = $this->purchase($project, 1, '100');
        [$item] = app(RestoredItemsService::class)->recover($account, $project->id, [[
            'item_name' => 'آلة قديمة بسعر مجهول', 'purchase_quantity' => '1', 'purchase_price' => '', 'purchase_currency' => 'SYP',
            'quantity' => '1', 'recovered_on' => '2026-02-01', 'currency' => 'SYP',
        ]], $this->operation());
        $historical = (int) DB::table('restored_items')->where('id', $item)->value('purchase_id');
        $purchasing = app(PurchasingService::class);
        $items = $purchasing->items($project->id);
        $rows = $items->map(fn ($purchase) => [
            'id' => $purchase->id, 'item_name' => $purchase->item_name, 'brand' => $purchase->brand,
            'category_id' => $purchase->purchasing_category_id, 'quantity' => (string) $purchase->quantity,
            'price' => (int) $purchase->id === $regular ? '125' : (string) $purchase->price,
            'currency' => $purchase->currency, 'invoice_date' => $purchase->invoice_date,
            'invoice_number' => $purchase->invoice_number, 'trader_name' => $purchase->trader_name,
        ])->all();
        $purchasing->save($account, $project->id, $rows, $purchasing->version($items));
        $this->assertNull(DB::table('purchases')->where('id', $historical)->value('price'));
        $this->assertTrue((bool) DB::table('purchases')->where('id', $historical)->value('is_historical'));
        $this->assertSame('125', Money::canonical(DB::table('purchases')->where('id', $regular)->value('price')));
    }

    public function test_recovery_cannot_predate_a_known_project_handover(): void
    {
        $account = $this->account();
        $source = $this->project('DAM');
        $target = $this->project('ALP');
        $purchase = $this->purchase($source, 1);
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($account, $source->id, [$this->recovery($purchase, 1)], $this->operation());
        [$delivery] = $service->dispose($account, [$this->disposition($item, 'free', 1, ['target_project_id' => $target->id, 'recipient_name' => ''])], $this->operation());
        $this->invalid(fn () => $service->recover($account, $target->id, [$this->recovery($purchase, 1, ['source_disposition_id' => $delivery, 'recovered_on' => '2026-02-28'])], $this->operation()));
        $this->assertSame(1, DB::table('restored_items')->count());
    }

    public function test_list_create_and_detail_pages_render_in_arabic_and_english_and_nonreaders_are_refused(): void
    {
        $account = $this->account('administrator');
        $project = $this->project();
        [$item] = app(RestoredItemsService::class)->recover($account, $project->id, [$this->recovery($this->purchase($project), 5)], $this->operation());
        foreach (['ar', 'en'] as $locale) {
            $this->get('/'.$locale.'/restored-items')->assertOk()->assertSee(__('restored.title', [], $locale));
            $this->get('/'.$locale.'/restored-items/add')->assertOk()->assertSeeLivewire(RestoredItemsEditor::class);
            $this->get('/'.$locale.'/restored-items/'.$item)->assertOk()->assertSee('كراسٍ تجريبية');
        }
        $this->account('guest');
        $this->get('/ar/restored-items')->assertForbidden();
        $this->get('/ar/restored-items/add')->assertForbidden();
        $this->get('/ar/restored-items/'.$item)->assertStatus(404);
    }

    public function test_filtered_csv_contains_only_readable_matching_rows_and_token_is_single_use(): void
    {
        $admin = $this->account('administrator');
        $source = $this->project('DAM');
        $other = $this->project('ALP');
        $service = app(RestoredItemsService::class);
        foreach ([[$source, 'Only SYP here', 'SYP'], [$source, 'Only USD here', 'USD'], [$other, 'Other city material', 'SYP']] as [$project, $name, $currency]) {
            $purchase = $this->purchase($project, 1);
            DB::table('purchases')->where('id', $purchase)->update(['item_name' => $name]);
            $service->recover($admin, $project->id, [$this->recovery($purchase, 1, ['currency' => $currency])], $this->operation());
        }
        $reader = app(AccountProvisioner::class)->createPlain('restored.export', 'restored.export@hcsyria.org', Hash::make('only-a-test-password'), 'test:x14');
        // A newly provisioned account must complete first sign-in before downloading exports.
        DB::table('web_accounts')->where('id', $reader->id)->update(['password_changed_at' => now()]);
        $reader = $reader->fresh();
        foreach (['projects.view', 'restored.view', 'reports.export'] as $capability) {
            app(AccountProvisioner::class)->grant($reader, (int) $source->city_id, $capability, 'test:x14');
        }
        $this->actingAs($reader);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
        $page = Livewire::test(RestoredItemsList::class)->call('toggleFilterValue', 'currency', 'SYP')->call('exportTable', 'csv');
        $url = $page->effects['redirect'];
        $body = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Only SYP here', $body);
        $this->assertStringNotContainsString('Only USD here', $body);
        $this->assertStringNotContainsString('Other city material', $body);
        $this->get($url)->assertNotFound();

        app(AccountProvisioner::class)->revoke($reader, (int) $source->city_id, 'reports.export', 'test:x14');
        app(CityContext::class)->restrictTo([$source->city_id]);
        Livewire::test(RestoredItemsList::class)->call('exportTable', 'csv')->assertForbidden();
    }

    public function test_partial_lot_appears_in_each_applicable_status_filter(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($account, $project->id, [$this->recovery($this->purchase($project, 5), 5)], $this->operation());
        $service->dispose($account, [$this->disposition($item, 'sale', 1)], $this->operation());
        $service->dispose($account, [$this->disposition($item, 'free', 1)], $this->operation());
        app(CityContext::class)->restrictTo([$project->city_id]);
        foreach (['stock', 'sale', 'free'] as $status) {
            $page = Livewire::test(RestoredItemsList::class)->call('selectTab', $status);
            $this->assertSame([$item], collect($page->viewData('rows')->items())->pluck('id')->map(fn ($id) => (int) $id)->all(), $status);
        }
        $page = Livewire::test(RestoredItemsList::class)->call('selectTab', 'destroy');
        $this->assertSame(0, $page->viewData('rows')->total());
    }

    public function test_editor_uses_its_locked_selected_lot_despite_injected_public_form_keys(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        [$chosen, $other] = $service->recover($account, $project->id, [
            $this->recovery($this->purchase($project, 2), 2),
            $this->recovery($this->purchase($project, 2), 2),
        ], $this->operation());
        Livewire::test(RestoredItemsEditor::class, ['itemId' => $chosen])
            ->set('disposition.item_id', $other)->set('disposition.quantity', '2')->set('disposition.lock_version', 999)
            ->set('disposition.recipient_name', 'جهة تجريبية')->set('quantities.'.$chosen.'.quantity', '1')
            ->set('quantities.'.$chosen.'.amount', '10')->call('saveDisposition')->assertHasNoErrors();
        $this->assertDatabaseHas('restored_dispositions', ['restored_item_id' => $chosen, 'quantity' => 1]);
        $this->assertFalse(DB::table('restored_dispositions')->where('restored_item_id', $other)->exists());
    }

    public function test_editor_saves_valuation_with_its_version_and_rejects_identity_changes(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($account, $project->id, [$this->recovery($this->purchase($project, 2), 2)], $this->operation());
        $before = DB::table('restored_items')->where('id', $item)->first();
        $page = Livewire::test(RestoredItemsEditor::class, ['itemId' => $item])
            ->set('valuation.current_used_price', '45.50')->set('valuation.notes', 'تسعير محدث')->call('saveValuation')->assertHasNoErrors();
        $after = DB::table('restored_items')->where('id', $item)->first();
        $this->assertSame('45.5', Money::canonical($after->current_used_price));
        $this->assertSame('تسعير محدث', $after->notes);
        $this->assertGreaterThan((int) $before->lock_version, (int) $after->lock_version);
        $page->assertSet('valuation.lock_version', (int) $after->lock_version);
        $this->invalid(fn () => $service->update($account, $item, ['quantity' => 999], (int) $after->lock_version));
        $this->assertSame(2, (int) DB::table('restored_items')->where('id', $item)->value('quantity'));
    }

    public function test_editor_can_switch_from_external_sale_to_free_project_handover_without_submitting_hidden_sale_fields(): void
    {
        $account = $this->account();
        $source = $this->project('DAM');
        $target = $this->project('ALP');
        [$item] = app(RestoredItemsService::class)->recover($account, $source->id, [$this->recovery($this->purchase($source, 3), 3)], $this->operation());
        $page = Livewire::test(RestoredItemsEditor::class, ['itemId' => $item])
            ->set('disposition.recipient_name', 'جهة البيع')->set('quantities.'.$item.'.quantity', '1')->set('quantities.'.$item.'.amount', '20')
            ->call('saveDisposition')->assertHasNoErrors();
        $page->call('chooseTarget', (int) $target->id)->set('disposition.kind', 'free')->call('saveDisposition')->assertHasNoErrors();
        $free = DB::table('restored_dispositions')->where('restored_item_id', $item)->where('kind', 'free')->first();
        $this->assertNotNull($free);
        $this->assertSame((int) $target->id, (int) $free->target_project_id);
        $this->assertNull($free->recipient_name);
        $this->assertNull($free->amount);
        $this->assertNull($free->currency);
    }

    public function test_receiving_city_sees_its_allocation_without_the_source_beneficiary_invoice_or_cost(): void
    {
        $admin = $this->account('administrator');
        $source = $this->project('DAM');
        $target = $this->project('ALP');
        $sourcePerson = DB::table('project_applicants')->where('project_id', $source->id)->orderBy('id')->value('person_id');
        DB::table('people')->where('id', $sourcePerson)->update(['first_name' => 'PRIVATE-SOURCE-PERSON']);
        $purchase = $this->purchase($source, 2, '9876543');
        DB::table('purchases')->where('id', $purchase)->update(['invoice_number' => 'PRIVATE-SOURCE-INVOICE']);
        $service = app(RestoredItemsService::class);
        [$item] = $service->recover($admin, $source->id, [$this->recovery($purchase, 2)], $this->operation());
        [$delivery] = $service->dispose($admin, [$this->disposition($item, 'free', 1, ['target_project_id' => $target->id, 'recipient_name' => ''])], $this->operation());
        $reader = app(AccountProvisioner::class)->createPlain('restored.receiver', 'restored.receiver@hcsyria.org', Hash::make('only-a-test-password'), 'test:x14');
        foreach (['projects.view', 'restored.view'] as $capability) {
            app(AccountProvisioner::class)->grant($reader, (int) $target->city_id, $capability, 'test:x14');
        }
        $this->actingAs($reader);
        $panel = $service->projectPanel($reader, $target->id);
        $this->assertCount(1, $panel['received']);
        $received = $panel['received']->first();
        $this->assertSame($delivery, (int) $received->id);
        $this->assertSame(1, (int) $received->available_quantity);
        $this->assertNull($received->source_project);
        $this->assertNull($received->source_project_id);
        $this->assertNull($received->restored_item_id);
        $json = json_encode($panel, JSON_THROW_ON_ERROR);
        foreach (['PRIVATE-SOURCE-PERSON', 'PRIVATE-SOURCE-INVOICE', '9876543'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $options = $service->purchases($reader, $target->id)->where('source_disposition_id', $delivery);
        $this->assertCount(1, $options);
        $this->assertNull($options->first()->price);
        $this->assertNull($options->first()->invoice_number);
        $this->denied(fn () => $service->detail($reader, $item));
    }

    public function test_all_tab_updates_after_another_recovery_is_saved(): void
    {
        $account = $this->account();
        $project = $this->project();
        app(CityContext::class)->restrictTo([$project->city_id]);
        $service = app(RestoredItemsService::class);
        $service->recover($account, $project->id, [$this->recovery($this->purchase($project, 1), 1)], $this->operation());
        $this->assertSame(1, Livewire::test(RestoredItemsList::class)->viewData('listBar')['tabs'][0]['count']);
        $service->recover($account, $project->id, [$this->recovery($this->purchase($project, 1), 1)], $this->operation());
        $this->assertSame(2, Livewire::test(RestoredItemsList::class)->viewData('listBar')['tabs'][0]['count']);
    }

    public function test_project_selection_starts_one_row_closes_results_and_saves_back_to_the_list(): void
    {
        $this->account();
        $project = $this->project();
        $page = Livewire::test(RestoredItemsEditor::class)->set('search', '1000')->call('chooseProject', (int) $project->id)
            ->assertSet('search', '')->assertSet('projectId', (int) $project->id);
        $this->assertCount(1, $page->get('rows'));
        $this->assertSame([], $page->viewData('projectResults'));
        $page->set('rows.0.item_name', 'مادة إدخال سريع')->set('rows.0.quantity', '3')->call('saveRecovery')->assertHasNoErrors()
            ->assertRedirect(route('restored.index', ['locale' => app()->getLocale()]));
        $purchase = DB::table('purchases')->where('project_id', $project->id)->where('item_name', 'مادة إدخال سريع')->first();
        $this->assertSame(3, (int) $purchase->quantity);
        $this->assertTrue((bool) $purchase->is_historical);
        $this->assertNull($purchase->price);
    }

    public function test_changing_project_discards_previous_unsaved_rows_and_target_selection_closes_results(): void
    {
        $this->account('administrator');
        $source = $this->project();
        $target = $this->project('ALP');
        $page = Livewire::test(RestoredItemsEditor::class)->call('chooseProject', (int) $source->id)
            ->set('rows.0.item_name', 'مسودة للمشروع الأول')->call('changeProject')
            ->assertSet('projectId', null)->assertSet('rows', []);
        $page->call('chooseProject', (int) $target->id)->assertSet('rows.0.item_name', '');
        $page->set('targetSearch', '1000')->call('chooseTarget', (int) $source->id)->assertSet('targetSearch', '');
        $this->assertSame([], $page->viewData('targetResults'));
    }

    public function test_workbook_reference_categories_are_added_once_without_overwriting_existing_choices(): void
    {
        DB::table('purchasing_categories')->insert(['name_ar' => 'مفروشات', 'name_en' => 'Existing label', 'is_active' => false, 'sort_order' => 100]);
        $this->seed(RestoredMaterialCategoriesSeeder::class);
        $count = DB::table('purchasing_categories')->count();
        $this->seed(RestoredMaterialCategoriesSeeder::class);
        $this->assertSame($count, DB::table('purchasing_categories')->count());
        $this->assertSame(10, DB::table('purchasing_categories')->whereIn('name_ar', array_keys(RestoredMaterialCategoriesSeeder::CATEGORIES))->count());
        $this->assertDatabaseHas('purchasing_categories', ['name_ar' => 'مفروشات', 'name_en' => 'Existing label', 'is_active' => false]);
    }

    public function test_workbook_preview_is_read_only_scoped_and_rejects_stale_project_mapping(): void
    {
        Storage::fake('local');
        $admin = $this->account('administrator');
        $dam = $this->project('DAM');
        $alp = $this->project('ALP');
        $rows = [];
        foreach ([$dam, $alp] as $project) {
            $rows[] = ['project_id' => (int) $project->id, 'project_number' => (string) $project->project_number,
                'city_code' => DB::table('cities')->where('id', $project->city_id)->value('code'),
                'item_name' => 'معاينة اختبار', 'description' => '', 'category' => '', 'quantity' => 1, 'states' => ['بالمستودع'], 'prices' => []];
        }
        $rows[] = array_replace($rows[0], ['project_number' => '99999999']);
        Storage::disk('local')->put('restored-items-preview/current.json', json_encode(['preview_only' => true, 'rows' => $rows], JSON_THROW_ON_ERROR));
        $counts = [DB::table('purchases')->count(), DB::table('restored_items')->count(), DB::table('restored_dispositions')->count()];
        $preview = app(RestoredWorkbookPreview::class);
        $this->assertCount(2, $preview->rows($admin));
        $reader = app(AccountProvisioner::class)->createPlain('preview.dam', 'preview.dam@hcsyria.org', Hash::make('synthetic-preview-password'), 'test:preview');
        app(AccessRoles::class)->assign($reader, (int) $dam->city_id, 'data-entry', 'test:preview');
        $visible = $preview->rows($reader);
        $this->assertSame([(int) $dam->id], $visible->pluck('project_id')->all());
        $this->assertSame($counts, [DB::table('purchases')->count(), DB::table('restored_items')->count(), DB::table('restored_dispositions')->count()]);
    }

    public function test_excel_download_is_a_valid_workbook_of_the_filtered_materials(): void
    {
        $account = $this->account();
        $project = $this->project();
        app(CityContext::class)->restrictTo([$project->city_id]);
        $purchase = $this->purchase($project, 1);
        DB::table('purchases')->where('id', $purchase)->update(['item_name' => 'X14 workbook material']);
        app(RestoredItemsService::class)->recover($account, $project->id, [$this->recovery($purchase, 1)], $this->operation());
        $page = Livewire::test(RestoredItemsList::class)->set('search', 'X14 workbook material')->call('exportTable', 'xlsx');
        $response = $this->get($page->effects['redirect'])->assertOk();
        $bytes = $response->streamedContent();
        $this->assertStringStartsWith('PK', $bytes);
        $path = tempnam(sys_get_temp_dir(), 'x14-xlsx-');
        try {
            file_put_contents($path, $bytes);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path));
            $this->assertNotFalse($zip->locateName('xl/workbook.xml'));
            $strings = '';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (str_starts_with($zip->getNameIndex($i), 'xl/') && str_ends_with($zip->getNameIndex($i), '.xml')) {
                    $strings .= $zip->getFromIndex($i);
                }
            }
            $zip->close();
            $this->assertStringContainsString('X14 workbook material', $strings);
        } finally {
            is_file($path) && unlink($path);
        }
    }

    /** X17.3.2: the list screen keeps the picked rows' page and its checks, and gives no amount a currency that is not recorded. */
    public function test_the_list_screen_keeps_the_picked_rows_action_and_never_invents_a_currency(): void
    {
        $account = $this->account();
        $project = $this->project();
        $service = app(RestoredItemsService::class);
        [$a] = $service->recover($account, $project->id, [$this->recovery($this->purchase($project), 5)], $this->operation());
        [$b] = $service->recover($account, $project->id, [$this->recovery($this->purchase($project), 5)], $this->operation());
        app(CityContext::class)->restrictTo([$project->city_id]);
        $page = Livewire::test(RestoredItemsList::class)->assertSee('مادتان')->assertSeeHtml('disposePicked');
        $this->assertSame(1, substr_count($page->html(), '<h1'));
        $this->assertNull($page->viewData('screen')['currency']);
        $this->assertArrayNotHasKey('units', $page->viewData('screen')['card']);

        $page->call('disposePicked')->assertNoRedirect();
        $page->set('picked', [$a, $b])->call('disposePicked')->assertRedirectContains('/restored-items/');
        Livewire::test(RestoredItemsList::class)->set('picked', [$a])->call('selectTab', 'stock')->assertSet('picked', []);
        $page = Livewire::test(RestoredItemsList::class, ['project' => $project->id])->set('project', $project->id);
        $this->assertSame('project', $page->viewData('screen')['chips'][0]['key']);
        $page->set('project', null);
        $this->assertSame([], $page->viewData('screen')['chips']);

        // A reader has the list without the action, and is refused when it is called anyway.
        $this->account('national_viewer');
        $page = Livewire::test(RestoredItemsList::class)->assertDontSeeHtml('disposePicked')->assertDontSee(__('restored.add'));
        $page->call('openBatch', [$a])->assertForbidden();
    }

    public function test_the_editor_pages_keep_every_field_and_tell_the_page_when_something_is_saved(): void
    {
        $this->account();
        $project = $this->project();
        $page = Livewire::test(RestoredItemsEditor::class)->call('chooseProject', (int) $project->id)->assertSeeHtml('data-form-bar');
        foreach (['item_name', 'category_id', 'quantity', 'recovered_on', 'description', 'purchase_quantity', 'purchase_price', 'purchase_currency',
            'invoice_number', 'invoice_date', 'trader_name', 'current_new_price', 'current_used_price', 'currency', 'priced_on', 'notes'] as $field) {
            $page->assertSeeHtml('="rows.0.'.$field.'"');
        }
        $page->call('saveRecovery')->assertHasErrors('rows.0.item_name')->assertDispatched('form-errors');
        $page->call('changeProject')->assertDispatched('recovery-cleared');

        $account = auth()->user();
        [$item] = app(RestoredItemsService::class)->recover($account, $project->id, [$this->recovery($this->purchase($project, 2), 2)], $this->operation());
        $record = Livewire::test(RestoredItemsEditor::class, ['itemId' => $item]);
        foreach (['valuation.description', 'valuation.current_new_price', 'valuation.current_used_price', 'valuation.currency', 'valuation.priced_on', 'valuation.notes',
            'disposition.kind', 'disposition.occurred_on', 'disposition.currency', 'disposition.recipient_name', 'disposition.notes',
            'quantities.'.$item.'.quantity', 'quantities.'.$item.'.amount'] as $model) {
            $record->assertSeeHtml('="'.$model.'"');
        }
        $record->set('valuation.current_used_price', '-1')->call('saveValuation')->assertHasErrors('fields.current_used_price')->assertDispatched('form-errors')->assertNotDispatched('valuation-saved');
        $record->set('valuation.current_used_price', '10')->call('saveValuation')->assertHasNoErrors()->assertDispatched('valuation-saved')->assertNotDispatched('disposition-saved');
        $record->set('disposition.recipient_name', 'R')->set('quantities.'.$item.'.amount', '5')->set('quantities.'.$item.'.quantity', '9')->call('saveDisposition')->assertHasErrors('rows.0.quantity')->assertDispatched('form-errors');
        $record->set('quantities.'.$item.'.quantity', '1')->call('saveDisposition')
            ->assertHasNoErrors()->assertDispatched('disposition-saved');

        // A role that may only read gets text: nothing to type in and no save bar.
        $this->account('national_viewer');
        Livewire::test(RestoredItemsEditor::class, ['itemId' => $item])->assertSee('كراسٍ تجريبية')->assertDontSeeHtml('wire:model')->assertDontSeeHtml('data-form-bar');
    }
}
