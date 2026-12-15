<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\RestoredItems\RestoredItemsService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class ProjectRestoredItems extends Component
{
    #[Locked]
    public int $projectId;

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
        app(RestoredItemsService::class)->project(auth()->user(), $projectId);
    }

    public function render(RestoredItemsService $service): View
    {
        return view('livewire.project-restored-items', ['panel' => $service->projectPanel(auth()->user(), $this->projectId)]);
    }
}
