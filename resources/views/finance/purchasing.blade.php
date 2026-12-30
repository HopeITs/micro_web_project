<x-layouts.hc :title="__('purchasing.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('purchasing.back')"/></x-project.step>
        <x-form.head :title="__('purchasing.title')" :project="$project->id"/>
        {{-- "Is the step done?" stays one line until it is opened, or until a save raises the question; nothing at all when there is none. --}}
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:project-purchases :project-id="$project->id" />
        <p class="fm-note">{{ __('purchasing.intro') }}</p>
    </div>
</x-layouts.hc>
