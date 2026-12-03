{{-- X7 T6: add on a project. Step 1 the search (uses the Ctrl+K list styles), step 2 the actions this account may do on that project. --}}
<div>
    @if($chosen === null)
        <x-hc.card :title="__('hc.qa.search_title')">
            <div class="hc-field">
                <label for="qa-term">{{ __('hc.picker_placeholder') }}</label>
                <input id="qa-term" type="search" class="hc-input" wire:model.live.debounce.250ms="term" autocomplete="off" spellcheck="false" autofocus
                       placeholder="{{ __('hc.picker_placeholder') }}" aria-controls="qa-results">
            </div>
            <div id="qa-results" class="hc-cmdk-list" role="list" style="margin-block-start:8px">
                @if($results)
                    <p class="hc-cmdk-label">{{ __('hc.picker_choose') }}</p>
                    @foreach($results as $item)
                        @if($kind === 'finance')
                            <a class="hc-cmdk-item" role="listitem" href="{{ $item['url'] }}" wire:key="qa-{{ $item['project'] }}">
                        @else
                            <button type="button" class="hc-cmdk-item" role="listitem" wire:click="choose({{ $item['project'] }})" wire:key="qa-{{ $item['project'] }}" style="width:100%;border:0;background:none;text-align:start;font:inherit;cursor:pointer">
                        @endif
                            <span class="hc-cmdk-icon"><x-hc.icon name="folder" :size="18"/></span>
                            <span class="hc-cmdk-text"><strong>{{ $item['title'] }}</strong>@if(! empty($item['meta']))<small>{{ $item['meta'] }}</small>@endif</span>
                            @if(! empty($item['state']))<x-hc.badge :tone="$item['tone']" :icon="$item['stateIcon']">{{ $item['state'] }}</x-hc.badge>@endif
                        @if($kind === 'finance')</a>@else</button>@endif
                    @endforeach
                @elseif(trim($term) !== '')
                    <x-hc.empty :title="__('hc.cmdk_none_title')" icon="search">{{ __('hc.qa.none') }}</x-hc.empty>
                @else
                    <p class="muted" style="margin:8px">{{ __('hc.picker_hint') }}</p>
                @endif
            </div>
        </x-hc.card>
    @else
        <p style="margin-block-end:12px"><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="back"><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>{{ __('hc.qa.other_project') }}</button></p>
        <x-hc.card :title="$chosen['number'].' · '.$chosen['name']" :subtitle="$chosen['city']">
            @if($chosen['actions'])
                <p class="muted" style="margin-block-end:8px">{{ __('hc.qa.what') }}</p>
                <div class="hc-cmdk-list" role="list">
                    @foreach($chosen['actions'] as $action)
                        @if($action['url'])
                            <a class="hc-cmdk-item" role="listitem" href="{{ $action['url'] }}" data-add="{{ $action['key'] }}">
                                <span class="hc-cmdk-icon"><x-hc.icon :name="$action['icon']" :size="18"/></span>
                                <span class="hc-cmdk-text"><strong>{{ $action['title'] }}</strong><small>{{ __('hc.qa.hint.'.$action['key']) }}</small></span>
                            </a>
                        @endif
                    @endforeach
                </div>
            @else
                <x-hc.empty :title="__('hc.qa.nothing_title')" icon="search">{{ __('hc.qa.nothing') }}</x-hc.empty>
            @endif
        </x-hc.card>
        {{-- Attachments are added right here; the panel decides itself what this account may see and upload. --}}
        @if(collect($chosen['actions'])->contains('key', 'attachments'))
            <div style="margin-block-start:16px" data-add="attachments">
                <livewire:attachments-panel owner="project" :owner-id="$chosen['id']" :counted="false" :key="'qa-files-'.$chosen['id']" />
            </div>
        @endif
    @endif
</div>
