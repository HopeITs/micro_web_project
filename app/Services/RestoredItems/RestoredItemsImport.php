<?php

declare(strict_types=1);

namespace App\Services\RestoredItems;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Finance\Fields;
use App\Services\Finance\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

/** A reviewed JSON manifest only: raw workbook matching never writes business rows. Preview is read-only. */
final class RestoredItemsImport
{
    public const MAX_BYTES = 8388608;

    public function __construct(private RestoredItemsService $items) {}

    public function importFile(string $path, int $accountId, bool $write = false, ?string $approvalSha = null): array
    {
        (is_file($path) && is_readable($path) && filesize($path) <= self::MAX_BYTES) || $this->fail('manifest', 'Choose a readable reviewed JSON manifest of at most 8 MiB.');
        $bytes = file_get_contents($path);
        ($bytes !== false && strlen($bytes) <= self::MAX_BYTES) || $this->fail('manifest', 'The manifest could not be read.');
        $sha = hash('sha256', $bytes);
        (! $write || ($approvalSha !== null && preg_match('/\A[a-f0-9]{64}\z/', $approvalSha) === 1 && hash_equals($sha, $approvalSha)))
            || $this->fail('approval_sha', 'Writing requires --approval-sha equal to the exact reviewed manifest SHA-256.');
        try {
            $manifest = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->fail('manifest', 'The manifest is not valid JSON.');
        }
        is_array($manifest) || $this->fail('manifest', 'The manifest must be an object.');
        $account = WebAccount::whereKey($accountId)->whereNull('disabled_at')->first();
        $account !== null || $this->fail('account', 'Choose an existing active account with Restored Items permissions.');
        $prepared = $this->prepare($account, $manifest);
        if (! $write) {
            return ['mode' => 'dry-run', 'sha256' => $sha] + $prepared['summary'];
        }

        return DB::transaction(function () use ($account, $manifest, $sha) {
            DB::table('web_accounts')->where('id', $account->id)->lockForUpdate()->first();
            AccountAccess::forget();
            $projects = $this->projectIds($manifest);
            DB::table('projects')->whereIn('id', $projects)->orderBy('id')->lockForUpdate()->get();
            // Repeat the read-only plan under the same locks used by the business service.
            $prepared = $this->prepare($account, $manifest);
            $ids = [];
            foreach ($prepared['plans'] as $plan) {
                $entry = $plan['entry'];
                if ($plan['existing_id'] !== null) {
                    $ids[$entry['import_key']] = $plan['existing_id'];

                    continue;
                }
                $recovery = $entry['recovery'];
                if (($recovery['source_disposition_import_key'] ?? null) !== null) {
                    $sourceId = DB::table('restored_dispositions')->where('import_key', $recovery['source_disposition_import_key'])->whereNull('deleted_at')->value('id');
                    $sourceId !== null || $this->fail('source_disposition_import_key', 'The reviewed preceding handover has not been imported.');
                    $recovery['source_disposition_id'] = (int) $sourceId;
                    unset($recovery['source_disposition_import_key']);
                }
                [$id] = $this->items->recoverHistorical($account, $entry['project_id'], [$recovery], hash('sha256', 'restored-import:item:'.$entry['import_key']));
                DB::table('restored_items')->where('id', $id)->update([
                    'import_key' => $entry['import_key'], 'source_refs' => $this->provenance($plan['hash'], $entry['source_refs']),
                ]);
                $ids[$entry['import_key']] = $id;
                foreach ($entry['dispositions'] as $disposition) {
                    $row = $disposition;
                    unset($row['import_key'], $row['source_refs']);
                    $row['item_id'] = $id;
                    $row['lock_version'] = (int) DB::table('restored_items')->where('id', $id)->value('lock_version');
                    [$dispositionId] = $this->items->disposeHistorical($account, [$row], hash('sha256', 'restored-import:disposition:'.$disposition['import_key']));
                    DB::table('restored_dispositions')->where('id', $dispositionId)->update([
                        'import_key' => $disposition['import_key'],
                        'source_refs' => $this->provenance($this->fingerprint(['item' => $entry['import_key'], 'disposition' => $disposition]), $disposition['source_refs']),
                    ]);
                }
            }

            return ['mode' => 'write', 'sha256' => $sha, 'ids' => $ids] + $prepared['summary'];
        }, 3);
    }

