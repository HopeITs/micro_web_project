<x-layouts.hc :title="__('strength.title').' '.$header['number']">
    <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$header['city_code']" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('strength.title') }}</h1><p>{{ __('strength.intro') }}</p></div></div>
    <livewire:strength-form :project-id="$project->id" />
</x-layouts.hc>
