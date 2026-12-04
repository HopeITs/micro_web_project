<x-layouts.hc :title="__('special_cases.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('special_cases.back')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('special_cases.title') }}</h1><p>{{ __('special_cases.intro') }}</p></div></div>
    <livewire:project-special-cases :project-id="$project->id" />
</x-layouts.hc>
