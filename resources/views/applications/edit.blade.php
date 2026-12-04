<x-layouts.hc :title="__('applications.edit').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow">{{ __('hc.group_applications') }}</p><h1>{{ __('applications.edit') }} · <x-hc.project-number :code="$code" :number="$project->project_number"/></h1></div></div>
    <livewire:application-form :project-id="$project->id" />
</x-layouts.hc>
