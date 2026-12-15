<?php

declare(strict_types=1);

namespace App\Services\RestoredItems;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Finance\Fields;
use App\Services\Finance\Money;
use App\Services\ProjectNumberAllocator;
use App\Services\Staff\ProjectNotices;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X14: recovery lots and their partial dispositions. No loan, payment, disbursement or income is written here.
 * A later recovery points to the original purchase and the preceding disposition, preserving the whole chain.
 */
final class RestoredItemsService
{
    public const CURRENCIES = ['SYP', 'USD'];

    public const KINDS = ['sale', 'free', 'destroy'];

    public const MAX_ROWS = 100;

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private ProjectNotices $notices) {}

    public function cities(WebAccount $account, bool $manage = false): Collection
    {
        return $this->access->citiesWithAll($account, $manage
            ? ['projects.view', 'restored.view', 'restored.manage']
            : ['projects.view', 'restored.view']);
    }

    public function canManage(WebAccount $account, int $city): bool
    {
        return $this->access->check($account, $city, 'projects.view')
            && $this->access->check($account, $city, 'restored.view')
            && $this->access->check($account, $city, 'restored.manage');
    }

    public function project(WebAccount $account, int $id, bool $manage = false): object
    {
        $readable = $this->cities($account)->pluck('id')->all();
        $project = DB::table('projects')->where('id', $id)->whereNull('deleted_at')->whereIn('city_id', $readable ?: [0])->first();
        abort_if($project === null, 404);
        if ($manage && ! $this->canManage($account, (int) $project->city_id)) {
            $this->audit->record($account->id, 'access.denied', 'denied', (int) $project->city_id);
            abort(403);
        }
        $project->city_code = (string) DB::table('cities')->where('id', $project->city_id)->value('code');
        $project->display_number = ProjectNumberAllocator::display($project->city_code, (int) $project->project_number);
        $project->beneficiary = $this->notices->beneficiary($project);

        return $project;
    }

    /** Purchases and previously received allocations, each with its own remaining recoverable quantity. */
    public function purchases(WebAccount $account, int $projectId): Collection
    {
        $this->project($account, $projectId);
        $purchases = DB::table('purchases')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('id')->get();
        $recovered = DB::table('restored_items')->whereIn('purchase_id', $purchases->pluck('id'))
            ->whereNull('source_disposition_id')->whereNull('deleted_at')->groupBy('purchase_id')->selectRaw('purchase_id, SUM(quantity) as quantity')->pluck('quantity', 'purchase_id');
        $options = $purchases->map(function ($purchase) use ($recovered) {
            return (object) [
                'id' => (int) $purchase->id, 'purchase_id' => (int) $purchase->id, 'source_disposition_id' => null,
                'item_name' => $purchase->item_name, 'brand' => $purchase->brand, 'category_id' => $purchase->purchasing_category_id,
                'quantity' => $purchase->quantity, 'available_quantity' => $purchase->quantity === null ? null : max(0, (int) $purchase->quantity - (int) ($recovered[$purchase->id] ?? 0)),
                'price' => Money::canonical($purchase->price), 'currency' => $purchase->currency,
                'invoice_date' => Fields::day($purchase->invoice_date), 'invoice_number' => $purchase->invoice_number, 'trader_name' => $purchase->trader_name,
            ];
        });
        $received = DB::table('restored_dispositions as d')->join('restored_items as i', 'i.id', '=', 'd.restored_item_id')
            ->join('purchases as p', 'p.id', '=', 'i.purchase_id')->where('d.target_project_id', $projectId)->whereIn('d.kind', ['sale', 'free'])
            ->whereNull('d.deleted_at')->whereNull('i.deleted_at')->whereNull('p.deleted_at')->orderBy('d.id')
            ->get(['d.id as disposition_id', 'd.quantity as received_quantity', 'p.*']);
        $returns = DB::table('restored_items')->whereIn('source_disposition_id', $received->pluck('disposition_id'))->whereNull('deleted_at')
            ->groupBy('source_disposition_id')->selectRaw('source_disposition_id, SUM(quantity) as quantity')->pluck('quantity', 'source_disposition_id');
        $readable = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($received as $purchase) {
            $originalReadable = in_array((int) $purchase->city_id, $readable, true);
            $options->push((object) [
                'id' => (int) $purchase->id, 'purchase_id' => (int) $purchase->id, 'source_disposition_id' => (int) $purchase->disposition_id,
                'item_name' => $purchase->item_name, 'brand' => $purchase->brand, 'category_id' => $purchase->purchasing_category_id,
                'quantity' => (int) $purchase->received_quantity, 'available_quantity' => max(0, (int) $purchase->received_quantity - (int) ($returns[$purchase->disposition_id] ?? 0)),
                'price' => $originalReadable ? Money::canonical($purchase->price) : null, 'currency' => $originalReadable ? $purchase->currency : null,
                'invoice_date' => $originalReadable ? Fields::day($purchase->invoice_date) : '', 'invoice_number' => $originalReadable ? $purchase->invoice_number : null,
                'trader_name' => $originalReadable ? $purchase->trader_name : null,
            ]);
        }

        return $options;
    }

    /** All rows commit together; the same account/key/payload returns the first successful result. */
    public function recover(WebAccount $account, int $projectId, array $rows, string $operationKey): array
    {
        return $this->recoverRows($account, $projectId, $rows, $operationKey, false);
    }

    /** Reviewed historical manifests may retain missing dates; ordinary UI recovery stays strict. */
    public function recoverHistorical(WebAccount $account, int $projectId, array $rows, string $operationKey): array
    {
        return $this->recoverRows($account, $projectId, $rows, $operationKey, true);
    }

    private function recoverRows(WebAccount $account, int $projectId, array $rows, string $operationKey, bool $historical): array
    {
        $this->project($account, $projectId, true);
        $this->rowCount($rows);
        $this->validOperationKey($operationKey);
        $rows = array_values($rows);
        $normalized = [];
        foreach ($rows as $index => $row) {
            is_array($row) || $this->fail('rows.'.$index, 'invalid');
            $path = 'rows.'.$index.'.';
            $purchaseId = $this->optionalId($row['purchase_id'] ?? null, $path.'purchase_id');
            $sourceId = $this->optionalId($row['source_disposition_id'] ?? null, $path.'source_disposition_id');
            $payload = $this->valuation($row, $path) + [
                'purchase_id' => $purchaseId, 'source_disposition_id' => $sourceId,
                'quantity' => $this->quantity($row['quantity'] ?? null, $path.'quantity'),
                'recovered_on' => $this->date($row['recovered_on'] ?? null, $path.'recovered_on', ! $historical),
            ];
            if ($purchaseId === null && $sourceId === null) {
                $payload['purchase'] = $this->historicalPurchase($row, $payload['quantity'], $path);
            }
            $normalized[] = $payload;
        }
        $requestHash = $this->fingerprint(['project_id' => $projectId, 'rows' => $normalized, 'historical' => $historical]);

        return DB::transaction(function () use ($account, $projectId, $normalized, $operationKey, $requestHash, $historical) {
            // Serializes this account's operation keys even if a retry names a different project.
            DB::table('web_accounts')->where('id', $account->id)->lockForUpdate()->first();
            AccountAccess::forget();
            DB::table('projects')->where('id', $projectId)->lockForUpdate()->first();
            $project = $this->project($account, $projectId, true);
            $keys = $this->keys($account, $historical ? 'recover-import' : 'recover', $operationKey, count($normalized));
            if (($replay = $this->replay('restored_items', $keys, $requestHash)) !== null) {
                return $replay;
            }
            $sourceIds = array_values(array_filter(array_column($normalized, 'source_disposition_id')));
            $sourceLots = DB::table('restored_dispositions')->whereIn('id', $sourceIds)->pluck('restored_item_id')->all();
            sort($sourceLots, SORT_NUMERIC);
            DB::table('restored_items')->whereIn('id', $sourceLots)->orderBy('id')->lockForUpdate()->get();
            $sources = DB::table('restored_dispositions')->whereIn('id', $sourceIds)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $purchaseIds = array_values(array_filter(array_column($normalized, 'purchase_id')));
            $sourcePurchaseIds = DB::table('restored_items')->whereIn('id', $sourceLots)->pluck('purchase_id')->all();
            $purchaseIds = array_unique([...$purchaseIds, ...$sourcePurchaseIds]);
            $purchases = DB::table('purchases')->whereIn('id', $purchaseIds)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $ids = [];
            foreach ($normalized as $index => $row) {
                $path = 'rows.'.$index.'.';
                $source = $row['source_disposition_id'] === null ? null : $sources->get($row['source_disposition_id']);
                $purchase = null;
                if ($row['source_disposition_id'] !== null) {
                    ($source !== null && (int) $source->target_project_id === $projectId && in_array($source->kind, ['sale', 'free'], true)) || $this->fail($path.'source_disposition_id', 'source');
                    $sourceLot = DB::table('restored_items')->where('id', $source->restored_item_id)->whereNull('deleted_at')->first();
                    $sourceLot !== null || $this->fail($path.'source_disposition_id', 'source');
                    $purchase = $purchases->get($sourceLot->purchase_id);
                    ($row['purchase_id'] === null || (int) $row['purchase_id'] === (int) $sourceLot->purchase_id) || $this->fail($path.'purchase_id', 'source');
                    $used = (int) DB::table('restored_items')->where('source_disposition_id', $source->id)->whereNull('deleted_at')->sum('quantity');
                    $row['quantity'] <= (int) $source->quantity - $used || $this->fail($path.'quantity', 'quantity_available');
                    ($source->occurred_on === null || $row['recovered_on'] === null || $row['recovered_on'] >= Fields::day($source->occurred_on)) || $this->fail($path.'recovered_on', 'date_sequence');
                } elseif ($row['purchase_id'] !== null) {
                    $purchase = $purchases->get($row['purchase_id']);
                    ($purchase !== null && (int) $purchase->project_id === $projectId && (int) $purchase->city_id === (int) $project->city_id) || $this->fail($path.'purchase_id', 'purchase');
                    $used = (int) DB::table('restored_items')->where('purchase_id', $purchase->id)->whereNull('source_disposition_id')->whereNull('deleted_at')->sum('quantity');
                    ($purchase->quantity !== null && $row['quantity'] <= (int) $purchase->quantity - $used) || $this->fail($path.'quantity', 'quantity_available');
                } else {
                    $purchaseData = $row['purchase'];
                    $purchaseId = DB::table('purchases')->insertGetId($purchaseData + [
                        'city_id' => $project->city_id, 'project_id' => $projectId, 'is_historical' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $purchase = (object) ($purchaseData + ['id' => $purchaseId]);
                }
                $purchase !== null || $this->fail($path.'purchase_id', 'purchase');
                $id = DB::table('restored_items')->insertGetId([
                    'city_id' => $project->city_id, 'purchase_id' => $purchase->id, 'source_project_id' => $projectId,
                    'source_disposition_id' => $row['source_disposition_id'], 'quantity' => $row['quantity'], 'recovered_on' => $row['recovered_on'],
                    'description' => $row['description'], 'current_new_price' => $row['current_new_price'], 'current_used_price' => $row['current_used_price'],
                    'currency' => $row['currency'], 'priced_on' => $row['priced_on'], 'notes' => $row['notes'],
                    'operation_key' => $keys[$index], 'request_hash' => $requestHash, 'lock_version' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $ids[] = (int) $id;
            }
            $this->audit->record($account->id, 'restored.recovered', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId,
                details: [['field' => 'recovery_lots', 'before' => null, 'after' => implode(',', $ids)]]);

            return $ids;
        }, 3);
    }

    public function dispose(WebAccount $account, array $rows, string $operationKey): array
    {
        return $this->disposeRows($account, $rows, $operationKey, false);
    }

    /** Historical sale date/amount can be genuinely unknown; no financial posting is made. */
    public function disposeHistorical(WebAccount $account, array $rows, string $operationKey): array
    {
        return $this->disposeRows($account, $rows, $operationKey, true);
    }

    private function disposeRows(WebAccount $account, array $rows, string $operationKey, bool $historical): array
    {
        $this->rowCount($rows);
        $this->validOperationKey($operationKey);
        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            is_array($row) || $this->fail('rows.'.$index, 'invalid');
            $path = 'rows.'.$index.'.';
            $kind = $this->text($row['kind'] ?? null, $path.'kind', 12);
            in_array($kind, self::KINDS, true) || $this->fail($path.'kind', 'kind');
            $target = $this->optionalId($row['target_project_id'] ?? null, $path.'target_project_id');
            $recipient = $this->text($row['recipient_name'] ?? null, $path.'recipient_name', 255);
            ($kind !== 'destroy' || ($target === null && $recipient === null)) || $this->fail($path.'target_project_id', 'target');
            ($kind === 'destroy' || ($target !== null xor $recipient !== null) || ($historical && $target === null && $recipient === null)) || $this->fail($path.'target_project_id', 'target');
            $amount = $this->money($row['amount'] ?? null, $path.'amount');
            ($kind === 'sale' || $amount === null) || $this->fail($path.'amount', 'amount');
            ($historical || $kind !== 'sale' || $amount !== null) || $this->fail($path.'amount', 'amount');
            $currency = $this->currency($row['currency'] ?? null, $path.'currency', $amount !== null);
            $normalized[] = [
                'item_id' => $this->quantity($row['item_id'] ?? null, $path.'item_id', PHP_INT_MAX),
                'quantity' => $this->quantity($row['quantity'] ?? null, $path.'quantity'), 'kind' => $kind,
                'target_project_id' => $target, 'recipient_name' => $recipient, 'amount' => $amount, 'currency' => $currency,
                'occurred_on' => $this->date($row['occurred_on'] ?? null, $path.'occurred_on', ! $historical),
                'notes' => $this->text($row['notes'] ?? null, $path.'notes', 10000),
                'lock_version' => $this->quantity($row['lock_version'] ?? null, $path.'lock_version', PHP_INT_MAX),
            ];
        }
        count(array_unique(array_column($normalized, 'item_id'))) === count($normalized) || $this->fail('rows', 'duplicate_item');
        $requestHash = $this->fingerprint(['rows' => $normalized, 'historical' => $historical]);

        return DB::transaction(function () use ($account, $normalized, $operationKey, $requestHash, $historical) {
            DB::table('web_accounts')->where('id', $account->id)->lockForUpdate()->first();
            AccountAccess::forget();
            $itemIds = array_column($normalized, 'item_id');
            $projectIds = DB::table('restored_items')->whereIn('id', $itemIds)->whereNull('deleted_at')->pluck('source_project_id')->all();
            $projectIds = array_unique([...$projectIds, ...array_filter(array_column($normalized, 'target_project_id'))]);
            DB::table('projects')->whereIn('id', $projectIds)->orderBy('id')->lockForUpdate()->get();
            $items = DB::table('restored_items')->whereIn('id', $itemIds)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $keys = $this->keys($account, $historical ? 'dispose-import' : 'dispose', $operationKey, count($normalized));
            foreach ($normalized as $row) {
                $item = $items->get($row['item_id']);
                abort_if($item === null, 404);
                $this->project($account, (int) $item->source_project_id, true);
                if ($row['target_project_id'] !== null) {
                    $this->project($account, $row['target_project_id'], true);
                }
            }
            if (($replay = $this->replay('restored_dispositions', $keys, $requestHash)) !== null) {
                return $replay;
            }
            $ids = [];
            foreach ($normalized as $index => $row) {
                $path = 'rows.'.$index.'.';
                $item = $items->get($row['item_id']);
                (int) $item->lock_version === $row['lock_version'] || $this->fail($path.'lock_version', 'stale');
                $balance = $this->balance((int) $item->id, (int) $item->quantity);
                $row['quantity'] <= $balance || $this->fail($path.'quantity', 'quantity_available');
                ($item->recovered_on === null || $row['occurred_on'] === null || $row['occurred_on'] >= Fields::day($item->recovered_on)) || $this->fail($path.'occurred_on', 'date_sequence');
                $id = DB::table('restored_dispositions')->insertGetId([
                    'restored_item_id' => $item->id, 'city_id' => $item->city_id, 'kind' => $row['kind'], 'quantity' => $row['quantity'],
                    'target_project_id' => $row['target_project_id'], 'recipient_name' => $row['recipient_name'], 'amount' => $row['amount'], 'currency' => $row['currency'],
                    'occurred_on' => $row['occurred_on'], 'notes' => $row['notes'], 'operation_key' => $keys[$index], 'request_hash' => $requestHash,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('restored_items')->where('id', $item->id)->update(['lock_version' => $row['lock_version'] + 1, 'updated_at' => now()]);
                $ids[] = (int) $id;
                $this->audit->record($account->id, 'restored.disposed', 'succeeded', (int) $item->city_id, subjectType: 'application_entity', subjectId: (int) $item->source_project_id,
                    details: [['field' => 'disposition', 'before' => null, 'after' => $id.':'.$row['kind'].':'.$row['quantity']]]);
            }

            return $ids;
        }, 3);
    }

    public function detail(WebAccount $account, int $id): array
    {
        $readable = $this->cities($account)->pluck('id')->map(fn ($city) => (int) $city)->all();
        $item = DB::table('restored_items')->where('id', $id)->whereIn('city_id', $readable ?: [0])->whereNull('deleted_at')->first();
        abort_if($item === null, 404);
        $project = $this->project($account, (int) $item->source_project_id);
        $source = $this->projectLabel($project);
        $purchase = DB::table('purchases')->where('id', $item->purchase_id)->whereNull('deleted_at')->first();
        abort_if($purchase === null, 404);
        $purchaseReadable = in_array((int) $purchase->city_id, $readable, true);
        $item->item_name = $purchase->item_name;
        $item->brand = $purchase->brand;
        $item->category_id = $purchase->purchasing_category_id;
        $category = DB::table('purchasing_categories')->where('id', $purchase->purchasing_category_id)->first(['name_ar', 'name_en']);
        $item->category_ar = $category?->name_ar;
        $item->category_en = $category?->name_en;
        $item->purchase_price = $purchaseReadable ? Money::canonical($purchase->price) : null;
        $item->purchase_currency = $purchaseReadable ? $purchase->currency : null;
        $item->invoice_date = $purchaseReadable ? Fields::day($purchase->invoice_date) : '';
        $item->invoice_number = $purchaseReadable ? $purchase->invoice_number : null;
        $item->trader_name = $purchaseReadable ? $purchase->trader_name : null;
        $item->original_project_id = $purchaseReadable ? (int) $purchase->project_id : null;
        $item->source_project_number = $source->project_number;
        $item->source_city_code = $source->city_code;
        $item->source_beneficiary = $source->beneficiary;
        $dispositions = DB::table('restored_dispositions')->where('restored_item_id', $id)->whereNull('deleted_at')->orderBy('occurred_on')->orderBy('id')->get();
        $targetProjects = DB::table('projects')->whereIn('id', $dispositions->pluck('target_project_id')->filter())->whereIn('city_id', $readable ?: [0])->whereNull('deleted_at')->get()->keyBy('id');
        $targetLabels = $this->projectLabels($targetProjects);
        foreach ($dispositions as $disposition) {
            $target = $disposition->target_project_id === null ? null : $targetProjects->get($disposition->target_project_id);
            $disposition->target_project = $target === null ? null : $targetLabels->get($target->id);
            $disposition->target_project_number = $disposition->target_project?->project_number;
            $disposition->target_city_code = $disposition->target_project?->city_code;
            $disposition->target_beneficiary = $disposition->target_project?->beneficiary;
            if ($disposition->target_project_id !== null && $target === null) {
                $disposition->target_project_id = null;
                $disposition->notes = null;
            }
        }
        $previousItem = $item->source_disposition_id === null ? null : DB::table('restored_dispositions as d')->join('restored_items as i', 'i.id', '=', 'd.restored_item_id')
            ->where('d.id', $item->source_disposition_id)->whereIn('i.city_id', $readable ?: [0])->whereNull('d.deleted_at')->whereNull('i.deleted_at')
            ->first(['i.id', 'i.source_project_id']);
        $previousProject = $previousItem === null ? null : DB::table('projects')->where('id', $previousItem->source_project_id)->whereIn('city_id', $readable ?: [0])->whereNull('deleted_at')->first();
        $returnedLots = DB::table('restored_items as i')->join('purchases as p', 'p.id', '=', 'i.purchase_id')
            ->whereIn('i.source_disposition_id', $dispositions->pluck('id'))->whereIn('i.city_id', $readable ?: [0])->whereNull('i.deleted_at')->whereNull('p.deleted_at')->orderBy('i.id')
            ->get(['i.id', 'i.source_disposition_id', 'i.source_project_id', 'i.quantity', 'i.recovered_on', 'p.item_name']);
        $returnedProjects = DB::table('projects')->whereIn('id', $returnedLots->pluck('source_project_id'))->whereIn('city_id', $readable ?: [0])->whereNull('deleted_at')->get()->keyBy('id');
        $returnedLabels = $this->projectLabels($returnedProjects);
        $returnedLots = $returnedLots->filter(fn ($lot) => $returnedProjects->has($lot->source_project_id))->values();
        foreach ($returnedLots as $lot) {
            $lot->source_project = $returnedLabels->get($lot->source_project_id);
            $lot->source_city_code = $lot->source_project->city_code;
            $lot->source_project_number = $lot->source_project->project_number;
        }
        $previousId = $previousProject === null ? null : (int) $previousItem->id;
        $item->previous_item_id = $previousId;
        if ($previousId === null) {
            $item->source_disposition_id = null;
        }
        if (! $purchaseReadable) {
            $item->purchase_id = null;
        }

        return [
            'item' => $item, 'source_project' => $source, 'dispositions' => $dispositions,
            'balance' => $this->balance($id, (int) $item->quantity), 'canManage' => $this->canManage($account, (int) $item->city_id),
            'previous_item_id' => $previousId, 'previous_project' => $previousProject === null ? null : $this->projectLabel($previousProject),
            'returned_lots' => $returnedLots,
        ];
    }

    /** A receiving city can see its own allocation without being granted the donor city's beneficiary file. */
    public function projectPanel(WebAccount $account, int $projectId): array
    {
        $project = $this->project($account, $projectId);
        $readable = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $recovered = DB::table('restored_items as i')->join('purchases as p', 'p.id', '=', 'i.purchase_id')
            ->where('i.source_project_id', $projectId)->whereIn('i.city_id', $readable ?: [0])->whereNull('i.deleted_at')->whereNull('p.deleted_at')->orderBy('i.id')
            ->get(['i.id', 'i.city_id', 'i.quantity', 'i.recovered_on', 'i.description', 'i.lock_version', 'i.current_new_price', 'i.current_used_price', 'i.currency', 'p.item_name']);
        $used = DB::table('restored_dispositions')->whereIn('restored_item_id', $recovered->pluck('id'))->whereNull('deleted_at')
            ->groupBy('restored_item_id')->selectRaw('restored_item_id, SUM(quantity) as quantity')->pluck('quantity', 'restored_item_id');
        foreach ($recovered as $item) {
            $item->balance = (int) $item->quantity - (int) ($used[$item->id] ?? 0);
        }
        $received = DB::table('restored_dispositions as d')->join('restored_items as i', 'i.id', '=', 'd.restored_item_id')
            ->join('purchases as p', 'p.id', '=', 'i.purchase_id')->where('d.target_project_id', $projectId)->whereIn('d.kind', ['sale', 'free'])
            ->whereNull('d.deleted_at')->whereNull('i.deleted_at')->whereNull('p.deleted_at')->orderBy('d.id')
            ->get(['d.id', 'd.restored_item_id', 'd.city_id', 'd.kind', 'd.quantity', 'd.amount', 'd.currency', 'd.occurred_on', 'i.source_project_id', 'p.item_name', 'i.description']);
        $returned = DB::table('restored_items')->whereIn('source_disposition_id', $received->pluck('id'))->whereNull('deleted_at')
            ->groupBy('source_disposition_id')->selectRaw('source_disposition_id, SUM(quantity) as quantity')->pluck('quantity', 'source_disposition_id');
        $sourceProjects = DB::table('projects')->whereIn('id', $received->pluck('source_project_id'))->whereIn('city_id', $readable ?: [0])->whereNull('deleted_at')->get()->keyBy('id');
        $sourceLabels = $this->projectLabels($sourceProjects);
        foreach ($received as $item) {
            $item->returned_quantity = (int) ($returned[$item->id] ?? 0);
            $item->available_quantity = (int) $item->quantity - $item->returned_quantity;
            $source = $sourceProjects->get($item->source_project_id);
            $item->source_project = $source === null ? null : $sourceLabels->get($source->id);
            // The id is needed only for a link to a source that the current account may actually open.
            if ($source === null) {
                $item->source_project_id = null;
                $item->restored_item_id = null;
            }
        }

        return ['project' => $this->projectLabel($project), 'received' => $received, 'recovered' => $recovered];
    }

    public function update(WebAccount $account, int $id, array $fields, int $version): void
    {
        $item = $this->detail($account, $id)['item'];
        $this->project($account, (int) $item->source_project_id, true);
        $allowed = ['description', 'current_new_price', 'current_used_price', 'currency', 'priced_on', 'notes'];
        array_diff(array_keys($fields), $allowed) === [] || $this->fail('fields', 'immutable');
        $current = array_intersect_key((array) $item, array_flip($allowed));
        $current['current_new_price'] = Money::canonical($current['current_new_price'] ?? null);
        $current['current_used_price'] = Money::canonical($current['current_used_price'] ?? null);
        $payload = $this->valuation(array_replace($current, $fields), 'fields.');
        DB::transaction(function () use ($account, $id, $version, $item, $payload) {
            DB::table('web_accounts')->where('id', $account->id)->lockForUpdate()->first();
            AccountAccess::forget();
            DB::table('projects')->where('id', $item->source_project_id)->lockForUpdate()->first();
            $this->project($account, (int) $item->source_project_id, true);
            $stored = DB::table('restored_items')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($stored === null, 404);
            (int) $stored->lock_version === $version || $this->fail('version', 'stale');
            $changes = AccountAuditTrail::changes($stored, $payload);
            if ($changes === null) {
                return;
            }
            DB::table('restored_items')->where('id', $id)->update($payload + ['lock_version' => $version + 1, 'updated_at' => now()]);
            $this->audit->record($account->id, 'restored.updated', 'succeeded', (int) $stored->city_id, subjectType: 'application_entity', subjectId: (int) $stored->source_project_id, details: $changes);
        }, 3);
    }

    private function projectLabel(object $project): object
    {
        $code = (string) DB::table('cities')->where('id', $project->city_id)->value('code');

        return (object) [
            'id' => (int) $project->id, 'city_id' => (int) $project->city_id, 'project_number' => (int) $project->project_number,
            'city_code' => $code, 'number' => ProjectNumberAllocator::display($code, (int) $project->project_number),
            'beneficiary' => $this->notices->beneficiary($project),
        ];
    }

    /** Same primary-beneficiary choice as ProjectNotices, batched for a project's incoming/outgoing allocations. */
    private function projectLabels(Collection $projects): Collection
    {
        if ($projects->isEmpty()) {
            return collect();
        }
        $cities = DB::table('cities')->whereIn('id', $projects->pluck('city_id'))->get(['id', 'code'])->keyBy('id');
        $people = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')
            ->whereIn('a.project_id', $projects->pluck('id'))->whereNull('a.deleted_at')
            ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')
            ->get(['a.project_id', 'p.first_name', 'p.last_name', 'p.father_name'])->groupBy('project_id');

        return $projects->mapWithKeys(function ($project) use ($cities, $people) {
            $person = $people->get($project->id)?->first();
            $code = $cities->get($project->city_id)?->code;

            return [(int) $project->id => (object) [
                'id' => (int) $project->id, 'city_id' => (int) $project->city_id, 'project_number' => (int) $project->project_number,
                'city_code' => $code, 'number' => ProjectNumberAllocator::display((string) $code, (int) $project->project_number),
                'beneficiary' => $person === null ? '' : trim(trim(($person->first_name ?? '').' '.($person->last_name ?? '')).' ابن/ة '.($person->father_name ?? '')),
            ]];
        });
    }

    private function balance(int $id, int $quantity): int
    {
        return $quantity - (int) DB::table('restored_dispositions')->where('restored_item_id', $id)->whereNull('deleted_at')->sum('quantity');
    }

    private function historicalPurchase(array $row, int $recoveredQuantity, string $path): array
    {
        $name = $this->text($row['item_name'] ?? null, $path.'item_name', 255);
        $name !== null || $this->fail($path.'item_name', 'item_name');
        $quantity = Fields::blank($row['purchase_quantity'] ?? null) ? $recoveredQuantity : $this->quantity($row['purchase_quantity'], $path.'purchase_quantity');
        $quantity >= $recoveredQuantity || $this->fail($path.'quantity', 'quantity_available');
        $category = $this->optionalId($row['category_id'] ?? null, $path.'category_id');
        ($category === null || DB::table('purchasing_categories')->where('id', $category)->exists()) || $this->fail($path.'category_id', 'category');
        $price = $this->money($row['purchase_price'] ?? null, $path.'purchase_price');

        return [
            'item_name' => $name, 'brand' => null, 'purchasing_category_id' => $category, 'quantity' => $quantity,
            'price' => $price, 'currency' => $this->currency($row['purchase_currency'] ?? null, $path.'purchase_currency', $price !== null),
            'invoice_date' => $this->date($row['invoice_date'] ?? null, $path.'invoice_date'),
            'invoice_number' => $this->text($row['invoice_number'] ?? null, $path.'invoice_number', 100),
            'trader_name' => $this->text($row['trader_name'] ?? null, $path.'trader_name', 255),
        ];
    }

    private function valuation(array $row, string $path): array
    {
        $new = $this->money($row['current_new_price'] ?? null, $path.'current_new_price');
        $used = $this->money($row['current_used_price'] ?? null, $path.'current_used_price');

        return [
            'description' => $this->text($row['description'] ?? null, $path.'description', 10000),
            'current_new_price' => $new, 'current_used_price' => $used,
            'currency' => $this->currency($row['currency'] ?? null, $path.'currency', $new !== null || $used !== null),
            'priced_on' => $this->date($row['priced_on'] ?? null, $path.'priced_on'),
            'notes' => $this->text($row['notes'] ?? null, $path.'notes', 10000),
        ];
    }

    private function text(mixed $value, string $field, int $limit): ?string
    {
        if (Fields::blank($value)) {
            return null;
        }
        is_string($value) || $this->fail($field, 'invalid');
        $value = trim($value);
        mb_strlen($value) <= $limit || $this->fail($field, 'text');

        return $value === '' ? null : $value;
    }

    private function quantity(mixed $value, string $field, int $max = 999999999): int
    {
        (is_string($value) || is_int($value)) || $this->fail($field, 'quantity');
        $number = Money::normalize((string) $value);
        (preg_match('/\A[0-9]{1,19}\z/', $number) === 1 && bccomp($number, '1', 0) >= 0 && bccomp($number, (string) $max, 0) <= 0) || $this->fail($field, 'quantity');

        return (int) $number;
    }

    private function optionalId(mixed $value, string $field): ?int
    {
        return Fields::blank($value) ? null : $this->quantity($value, $field, PHP_INT_MAX);
    }

    private function money(mixed $value, string $field): ?string
    {
        if (Fields::blank($value)) {
            return null;
        }
        (is_string($value) || is_int($value)) || $this->fail($field, 'money');
        $number = Money::normalize((string) $value);
        (Money::isDecimal($number, 2) && strlen(explode('.', $number)[0]) <= 13) || $this->fail($field, 'money');

        return Money::canonical($number);
    }

    private function currency(mixed $value, string $field, bool $required): ?string
    {
        $currency = $this->text($value, $field, 3);
        (($currency === null && ! $required) || in_array($currency, self::CURRENCIES, true)) || $this->fail($field, 'currency');

        return $currency;
    }

    private function date(mixed $value, string $field, bool $required = false): ?string
    {
        $date = $this->text($value, $field, 10);
        (($date === null && ! $required) || Fields::isDate($date)) || $this->fail($field, 'date');

        return $date;
    }

    private function validOperationKey(string $key): void
    {
        (preg_match('/\A[A-Za-z0-9_\-:.]{16,128}\z/', $key) === 1) || $this->fail('operationKey', 'operation');
    }

    private function rowCount(array $rows): void
    {
        (count($rows) >= 1 && count($rows) <= self::MAX_ROWS) || $this->fail('rows', 'rows');
    }

    private function keys(WebAccount $account, string $action, string $key, int $count): array
    {
        return array_map(fn ($index) => hash('sha256', $account->id.':'.$action.':'.$key.':'.$index), range(0, $count - 1));
    }

    private function fingerprint(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** A truncated/extended/reordered replay is refused as a different request, rather than partially applied. */
    private function replay(string $table, array $keys, string $requestHash): ?array
    {
        $existing = DB::table($table)->whereIn('operation_key', $keys)->orderBy('id')->get()->keyBy('operation_key');
        if ($existing->isEmpty()) {
            return null;
        }
        $existing->count() === count($keys) || $this->fail('operationKey', 'operation_reused');
        $ids = [];
        foreach ($keys as $key) {
            $row = $existing->get($key);
            ($row !== null && $row->deleted_at === null && hash_equals($row->request_hash, $requestHash)) || $this->fail('operationKey', 'operation_reused');
            $ids[] = (int) $row->id;
        }

        return $ids;
    }

    private function fail(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => __('restored.errors.'.$key)]);
    }
}
