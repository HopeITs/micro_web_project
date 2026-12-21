<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Attachments\AttachmentService;
use App\Services\Identity\IdCardReader;
use App\Services\Identity\IdentityReadException;
use App\Services\Identity\IdentityReviewService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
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

    /** @var array<string, mixed> target => the files just chosen (the input's binding) */
    public array $idUploads = [];

    /** @var array<string, list<mixed>> target => the sides chosen so far (front, back), attached on save */
    public array $idFiles = [];

    /** @var array<string, list<array<string, mixed>>> target => the reading of each side */
    public array $idSides = [];

    private const ID_MAX_SIDES = 4;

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

    public function updatedIdUploads(mixed $value, string $key): void
    {
        $target = explode('.', $key)[0];
        $files = array_values(array_filter(Arr::wrap($this->idUploads[$target] ?? null), 'is_object'));
        unset($this->idUploads[$target]);
        $this->idReading = [];
        $this->idScanError = '';
        $this->idScanDone = false;
        $this->idScanTarget = $target;
        $spec = $this->idScanTarget($target);
        if ($spec === null || $files === []) {
            return;
        }
        [$path, $fields] = $spec;
        // Each choice adds sides (front, then back), up to a small number; "cancel" starts over.
        foreach (array_slice($files, 0, self::ID_MAX_SIDES - count($this->idFiles[$target] ?? [])) as $file) {
            try {
                $this->idSides[$target][] = app(IdentityReviewService::class)->readUpload(auth()->user(), $this->idScanCity(), $file);
            } catch (IdentityReadException $e) {
                $this->idScanError = str_starts_with($e->getMessage(), 'http_') ? 'http' : $e->getMessage();

                return;
            }
            $this->idFiles[$target][] = $file;
        }
        if (($this->idSides[$target] ?? []) === []) {
            return;
        }
        $reading = IdCardReader::combine($this->idSides[$target]);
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
        $target = $this->idReading['target'] ?? $this->idScanTarget;
        unset($this->idUploads[$target], $this->idFiles[$target], $this->idSides[$target]);
        $this->idReading = [];
        $this->idScanTarget = $this->idScanError = '';
        $this->idScanDone = false;
    }

    /** After the save: the scans used on the form become attachments of the person or the project. */
    protected function attachIdScans(string $kind, int $id, int $city): void
    {
        $files = array_values(array_filter(Arr::flatten($this->idFiles, 1), 'is_object'));
        if ($files === []) {
            return;
        }
        try {
            app(AttachmentService::class)->upload(auth()->user(), $kind, $id, app(IdentityReviewService::class)->scanType(auth()->user(), $city), $files);
        } catch (ValidationException|AuthorizationException|HttpException) {
            session()->flash('warning', __('identity.attach_failed'));
        }
        $this->idUploads = $this->idFiles = $this->idSides = [];
    }
}