    /** Simulate all quantities and dependency references without INSERT, UPDATE, audit or consumed ids. */
    private function prepare(WebAccount $account, array $manifest): array
    {
        $this->only($manifest, ['version', 'entries'], 'manifest');
        ($manifest['version'] ?? null) === 1 || $this->fail('version', 'Expected manifest version 1.');
        $entries = $manifest['entries'] ?? null;
        (is_array($entries) && array_is_list($entries) && count($entries) >= 1 && count($entries) <= 10000) || $this->fail('entries', 'Expected between 1 and 10,000 reviewed entries.');
        $seen = [];
        $plans = [];
        $sources = [];
        $purchaseUsed = [];
        $summary = ['entries' => count($entries), 'new_items' => 0, 'existing_items' => 0, 'new_dispositions' => 0, 'existing_dispositions' => 0, 'historical_purchases' => 0];
        foreach ($entries as $index => $raw) {
            $path = 'entries.'.$index;
            is_array($raw) || $this->fail($path, 'Expected a reviewed entry.');
            $this->only($raw, ['import_key', 'project_id', 'recovery', 'dispositions', 'source_refs'], $path);
            $key = $this->key($raw['import_key'] ?? null, $path.'.import_key');
            ! isset($seen[$key]) || $this->fail($path.'.import_key', 'The manifest repeats an import key.');
            $seen[$key] = true;
            $projectId = $this->positive($raw['project_id'] ?? null, $path.'.project_id');
            $project = $this->items->project($account, $projectId, true);
            $recovery = $this->recovery($raw['recovery'] ?? null, $path.'.recovery');
            $refs = $this->refs($raw['source_refs'] ?? null, $path.'.source_refs');
            $dispositions = $raw['dispositions'] ?? [];
            (is_array($dispositions) && array_is_list($dispositions) && count($dispositions) <= RestoredItemsService::MAX_ROWS) || $this->fail($path.'.dispositions', 'Expected a list of at most 100 dispositions.');
            $dispositions = array_map(fn ($row, $rowIndex) => $this->disposition($account, $row, $path.'.dispositions.'.$rowIndex), $dispositions, array_keys($dispositions));
            foreach ($dispositions as $disposition) {
                ! isset($seen[$disposition['import_key']]) || $this->fail($path.'.dispositions', 'The manifest repeats an import key.');
                $seen[$disposition['import_key']] = true;
            }
            $entry = ['import_key' => $key, 'project_id' => $projectId, 'recovery' => $recovery, 'dispositions' => $dispositions, 'source_refs' => $refs];
            $hash = $this->fingerprint($entry);
            $existing = DB::table('restored_items')->where('import_key', $key)->first();
            if ($existing !== null) {
                ($existing->deleted_at === null && (int) $existing->source_project_id === $projectId && $this->matches($existing->source_refs, $hash)) || $this->fail($path.'.import_key', 'This imported identity was deleted or its reviewed data changed; reconcile it before rerunning.');
                foreach ($dispositions as $disposition) {
                    $stored = DB::table('restored_dispositions')->where('import_key', $disposition['import_key'])->first();
                    ($stored !== null && $stored->deleted_at === null && (int) $stored->restored_item_id === (int) $existing->id
                        && $this->matches($stored->source_refs, $this->fingerprint(['item' => $key, 'disposition' => $disposition])))
                        || $this->fail($path.'.dispositions', 'An imported disposition is missing or its reviewed data changed.');
                    $sources['import:'.$disposition['import_key']] = $this->sourceFromDatabase((int) $stored->id, $path);
                }
                $summary['existing_items']++;
                $summary['existing_dispositions'] += count($dispositions);
                $plans[] = ['entry' => $entry, 'hash' => $hash, 'existing_id' => (int) $existing->id];

                continue;
            }
            foreach ($dispositions as $disposition) {
                ! DB::table('restored_dispositions')->where('import_key', $disposition['import_key'])->exists() || $this->fail($path.'.dispositions', 'A disposition key already belongs to a different imported item.');
            }
            $sourceId = $recovery['source_disposition_id'] ?? null;
            $sourceKey = $recovery['source_disposition_import_key'] ?? null;
            if ($sourceId !== null || $sourceKey !== null) {
                $source = null;
                if ($sourceKey !== null) {
                    $source = $sources['import:'.$sourceKey] ?? null;
                    if ($source === null) {
                        $storedId = DB::table('restored_dispositions')->where('import_key', $sourceKey)->whereNull('deleted_at')->value('id');
                        $storedId !== null || $this->fail($path.'.recovery.source_disposition_import_key', 'The preceding disposition must be earlier in this manifest or already imported.');
                        $source = $this->sourceFromDatabase((int) $storedId, $path);
                    }
                } else {
                    $source = $this->sourceFromDatabase($sourceId, $path);
                }
                if (isset($sources[$source['identity']])) {
                    $source = $sources[$source['identity']];
                }
                ((int) $source['target_project_id'] === $projectId && in_array($source['kind'], ['sale', 'free'], true)) || $this->fail($path.'.recovery', 'The preceding disposition did not deliver this material to this existing project.');
                (($recovery['purchase_id'] ?? null) === null || (string) $recovery['purchase_id'] === (string) $source['purchase_id']) || $this->fail($path.'.recovery.purchase_id', 'The original purchase differs from the preceding disposition.');
                $source['returned'] += $recovery['quantity'];
                $source['returned'] <= $source['quantity'] || $this->fail($path.'.recovery.quantity', 'Recovery exceeds the quantity previously delivered.');
                $this->chronology($source['occurred_on'], $recovery['recovered_on'], $path.'.recovery.recovered_on');
                $sources[$source['identity']] = $source;
                if ($sourceKey !== null) {
                    $sources['import:'.$sourceKey] = $source;
                }
                $purchaseIdentity = $source['purchase_id'];
            } elseif (($recovery['purchase_id'] ?? null) !== null) {
                $purchaseId = $recovery['purchase_id'];
                $purchase = DB::table('purchases')->where('id', $purchaseId)->whereNull('deleted_at')->first();
                ($purchase !== null && (int) $purchase->project_id === $projectId && (int) $purchase->city_id === (int) $project->city_id && $purchase->quantity !== null) || $this->fail($path.'.recovery.purchase_id', 'Match an existing purchase of this project with a known quantity.');
                $purchaseUsed[$purchaseId] ??= (int) DB::table('restored_items')->where('purchase_id', $purchaseId)->whereNull('source_disposition_id')->whereNull('deleted_at')->sum('quantity');
                $purchaseUsed[$purchaseId] += $recovery['quantity'];
                $purchaseUsed[$purchaseId] <= (int) $purchase->quantity || $this->fail($path.'.recovery.quantity', 'The manifest exceeds the original purchased quantity.');
                $purchaseIdentity = $purchaseId;
            } else {
                $purchaseIdentity = 'new:'.$key;
                $summary['historical_purchases']++;
            }
            $disposed = 0;
            foreach ($dispositions as $disposition) {
                $disposed += $disposition['quantity'];
                $disposed <= $recovery['quantity'] || $this->fail($path.'.dispositions', 'The manifest disposes more material than was recovered.');
                $this->chronology($recovery['recovered_on'], $disposition['occurred_on'], $path.'.dispositions');
                $source = [
                    'identity' => 'manifest:'.$disposition['import_key'], 'purchase_id' => $purchaseIdentity,
                    'quantity' => $disposition['quantity'], 'returned' => 0, 'target_project_id' => $disposition['target_project_id'],
                    'kind' => $disposition['kind'], 'occurred_on' => $disposition['occurred_on'],
                ];
                $sources['import:'.$disposition['import_key']] = $source;
                $sources[$source['identity']] = $source;
            }
            $summary['new_items']++;
            $summary['new_dispositions'] += count($dispositions);
            $plans[] = ['entry' => $entry, 'hash' => $hash, 'existing_id' => null];
        }

        return ['plans' => $plans, 'summary' => $summary];
    }

