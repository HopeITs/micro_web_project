<x-layouts.hc :title="__('finance.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('finance.back')"/></x-project.step>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('finance.title') }}</h1><p>{{ __('finance.intro') }}</p></div></div>
    <livewire:project-finance :project-id="$project->id" />
</x-layouts.hc>
