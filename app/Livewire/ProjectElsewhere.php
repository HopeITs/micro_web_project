<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Project;
use App\Services\ProjectElsewhere as Lists;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** X17.3.6 the card «في الشاشات الأخرى» of the project file; its counts are read only when the card comes into view. */
#[Lazy]
class ProjectElsewhere extends Component
{
    #[Locked]
    public int $projectId;

    public function placeholder(): string
    {
        return '<div class="hc-pf-elsewhere" aria-hidden="true"></div>';
    }

    public function render(Lists $lists): View
    {
        // CityScope: a project of another city is not found.
        return view('livewire.project-elsewhere', ['links' => $lists->for(auth()->user(), Project::query()->findOrFail($this->projectId))]);
    }
}
