<x-layouts.hc :title="__('visits.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('visits.back')"/></x-project.step>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('visits.title') }}</h1><p>{{ __('visits.intro') }}</p></div></div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:12px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
    <livewire:project-visits :project-id="$project->id" />
</x-layouts.hc>