    private function recovery(mixed $row, string $path): array
    {
        is_array($row) || $this->fail($path, 'Expected the reviewed recovery fields.');
        $this->only($row, ['purchase_id', 'source_disposition_id', 'source_disposition_import_key', 'item_name', 'category_id', 'purchase_quantity', 'purchase_price', 'purchase_currency', 'invoice_date', 'invoice_number', 'trader_name', 'quantity', 'recovered_on', 'description', 'current_new_price', 'current_used_price', 'currency', 'priced_on', 'notes'], $path);
        $data = [
            'purchase_id' => $this->id($row['purchase_id'] ?? null, $path.'.purchase_id'),
            'source_disposition_id' => $this->id($row['source_disposition_id'] ?? null, $path.'.source_disposition_id'),
            'source_disposition_import_key' => ($row['source_disposition_import_key'] ?? null) === null ? null : $this->key($row['source_disposition_import_key'], $path.'.source_disposition_import_key'),
            'quantity' => $this->positive($row['quantity'] ?? null, $path.'.quantity', 999999999),
            'recovered_on' => $this->date($row['recovered_on'] ?? null, $path.'.recovered_on'),
            'description' => $this->text($row['description'] ?? null, $path.'.description', 10000),
            'current_new_price' => $this->money($row['current_new_price'] ?? null, $path.'.current_new_price'),
            'current_used_price' => $this->money($row['current_used_price'] ?? null, $path.'.current_used_price'),
            'currency' => $this->currency($row['currency'] ?? null, $path.'.currency'),
            'priced_on' => $this->date($row['priced_on'] ?? null, $path.'.priced_on'), 'notes' => $this->text($row['notes'] ?? null, $path.'.notes', 10000),
        ];
        ! ($data['source_disposition_id'] !== null && $data['source_disposition_import_key'] !== null) || $this->fail($path, 'Choose one preceding disposition reference.');
        (($data['current_new_price'] === null && $data['current_used_price'] === null) || $data['currency'] !== null) || $this->fail($path.'.currency', 'Specify SYP or USD for the reviewed valuation.');
        if ($data['purchase_id'] === null && $data['source_disposition_id'] === null && $data['source_disposition_import_key'] === null) {
            $data['item_name'] = $this->text($row['item_name'] ?? null, $path.'.item_name', 255);
            $data['item_name'] !== null || $this->fail($path.'.item_name', 'Match the material name.');
            $data['purchase_quantity'] = $this->positive($row['purchase_quantity'] ?? null, $path.'.purchase_quantity', 999999999);
            $data['purchase_quantity'] >= $data['quantity'] || $this->fail($path.'.purchase_quantity', 'The reviewed purchase quantity cannot be less than the recovered quantity.');
            $data['purchase_price'] = $this->money($row['purchase_price'] ?? null, $path.'.purchase_price');
            $data['purchase_currency'] = $this->currency($row['purchase_currency'] ?? null, $path.'.purchase_currency');
            ($data['purchase_price'] === null || $data['purchase_currency'] !== null) || $this->fail($path.'.purchase_currency', 'Specify SYP or USD for the reviewed purchase price.');
            $data['category_id'] = $this->id($row['category_id'] ?? null, $path.'.category_id');
            ($data['category_id'] === null || DB::table('purchasing_categories')->where('id', $data['category_id'])->exists()) || $this->fail($path.'.category_id', 'Match an existing material category.');
            $data['invoice_date'] = $this->date($row['invoice_date'] ?? null, $path.'.invoice_date');
            $data['invoice_number'] = $this->text($row['invoice_number'] ?? null, $path.'.invoice_number', 100);
            $data['trader_name'] = $this->text($row['trader_name'] ?? null, $path.'.trader_name', 255);
        }

        return $data;
    }

