<x-layouts.hc :title="__('restored.title')">
    <div class="hc-page-head"><h1>{{ __('restored.title') }}</h1></div>
    <x-project.step :project="$projectId"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $projectId])" :label="__('restored_editor.project_file')"/></x-project.step>
    <livewire:project-restored-items :project-id="$projectId"/>
</x-layouts.hc>
