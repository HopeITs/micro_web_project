{{-- The project of an attendee row: the shared way to choose a project (a bare number or a beneficiary's name; suggestions; a click picks). $path = state path of the row. --}}
<span style="position:relative;display:inline-block" data-meeting-project>
    <input class="hc-input" style="width:11rem" type="search" placeholder="{{ __('agenda.smart.placeholder') }}" autocomplete="off"
        wire:model.live.debounce.300ms="state.{{ $path }}.project" wire:focus="focusRow('{{ $path }}')" @disabled($dis)>
    @if($activeRow === $path && $rowHits->isNotEmpty())
        <ul class="hc-agenda-results" role="listbox" style="position:absolute;inset-inline-start:0;top:100%;min-width:18rem;z-index:20;background:var(--surface)">
            @foreach($rowHits as $b)
                <li role="option" aria-selected="false" wire:key="mp-{{ $path }}-{{ $b->project }}">
                    <button type="button" wire:click="pickRow('{{ $path }}', '{{ $b->project }}')" data-pick-row="{{ $b->project }}">
                        <bdi class="num"><strong>{{ $b->project }}</strong></bdi> <span>{{ $b->name }}</span> <span class="muted">{{ $b->state }}</span>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
</span>
