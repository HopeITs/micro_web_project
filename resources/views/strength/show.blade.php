<x-layouts.hc :title="__('strength.title').' '.$header['number']">
    <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/></x-project.step>
    {{-- X9.11: the page head (with its print and appendix buttons once saved) is drawn by the component, so it follows the first save. --}}
    <livewire:strength-form :project-id="$project->id" />
</x-layouts.hc>
