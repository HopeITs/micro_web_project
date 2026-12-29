<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\AccountAuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * X17.3.6 (helper 9): one action on several rows, with undo, for a list drawn with <x-list.plain picks>.
 *
 * Only an action the site has for one row, that asks for nothing more per row and that can be undone exactly. Every row goes through the
 * service of the single action, on its own and in its own transaction: the service checks the permission, the state and the record of the row
 * and logs the change. A row that may not change is left and named with its reason.
 *
 * Undo is offered right after, for UNDO_MINUTES and while the page stays open, to the account that did it. What it needs is kept in that
 * account's session, never in the page. A row that changed since the action is left as it is.
 */
trait ActsOnRows
{
    use PicksRows;

    public const MAX_ACTED = 100;

    public const UNDO_MINUTES = 10;

    /** What the last action (or undo) did, shown by <x-list.acted>. @var ?array{label: string, undone: bool, done: int, left: array<string, list<string>>, token: ?string, ends: int, minutes: int} */
    #[Locked]
    public ?array $acted = null;

    /** @return array<string, array{label: string, short: string, icon: string, confirm?: string}> the actions the account may use somewhere on this list */
    abstract protected function rowActions(): array;

    /** The table the rows of the list are kept in. */
    abstract protected function actedTable(): string;

    /** @return list<int> the rows "select all" ticks: those of the list as it is shown, on every page */
    abstract protected function pickableIds(): array;

    /** @param  list<int>  $ids  @return array<int, array<string, mixed>> the rows by id, whatever the list is filtered by now; only those the account may see */
    abstract protected function rowsToAct(array $ids): array;

    /** @param  array<string, mixed>  $row */
    abstract protected function actedName(array $row): string;

    /** @param  array<int, array<string, mixed>>  $rows  @return array<int, string> the rows the action does not fit: id => why */
    abstract protected function misfits(string $action, array $rows): array;

    /** Does the action on one row through its service. @return array<string, mixed> what undoOnRow() needs to know */
    abstract protected function actOnRow(string $action, int $id): array;

    /** @param  array<string, mixed>  $was  what actOnRow() gave */
    abstract protected function undoOnRow(string $action, int $id, array $was): void;

    public function pickAllRows(): void
    {
        $ids = $this->pickableIds();
        if (count($ids) <= self::MAX_ACTED) {
            $this->picked = array_map('strval', $ids);
        }
    }

    /** @return array<string, int> action => how many of the picked rows it fits, for the words of the bar */
    #[Renderless]
    public function pickedFigures(): array
    {
        $ids = $this->pickedIds();
        if ($ids === [] || count($ids) > self::MAX_ACTED) {
            return [];
        }
        $rows = $this->rowsToAct($ids);

        return array_map(fn (string $action) => count($rows) - count($this->misfits($action, $rows)), array_combine($keys = array_keys($this->rowActions()), $keys));
    }

    public function actOnPicked(string $action): void
    {
        abort_unless(isset($this->rowActions()[$action]), 403);
        $ids = $this->pickedIds();
        if ($ids === []) {
            return; // a second press while the first one was on its way
        }
        $this->resetErrorBag();
        if (count($ids) > self::MAX_ACTED) {
            $this->addError('picked', __('row_actions.too_many', ['max' => self::MAX_ACTED]));

            return;
        }
        $rows = $this->rowsToAct($ids);
        $misfits = $this->misfits($action, $rows);
        $names = array_map($this->actedName(...), $rows);
        [$kept, $left] = [[], []];
        foreach ($ids as $id) {
            $why = $misfits[$id] ?? $this->onOneRow($id, function () use ($action, $id, &$kept) {
                $was = $this->actOnRow($action, $id);
                $kept[$id] = ['was' => $was, 'mark' => $this->rowMark($id)];
            });
            if ($why !== null) {
                unset($kept[$id]);
                $left[$why][] = $names[$id] ?? __('row_actions.unknown_row');
            }
        }
        $this->clearPicked();
        $token = $kept === [] ? null : Str::random(20);
        $ends = now()->addMinutes(self::UNDO_MINUTES)->getTimestamp();
        if ($token !== null) {
            session()->put($this->undoKey(), ['token' => $token, 'account' => (int) auth()->id(), 'ends' => $ends, 'action' => $action, 'rows' => $kept, 'names' => array_intersect_key($names, $kept)]);
        }
        $this->acted = ['label' => $this->rowActions()[$action]['label'], 'undone' => false, 'done' => count($kept), 'left' => $left, 'token' => $token, 'ends' => $ends, 'minutes' => self::UNDO_MINUTES];
    }

    public function undoActed(): void
    {
        $token = $this->acted['token'] ?? null;
        if ($token === null) {
            return;
        }
        $this->resetErrorBag();
        $kept = session($this->undoKey());
        if (! is_array($kept) || $kept['token'] !== $token || $kept['account'] !== (int) auth()->id() || $kept['ends'] < now()->getTimestamp()) {
            $this->acted = null;
            $this->addError('picked', __('row_actions.undo_late'));

            return;
        }
        session()->forget($this->undoKey()); // once
        $done = 0;
        $left = [];
        foreach ($kept['rows'] as $id => $row) {
            $why = $this->onOneRow((int) $id, function () use ($kept, $id, $row) {
                $this->rowMark((int) $id) === $row['mark'] || throw ValidationException::withMessages(['picked' => __('row_actions.changed_since')]);
                $this->undoOnRow($kept['action'], (int) $id, $row['was']);
            });
            $why === null ? $done++ : $left[$why][] = $kept['names'][$id] ?? __('row_actions.unknown_row');
        }
        $this->acted = ['label' => $this->acted['label'], 'undone' => true, 'done' => $done, 'left' => $left, 'token' => null, 'ends' => 0, 'minutes' => 0];
    }

    public function dismissActed(): void
    {
        $this->acted = null;
    }

    /** One row in its own transaction, locked first. @return ?string why it was left, or null when it changed */
    private function onOneRow(int $id, callable $do): ?string
    {
        try {
            DB::transaction(function () use ($id, $do) {
                DB::table($this->actedTable())->where('id', $id)->lockForUpdate()->first(['id']);
                $do();
            });

            return null;
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 403) {
                // The refusal the service logged went back with the transaction.
                app(AccountAuditTrail::class)->record((int) auth()->id(), 'access.denied', 'denied');
            }

            return __('row_actions.left.'.match ($e->getStatusCode()) {
                403 => 'no_right', 404 => 'gone', default => 'changed',
            });
        }
    }

    /** The row exactly as it is now, to see later whether anyone touched it. */
    private function rowMark(int $id): string
    {
        return md5((string) json_encode(DB::table($this->actedTable())->where('id', $id)->first()));
    }

    /** @return list<int> */
    private function pickedIds(): array
    {
        $ids = array_filter($this->picked, fn ($id) => is_scalar($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $id) === 1);

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function undoKey(): string
    {
        return 'row_undo.'.$this->actedTable();
    }
}
