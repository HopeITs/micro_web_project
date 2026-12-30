<x-layouts.hc :title="__('annexes.'.$kind).' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/>
        <x-form.head :title="__('annexes.'.$kind)" :project="$project->id"/>
        <livewire:project-annex :project-id="$project->id" />
    </div>
</x-layouts.hc>
