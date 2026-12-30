<x-layouts.hc :title="'Checklist '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/></x-project.step>
        <x-form.head :title="__('checklists.title')" :project="$project->id" :person="$personId"/>
        {{-- "Is the step done?" stays one line until it is opened, or until a save raises the question; nothing at all when there is none. --}}
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:checklist-form :project-id="$project->id" :person-id="$personId" />
    </div>
</x-layouts.hc>
