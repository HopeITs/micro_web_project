{{-- Replaces the "state changed" notices (owner, 21 December 2026): read from the state history, nothing to mark as seen. --}}
<x-hc.card :title="__('desk.card.states')" :flush="true">
    @if($states->isEmpty())
        <p class="muted" style="margin:0;padding:16px 20px">{{ __('desk.states_empty', ['days' => \App\Services\Desk\DeskFacts::STATE_DAYS]) }}</p>
    @else
    <div class="hc-table-wrap">
    <table class="hc-table" data-smart="off">
        <tbody>
        @foreach($states as $p)
            @php($person = $p->projectApplicants->first()?->person)
            <tr wire:key="state-{{ $p->id }}">
                <td><a class="row-link" href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $p->id]) }}"><x-hc.project-number :code="$p->city->code" :number="$p->project_number"/></a></td>
                <td>{{ $person ? $person->first_name.' '.$person->last_name : __('hc.not_set') }}<br><span class="muted num" style="font-size:.85rem">{{ $p->changed_on }}</span></td>
                <td><x-hc.badge :tone="\App\Support\ProjectStatus::tone($p->state_en)" :icon="\App\Support\ProjectStatus::icon($p->state_en)">{{ $p->state_name }}</x-hc.badge></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @endif
</x-hc.card>
