<x-layouts.hc :title="__('restored.title')">
    <div class="hc-pf fm">
        <x-project.step :project="$projectId"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $projectId])" :label="__('restored_editor.project_file')"/></x-project.step>
        <x-form.head :title="__('restored.title')" :project="$projectId"/>
        <livewire:project-restored-items :project-id="$projectId"/>
    </div>
</x-layouts.hc>
