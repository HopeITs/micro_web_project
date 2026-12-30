<x-layouts.hc :title="__('applications.edit').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/>
        <x-form.head :title="__('applications.edit')" :project="$project->id"/>
        <livewire:application-form :project-id="$project->id" />
    </div>
</x-layouts.hc>
