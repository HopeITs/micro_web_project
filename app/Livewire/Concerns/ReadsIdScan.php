<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Attachments\AttachmentService;
use App\Services\Identity\IdentityReadException;
use App\Services\Identity\IdentityReviewService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * "Fill from the ID image" inside a form (owner, 21 Dec 2026): a chosen scan is read, its values are shown for review, the ticked ones go
 * into the form's own fields (nothing is saved by this), and the scan is attached when the form is saved. A component using it also uses
 * Livewire's WithFileUploads (brought in here) and says which fields a target has.
 */
trait ReadsIdScan
{
    use WithFileUploads;

    /** @var array<string, mixed> target => the chosen scan */
    public array $idUploads = [];

    /** @var array<string, mixed> the reading under review: target, reading, values, use; empty when none */
    public array $idReading = [];

    /** The target of the last read, for its message. */
    public string $idScanTarget = '';

    public string $idScanError = '';

    public bool $idScanDone = false;

    abstract protected function idScanCity(): int;

    /** @return array{0: string, 1: list<string>}|null the property path the target's fields live under, and the fields it has */
    abstract protected function idScanTarget(string $target): ?array;

    protected function idScanApplied(): void {}

    public function updatedIdUploads(mixed $file, string $target): void
    {
        $this->idReading = [];
        $this->idScanError = '';
        $this->idScanDone = false;
        $this->idScanTarget = $target;
        $spec = $this->idScanTarget($target);
        if ($spec === null || ! is_object($file)) {
            return;
        }
        [$path, $fields] = $spec;
        try {
            $reading = app(IdentityReviewService::class)->readUpload(auth()->user(), $this->idScanCity(), $file);
        } catch (IdentityReadException $e) {
            $this->idScanError = str_starts_with($e->getMessage(), 'http_') ? 'http' : $e->getMessage();
            unset($this->idUploads[$target]);

            return;
        }
        $current = [];
        foreach ($fields as $field) {
            $current[$field] = (string) data_get($this, $path.'.'.$field, '');
        }
        $this->idReading = ['target' => $target, 'reading' => $reading] + IdentityReviewService::proposals($reading, $current);
    }

    public function pickIdValue(string $field, string $value): void
    {
        if (in_array($value, $this->idReading['reading']['fields'][$field]['alternatives'] ?? [], true)) {
            $this->idReading['values'][$field] = $value;
            $this->idReading['use'][$field] = true;
        }
    }

    public function applyIdScan(): void
    {
        $spec = $this->idScanTarget((string) ($this->idReading['target'] ?? ''));
        if ($spec === null) {
            $this->idReading = [];

            return;
        }
        [$path, $fields] = $spec;
        [$property, $rest] = array_pad(explode('.', $path, 2), 2, null);
        $data = $this->{$property};
        foreach ($fields as $field) {
            if ($this->idReading['use'][$field] ?? false) {
                data_set($data, $rest === null ? $field : $rest.'.'.$field, (string) $this->idReading['values'][$field]);
            }
        }
        $this->{$property} = $data;
        $this->idReading = [];
        $this->idScanDone = true;
        $this->idScanApplied();
    }

    public function cancelIdScan(): void
    {
        unset($this->idUploads[$this->idReading['target'] ?? $this->idScanTarget]);
        $this->idReading = [];
        $this->idScanTarget = $this->idScanError = '';
        $this->idScanDone = false;
    }

    /** After the save: the scans used on the form become attachments of the person or the project. */
    protected function attachIdScans(string $kind, int $id, int $city): void
    {
        $files = array_values(array_filter($this->idUploads, 'is_object'));
        if ($files === []) {
            return;
        }
        try {
            app(AttachmentService::class)->upload(auth()->user(), $kind, $id, app(IdentityReviewService::class)->scanType(auth()->user(), $city), $files);
        } catch (ValidationException|AuthorizationException|HttpException) {
            session()->flash('warning', __('identity.attach_failed'));
        }
        $this->idUploads = [];
    }
}