    private function disposition(WebAccount $account, mixed $row, string $path): array
    {
        is_array($row) || $this->fail($path, 'Expected a reviewed disposition.');
        $this->only($row, ['import_key', 'kind', 'quantity', 'target_project_id', 'recipient_name', 'amount', 'currency', 'occurred_on', 'notes', 'source_refs'], $path);
        $kind = $row['kind'] ?? null;
        in_array($kind, RestoredItemsService::KINDS, true) || $this->fail($path.'.kind', 'Choose sale, free or destroy.');
        $target = $this->id($row['target_project_id'] ?? null, $path.'.target_project_id');
        if ($target !== null) {
            $this->items->project($account, $target, true);
        }
        $recipient = $this->text($row['recipient_name'] ?? null, $path.'.recipient_name', 255);
        ! ($target !== null && $recipient !== null) || $this->fail($path, 'A disposition cannot name both a project and an external recipient.');
        ($kind !== 'destroy' || ($target === null && $recipient === null)) || $this->fail($path, 'Destruction has no receiving project or recipient.');
        $amount = $this->money($row['amount'] ?? null, $path.'.amount');
        $currency = $this->currency($row['currency'] ?? null, $path.'.currency');
        ($kind === 'sale' || ($amount === null && $currency === null)) || $this->fail($path.'.amount', 'Free handover and destruction do not carry a sale amount or currency.');
        ($amount === null || $currency !== null) || $this->fail($path.'.currency', 'Specify SYP or USD for the reviewed sale amount.');

        return [
            'import_key' => $this->key($row['import_key'] ?? null, $path.'.import_key'), 'kind' => $kind,
            'quantity' => $this->positive($row['quantity'] ?? null, $path.'.quantity', 999999999), 'target_project_id' => $target, 'recipient_name' => $recipient,
            'amount' => $amount, 'currency' => $currency, 'occurred_on' => $this->date($row['occurred_on'] ?? null, $path.'.occurred_on'),
            'notes' => $this->text($row['notes'] ?? null, $path.'.notes', 10000), 'source_refs' => $this->refs($row['source_refs'] ?? null, $path.'.source_refs'),
        ];
    }

