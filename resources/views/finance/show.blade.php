<x-layouts.hc :title="__('finance.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('finance.back')"/></x-project.step>
        <livewire:project-finance :project-id="$project->id" />
        <p class="fm-note">{{ __('finance.intro') }}</p>
    </div>
</x-layouts.hc>
