<x-layouts.hc :title="'Checklist '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/></x-project.step>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('checklists.title') }}</h1><p>{{ __('checklists.intro') }}</p></div></div>
    <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
    <livewire:checklist-form :project-id="$project->id" :person-id="$personId" />
</x-layouts.hc>
