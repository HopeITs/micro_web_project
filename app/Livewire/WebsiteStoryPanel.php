<?php

namespace App\Livewire;

use App\Services\Website\StoryService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** X12: the "Website story" tab of a funded project. Every right is checked again by {@see StoryService}. */
class WebsiteStoryPanel extends Component
{
    #[Locked]
    public int $projectId;

    /** @var array<string, string> */
    public array $form = [];

    public string $message = '';

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
        app(StoryService::class)->syncReturns();
        $this->form = app(StoryService::class)->load(auth()->user(), $projectId)['form'];
    }

    public function save(): void
    {
        $this->write(false);
    }

    public function send(): void
    {
        $this->write(true);
    }

    public function reopen(): void
    {
        app(StoryService::class)->reopen(auth()->user(), $this->projectId);
        $this->message = '';
    }

    private function write(bool $send): void
    {
        $this->message = '';
        $this->resetValidation();
        app(StoryService::class)->save(auth()->user(), $this->projectId, $this->form, $send);
        $this->message = __($send ? 'story.sent' : 'story.saved');
        $send && $this->dispatch('project-progress');
    }

    public function render(): View
    {
        return view('livewire.website-story-panel', ['story' => app(StoryService::class)->load(auth()->user(), $this->projectId)]);
    }
}
