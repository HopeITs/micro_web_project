<x-layouts.hc :title="__('special_cases.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('special_cases.back')"/></x-project.step>
        <x-form.head :title="__('special_cases.title')" :project="$project->id"/>
        <p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ __('special_cases.intro') }}</p>
        <livewire:project-special-cases :project-id="$project->id" />
    </div>
</x-layouts.hc>