    private function sourceFromDatabase(int $id, string $path): array
    {
        $source = DB::table('restored_dispositions as d')->join('restored_items as i', 'i.id', '=', 'd.restored_item_id')->join('purchases as p', 'p.id', '=', 'i.purchase_id')
            ->where('d.id', $id)->whereNull('d.deleted_at')->whereNull('i.deleted_at')->whereNull('p.deleted_at')
            ->first(['d.id', 'd.quantity', 'd.kind', 'd.target_project_id', 'd.occurred_on', 'i.purchase_id']);
        $source !== null || $this->fail($path.'.recovery', 'The preceding disposition is missing or deleted.');

        return [
            'identity' => 'id:'.$id, 'purchase_id' => (int) $source->purchase_id, 'quantity' => (int) $source->quantity,
            'returned' => (int) DB::table('restored_items')->where('source_disposition_id', $id)->whereNull('deleted_at')->sum('quantity'),
            'kind' => $source->kind, 'target_project_id' => $source->target_project_id, 'occurred_on' => Fields::day($source->occurred_on) ?: null,
        ];
    }

    private function refs(mixed $refs, string $path): array
    {
        (is_array($refs) && array_is_list($refs) && count($refs) >= 1 && count($refs) <= 100) || $this->fail($path, 'Keep the reviewed sheet/row/hash references.');
        $result = [];
        foreach ($refs as $index => $ref) {
            is_array($ref) || $this->fail($path.'.'.$index, 'Expected a source reference.');
            $this->only($ref, ['sheet', 'row', 'sha256', 'workbook_sha256'], $path.'.'.$index);
            $sheet = $this->text($ref['sheet'] ?? null, $path.'.'.$index.'.sheet', 255);
            $sheet !== null || $this->fail($path, 'The source sheet is missing.');
            $value = ['sheet' => $sheet, 'row' => $this->positive($ref['row'] ?? null, $path.'.'.$index.'.row'), 'sha256' => $this->key($ref['sha256'] ?? null, $path.'.'.$index.'.sha256')];
            if (($ref['workbook_sha256'] ?? null) !== null) {
                $value['workbook_sha256'] = $this->key($ref['workbook_sha256'], $path.'.'.$index.'.workbook_sha256');
            }
            $result[] = $value;
        }

        return $result;
    }

