<x-layouts.hc :title="__('annexes.'.$kind).' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_project')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><x-hc.project-number :code="$code" :number="$project->project_number"/> · {{ $project->name }}</p><h1>{{ __('annexes.'.$kind) }}</h1><p>{{ __('annexes.'.$kind.'_intro') }}</p></div></div>
    <livewire:project-annex :project-id="$project->id" />
</x-layouts.hc>
