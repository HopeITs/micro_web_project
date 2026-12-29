<x-layouts.hc :title="__('purchasing.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('purchasing.back')"/></x-project.step>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('purchasing.title') }}</h1><p>{{ __('purchasing.intro') }}</p></div></div>
    <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
    <livewire:project-purchases :project-id="$project->id" />
</x-layouts.hc>