    private function projectIds(array $manifest): array
    {
        $ids = [];
        foreach ($manifest['entries'] as $entry) {
            $ids[] = $entry['project_id'];
            foreach ($entry['dispositions'] ?? [] as $disposition) {
                if (($disposition['target_project_id'] ?? null) !== null) {
                    $ids[] = $disposition['target_project_id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function matches(?string $json, string $hash): bool
    {
        $refs = json_decode($json ?? '', true);

        return is_array($refs) && is_string($refs['request_hash'] ?? null) && hash_equals($hash, $refs['request_hash']);
    }

    private function provenance(string $hash, array $refs): string
    {
        return json_encode(['version' => 1, 'request_hash' => $hash, 'rows' => $refs], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fingerprint(array $value): string
    {
        $sort = function (array $array) use (&$sort): array {
            foreach ($array as &$entry) {
                if (is_array($entry)) {
                    $entry = $sort($entry);
                }
            }
            unset($entry);
            if (! array_is_list($array)) {
                ksort($array);
            }

            return $array;
        };

        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function only(array $value, array $allowed, string $path): void
    {
        array_diff(array_keys($value), $allowed) === [] || $this->fail($path, 'The reviewed manifest contains an unsupported field.');
    }

    private function positive(mixed $value, string $field, int $max = PHP_INT_MAX): int
    {
        (is_int($value) && $value >= 1 && $value <= $max) || $this->fail($field, 'Specify an explicit positive integer; quantities are never guessed.');

        return $value;
    }

    private function id(mixed $value, string $field): ?int
    {
        return $value === null ? null : $this->positive($value, $field);
    }

    private function key(mixed $value, string $field): string
    {
        (is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1) || $this->fail($field, 'Use the stable reviewed 64-character hexadecimal identity/hash.');

        return $value;
    }

    private function text(mixed $value, string $field, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        (is_string($value) && mb_strlen($value) <= $max) || $this->fail($field, 'The reviewed text is invalid or too long.');

        return trim($value) === '' ? null : trim($value);
    }

    private function money(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        ((is_string($value) || is_int($value)) && preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/', (string) $value) === 1) || $this->fail($field, 'Use an exact nonnegative decimal amount or null, never a float or inferred zero.');

        return Money::canonical($value);
    }

    private function currency(mixed $value, string $field): ?string
    {
        ($value === null || in_array($value, RestoredItemsService::CURRENCIES, true)) || $this->fail($field, 'Use SYP, USD or null for a genuinely unknown currency.');

        return $value;
    }

    private function date(mixed $value, string $field): ?string
    {
        ($value === null || (is_string($value) && Fields::isDate($value))) || $this->fail($field, 'Use an unambiguous YYYY-MM-DD date or null for a genuinely unknown date.');

        return $value;
    }

    private function chronology(?string $before, ?string $after, string $field): void
    {
        ($before === null || $after === null || $before <= $after) || $this->fail($field, 'The reviewed dates contradict the recovery/handover sequence.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
