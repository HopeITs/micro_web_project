<x-layouts.hc :title="__('executive.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('executive.back')"/></x-project.step>
        <x-form.head :title="__('executive.title')" :project="$project->id"/>
        <livewire:executive-file-editor :project-id="$project->id" />
        <p class="fm-note">{{ __('executive.intro') }}</p>
    </div>
</x-layouts.hc>
