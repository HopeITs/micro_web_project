<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\RestoredItems\RestoredItemsService;
use App\Services\Search\GlobalSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class RestoredItemsEditor extends Component
{
    #[Locked]
    public ?int $itemId = null;

    #[Locked]
    public array $batchItems = [];

    #[Locked]
    public ?int $projectId = null;

    #[Locked]
    public string $operationKey = '';

    public string $search = '';

    public string $targetSearch = '';

    public string $targetLabel = '';

    public ?int $targetProjectId = null;

    public array $rows = [];

    public array $valuation = [];

    public array $disposition = [];

    public array $quantities = [];

    public string $notice = '';

    public function mount(?int $itemId = null, array $batchItems = []): void
    {
        $this->itemId = $itemId;
        $this->batchItems = array_values(array_unique(array_map('intval', $batchItems)));
        abort_if(count($this->batchItems) > 100, 422);
        $this->operationKey = (string) Str::uuid();
        $this->disposition = ['kind' => 'sale', 'recipient_name' => '', 'amount' => '', 'currency' => 'SYP', 'occurred_on' => now()->toDateString(), 'notes' => ''];
        $service = app(RestoredItemsService::class);
        if ($itemId !== null) {
            $panel = $service->detail(auth()->user(), $itemId);
            $this->valuation = collect((array) $panel['item'])->only(['description', 'current_new_price', 'current_used_price', 'currency', 'priced_on', 'notes', 'lock_version'])->all();
            $this->quantities[$itemId] = ['quantity' => '1', 'amount' => '', 'lock_version' => (int) $panel['item']->lock_version];
        } elseif ($this->batchItems !== []) {
            foreach ($this->batchItems as $id) {
                $panel = $service->detail(auth()->user(), $id);
                abort_unless($panel['canManage'], 403);
                $this->quantities[$id] = ['quantity' => '1', 'amount' => '', 'lock_version' => (int) $panel['item']->lock_version];
            }
        } else {
            abort_if($service->cities(auth()->user(), true)->isEmpty(), 403);
        }
    }

    public function chooseProject(int $id): void
    {
        abort_if($this->itemId !== null || $this->batchItems !== [], 403);
        app(RestoredItemsService::class)->project(auth()->user(), $id, true);
        $this->projectId = $id;
        $this->search = '';
        $this->rows = [];
        $this->resetValidation();
        $this->addRow();
    }

    public function changeProject(): void
    {
        abort_if($this->itemId !== null || $this->batchItems !== [], 403);
        $this->projectId = null;
        $this->rows = [];
        $this->search = '';
        $this->resetValidation();
        // The typed rows are gone with the project: there is nothing left to warn about.
        $this->dispatch('recovery-cleared');
    }

    /** A refused save also tells the page to open and focus the first wrong field. */
    private function guarded(\Closure $write): void
    {
        try {
            $write();
        } catch (ValidationException $e) {
            $this->dispatch('form-errors');

            throw $e;
        }
    }

    public function addRow(): void
    {
        abort_if($this->projectId === null || count($this->rows) >= 100, 422);
        app(RestoredItemsService::class)->project(auth()->user(), $this->projectId, true);
        $this->rows[] = ['selection' => '', 'item_name' => '', 'category_id' => '', 'purchase_quantity' => '', 'purchase_price' => '', 'purchase_currency' => 'SYP',
            'invoice_date' => '', 'invoice_number' => '', 'trader_name' => '', 'quantity' => '1', 'recovered_on' => now()->toDateString(), 'description' => '',
            'current_new_price' => '', 'current_used_price' => '', 'currency' => 'SYP', 'priced_on' => '', 'notes' => ''];
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
        $this->resetValidation();
    }

    public function chooseTarget(int $id): void
    {
        $project = app(RestoredItemsService::class)->project(auth()->user(), $id, true);
        $this->targetProjectId = $id;
        $this->targetLabel = $project->display_number ?? (string) $project->project_number;
        $this->disposition['recipient_name'] = '';
        $this->targetSearch = '';
    }

    public function clearTarget(): void
    {
        $this->targetProjectId = null;
        $this->targetLabel = '';
    }

    public function saveRecovery(): void
    {
        $this->resetValidation();
        abort_if($this->projectId === null || $this->itemId !== null || $this->batchItems !== [], 422);
        $options = app(RestoredItemsService::class)->purchases(auth()->user(), $this->projectId);
        $rows = [];
        foreach ($this->rows as $row) {
            $selection = (string) ($row['selection'] ?? '');
            unset($row['selection']);
            if ($selection === '' && ($row['purchase_quantity'] ?? '') === '') {
                $row['purchase_quantity'] = $row['quantity'] ?? '';
            }
            if ($selection !== '') {
                $option = $options->first(fn ($p) => (($p->source_disposition_id ?? null) ? 'd:'.$p->source_disposition_id : 'p:'.$p->purchase_id) === $selection);
                abort_if($option === null, 422);
                $row['purchase_id'] = (int) $option->purchase_id;
                $row['source_disposition_id'] = $option->source_disposition_id ?? null;
            }
            $rows[] = $row;
        }
        $this->guarded(fn () => app(RestoredItemsService::class)->recover(auth()->user(), $this->projectId, $rows, $this->operationKey));
        session()->flash('restored_saved', __('restored_editor.saved'));
        $this->redirectRoute('restored.index', ['locale' => app()->getLocale()]);
    }

    public function saveValuation(): void
    {
        $this->resetValidation();
        abort_if($this->itemId === null, 422);
        $service = app(RestoredItemsService::class);
        $this->guarded(fn () => $service->update(auth()->user(), $this->itemId, collect($this->valuation)->except('lock_version')->all(), (int) ($this->valuation['lock_version'] ?? 0)));
        $this->dispatch('valuation-saved');
        $panel = $service->detail(auth()->user(), $this->itemId);
        $this->valuation['lock_version'] = (int) $panel['item']->lock_version;
        $this->quantities[$this->itemId]['lock_version'] = (int) $panel['item']->lock_version;
        $this->notice = __('restored_editor.saved');
    }

    public function saveDisposition(): void
    {
        $this->resetValidation();
        $ids = $this->itemId !== null ? [$this->itemId] : $this->batchItems;
        abort_if($ids === [], 422);
        $rows = [];
        foreach ($ids as $id) {
            $entry = $this->quantities[$id] ?? [];
            $rows[] = array_replace(collect($this->disposition)->only(['kind', 'recipient_name', 'currency', 'occurred_on', 'notes'])->all(),
                ['item_id' => $id, 'quantity' => $entry['quantity'] ?? '', 'target_project_id' => ($this->disposition['kind'] ?? '') === 'destroy' ? null : $this->targetProjectId, 'lock_version' => $entry['lock_version'] ?? 0]);
            // A batch records a separate sale amount for each material; never repeats one total across rows.
            $rows[array_key_last($rows)]['amount'] = $entry['amount'] ?? '';
            if (($this->disposition['kind'] ?? '') !== 'sale') {
                $rows[array_key_last($rows)]['amount'] = null;
                $rows[array_key_last($rows)]['currency'] = null;
            }
            if (($this->disposition['kind'] ?? '') === 'destroy' || $this->targetProjectId !== null) {
                $rows[array_key_last($rows)]['recipient_name'] = null;
            }
        }
        $this->guarded(fn () => app(RestoredItemsService::class)->dispose(auth()->user(), $rows, $this->operationKey));
        $this->dispatch('disposition-saved');
        $this->operationKey = (string) Str::uuid();
        foreach ($ids as $id) {
            $panel = app(RestoredItemsService::class)->detail(auth()->user(), $id);
            $this->quantities[$id]['lock_version'] = (int) $panel['item']->lock_version;
        }
        if ($this->itemId !== null) {
            $this->valuation['lock_version'] = $this->quantities[$this->itemId]['lock_version'];
        }
        $this->notice = __('restored_editor.saved');
    }

    public function render(): View
    {
        $service = app(RestoredItemsService::class);
        $account = auth()->user();
        $panel = $this->itemId !== null ? $service->detail($account, $this->itemId) : null;
        $batch = collect($this->batchItems)->map(fn ($id) => $service->detail($account, $id));
        $project = $this->projectId !== null ? $service->project($account, $this->projectId, true) : null;
        if ($panel === null && $batch->isEmpty()) {
            abort_if($service->cities($account, true)->isEmpty(), 403);
        }

        return view('livewire.restored-items-editor', [
            'panel' => $panel, 'batch' => $batch, 'project' => $project,
            'projectResults' => $this->projectId === null && $this->search !== '' ? app(GlobalSearch::class)->projectsFor($account, $this->search, 'restored.manage', 12, ['projects.view', 'restored.view']) : [],
            'targetResults' => $this->targetProjectId === null && $this->targetSearch !== '' ? app(GlobalSearch::class)->projectsFor($account, $this->targetSearch, 'restored.manage', 12, ['projects.view', 'restored.view']) : [],
            'options' => $project ? $service->purchases($account, $this->projectId) : collect(),
            'categories' => DB::table('purchasing_categories')->where('is_active', true)->orderBy('sort_order')->get(['id', 'name_ar', 'name_en']),
        ]);
    }
}
