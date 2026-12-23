<x-layouts.hc :title="__('visits.kinds.'.$kind).' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-hc.back :to="route('visits.hub', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('visits.back_visits')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('visits.kinds.'.$kind) }}</h1></div></div>
    <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
    <livewire:visit-form :project-id="$project->id" :kind="$kind" />
</x-layouts.hc>
