@props(['label' => null, 'hint' => null, 'results' => [], 'picked' => '', 'typed' => false, 'q' => 'projectQ', 'id' => 'project-picker'])
{{-- The one project chooser (owner rule, 16 Dec 2026): a bare number or a beneficiary name, suggestions, a click picks. Used with App\Livewire\Concerns\PicksProject. --}}
<div class="hc-field" data-project-picker>
    <label class="hc-label" for="{{ $id }}">{{ $label ?? __('agenda.project') }}</label>
    @if($picked !== '')
        <div class="hc-agenda-picked" data-picked-project>
            <div><bdi class="num"><strong>{{ $picked }}</strong></bdi></div>
            <x-hc.button type="button" size="sm" variant="ghost" wire:click="clearProjectPick" data-project-clear>{{ __('agenda.smart.change') }}</x-hc.button>
        </div>
    @else
        <input class="hc-input" type="search" id="{{ $id }}" wire:model.live.debounce.300ms="{{ $q }}" placeholder="{{ __('agenda.smart.placeholder') }}" autocomplete="off" aria-describedby="{{ $id }}-hint" data-project-search>
        <p class="hc-hint" id="{{ $id }}-hint">{{ $hint ?? __('agenda.project_hint_required') }}</p>
        @if($typed && $results === [])<p class="muted" style="margin:4px 0 0">{{ __('agenda.smart.none') }}</p>@endif
        @if($results !== [])
            <ul class="hc-agenda-results" role="listbox" aria-label="{{ __('agenda.project') }}">
                @foreach($results as $p)
                    <li role="option" aria-selected="false" wire:key="pk-{{ $p['id'] }}">
                        <button type="button" wire:click="pickProjectResult({{ $p['id'] }})" data-pick="{{ $p['id'] }}">
                            <bdi class="num"><strong>{{ $p['label'] }}</strong></bdi>
                            <span>{{ $p['name'] ?? '—' }}</span>
                            <span class="muted">@if($p['next']){{ __('agenda.smart.next', ['step' => $p['next']]) }}@else{{ $p['state'] }}@endif</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
    @error('projectPick')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
</div>
