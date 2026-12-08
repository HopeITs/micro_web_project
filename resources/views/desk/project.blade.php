{{-- A followed project: who, what, where it stands. --}}
@php($person = $project->projectApplicants->first()?->person)
<x-hc.card :title="$person ? $person->first_name.' '.$person->last_name : __('hc.not_set')" data-desk-project="{{ $project->id }}">
    <p style="margin:0 0 6px"><x-hc.project-number :code="$project->city->code" :number="$project->project_number"/> · <span dir="auto">{{ $project->name }}</span></p>
    <p class="muted" style="margin:0">{{ __('hc.state') }}: {{ $project->state_name ?? __('hc.not_set') }}</p>
    <x-slot:footer><a href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id]) }}">{{ __('desk.open') }}</a></x-slot:footer>
</x-hc.card>
