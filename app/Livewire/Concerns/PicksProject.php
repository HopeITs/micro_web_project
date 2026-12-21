<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Agenda\Agenda;
use App\Services\ProjectNumberAllocator;
use Illuminate\Support\Facades\DB;

/**
 * The one way a project is chosen in a form (owner rule, 16 Dec 2026): the user types a bare number ("444") or a beneficiary's name, the
 * page suggests matching projects, and a click picks one. Never a field that asks for "ALP-444" by hand. The agenda's form is the reference;
 * the view is `<x-hc.project-picker>`. The component using this trait says which cities may be searched (`projectCities()`).
 */
trait PicksProject
{
    /** What the user typed to look a project up. */
    public string $projectQ = '';

    public ?int $pickedProjectId = null;

    public string $pickedProjectLabel = '';

    /** @return list<int> the cities whose projects this form may pick. */
    abstract protected function projectCities(): array;

    public function pickProjectResult(int $id): void
    {
        $row = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereNull('p.deleted_at')->where('p.id', $id)
            ->whereIn('p.city_id', $this->projectCities())->first(['p.id', 'p.project_number', 'c.code']);
        if ($row === null) {
            $this->addError('projectPick', __('agenda.errors.project'));

            return;
        }
        $this->resetErrorBag('projectPick');
        $this->pickedProjectId = (int) $row->id;
        $this->pickedProjectLabel = ProjectNumberAllocator::display((string) $row->code, (int) $row->project_number);
        $this->projectQ = '';
    }

    public function clearProjectPick(): void
    {
        $this->pickedProjectId = null;
        $this->pickedProjectLabel = '';
    }

    /**
     * The picked project; when nothing was clicked but what was typed matches exactly one project, that one. Otherwise an error on
     * `projectPick` asking to choose from the list.
     */
    protected function chosenProject(): ?int
    {
        if ($this->pickedProjectId !== null) {
            return $this->pickedProjectId;
        }
        $found = trim($this->projectQ) === '' ? [] : app(Agenda::class)->searchProjects(auth()->user(), $this->projectQ, 3, $this->projectCities());
        if (count($found) === 1) {
            $this->pickProjectResult((int) $found[0]['id']);

            return $this->pickedProjectId;
        }
        $this->addError('projectPick', __('agenda.errors.project'));

        return null;
    }

    /** @return list<array<string, mixed>> */
    protected function projectResults(): array
    {
        return trim($this->projectQ) === '' || $this->pickedProjectId !== null
            ? [] : app(Agenda::class)->searchProjects(auth()->user(), $this->projectQ, 8, $this->projectCities());
    }

    protected function resetProjectPick(): void
    {
        $this->projectQ = '';
        $this->clearProjectPick();
    }
}
