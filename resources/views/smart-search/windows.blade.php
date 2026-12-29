{{-- The two windows of «البحث الذكي», drawn by its head and by the list page: «المحفوظة» (savedOpen) and «حفظ» (saveOpen), both flags of the
     x-data around it. Needs $head: saved, source and views (HasSmartFilters::filterBar()['views']). --}}
@php
    $views = $head['views'];
    $active = $views['active'] ?? null;
    $modeIcons = ['table' => 'table', 'chart' => 'chart', 'records' => 'clipboard'];
@endphp
{{-- «المحفوظة»: the ready views by section and the saved ones; each opens the screen filled in. --}}
<div class="hc-drawer-root" x-show="savedOpen" x-cloak x-on:keydown.escape.window="savedOpen = false">
    <div class="hc-overlay" x-on:click="savedOpen = false" aria-hidden="true"></div>
    <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('smart.saved_title') }}" x-trap.noscroll="savedOpen" x-data="{ find: '' }">
        <header>
            <h2>{{ __('smart.saved_title') }}</h2>
            <button type="button" class="hc-icon-btn" x-on:click="savedOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
        </header>
        <div class="hc-drawer-body hc-ss-saved" data-saved>
            <label class="hc-field"><span class="sr-only">{{ __('smart.saved_find') }}</span>
                <input class="hc-input" type="search" x-model="find" placeholder="{{ __('smart.saved_find') }}" autocomplete="off"></label>
            @forelse($head['saved'] as $group)
                <details class="hc-ss-group" @if($group['key'] === 'mine' || $group['key'] === $head['source'] || $loop->first) open @endif wire:key="ss-group-{{ $group['key'] }}" data-saved-group="{{ $group['key'] }}">
                    <summary>{{ $group['label'] }} <span class="muted">{{ count($group['items']) }}</span></summary>
                    <ul>
                        @foreach($group['items'] as $item)
                            <li x-show="find === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($item['label'].' '.$item['hint'])) }}.includes(find.toLowerCase())">
                                <a href="{{ $item['href'] }}" data-saved-item><x-hc.icon :name="$modeIcons[$item['mode']]" :size="15"/><span>{{ $item['label'] }}@if($item['hint'])<small class="muted">{{ $item['hint'] }}</small>@endif</span></a>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @empty
                <p class="hc-hint">{{ __('smart.saved_none') }}</p>
            @endforelse
        </div>
    </section>
</div>

{{-- «حفظ»: save this screen under a name, add it to «مكتبي»; the open view (own) is updated, renamed, shared or deleted here. --}}
<div class="hc-modal-root" x-show="saveOpen" x-cloak x-on:keydown.escape.window="saveOpen = false">
    <div class="hc-overlay" x-on:click="saveOpen = false" aria-hidden="true"></div>
    <section class="hc-modal hc-ss-save" role="dialog" aria-modal="true" aria-label="{{ __('smart.save_title') }}" x-trap.noscroll="saveOpen" data-save-dialog>
        <header>
            <h2>{{ __('smart.save_title') }}</h2>
            <button type="button" class="hc-icon-btn" x-on:click="saveOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
        </header>
        <div class="hc-ss-save-body">
            @if($active && $active['own'])
                <div class="hc-ss-current" wire:key="ss-current-{{ $active['id'] }}" x-data="{ renaming: false, name: @js($active['name']) }">
                    <p><strong>{{ $active['name'] }}</strong>@if($active['changed']) <span class="hc-view-tag">{{ __('hc.view_changed') }}</span>@endif</p>
                    <div class="hc-ss-current-actions">
                        <livewire:desk-view-pin :view-id="$active['id']" :key="'ss-desk-'.$active['id']"/>
                        @if($active['changed'])
                            <x-hc.button variant="secondary" size="sm" wire:click="overwriteView({{ $active['id'] }})">{{ __('hc.view_overwrite') }}</x-hc.button>
                        @endif
                        <x-hc.button variant="ghost" size="sm" x-on:click="renaming = ! renaming">{{ __('hc.view_rename') }}</x-hc.button>
                        <x-hc.button variant="ghost" size="sm" wire:click="toggleDefaultView({{ $active['id'] }})">{{ $active['default'] ? __('hc.view_unset_default') : __('hc.view_make_default') }}</x-hc.button>
                        @if($active['shared'] || $views['can_share'])
                            <x-hc.button variant="ghost" size="sm" wire:click="toggleShareView({{ $active['id'] }})">{{ $active['shared'] ? __('hc.view_unshare') : __('hc.view_share') }}</x-hc.button>
                        @endif
                        <x-hc.button variant="ghost" size="sm" wire:click="deleteView({{ $active['id'] }})" wire:confirm="{{ __('hc.view_confirm_delete') }}">{{ __('hc.view_delete') }}</x-hc.button>
                    </div>
                    <form class="hc-view-form" x-show="renaming" x-cloak @submit.prevent="$wire.renameView({{ $active['id'] }}, name).then(() => { if (! $wire.viewError) renaming = false })">
                        <label class="hc-field grow"><span class="hc-label">{{ __('hc.view_name') }}</span><input class="hc-input" x-model="name" maxlength="120" autocomplete="off"></label>
                        <x-hc.button type="submit" variant="secondary" size="sm">{{ __('hc.view_rename') }}</x-hc.button>
                    </form>
                </div>
            @endif
            @if($views['can_save'] ?? false)
                <form class="hc-view-form" x-data="{ name: '' }" @submit.prevent="$wire.saveView(name).then(() => { if (! $wire.viewError) name = '' })" data-save-new>
                    <label class="hc-field grow"><span class="hc-label">{{ $active && $active['own'] ? __('smart.save_as_new') : __('hc.view_name') }}</span>
                        <input class="hc-input" x-model="name" maxlength="120" autocomplete="off" placeholder="{{ __('smart.save_placeholder') }}"></label>
                    <x-hc.button type="submit" size="sm" icon="check">{{ __('smart.save') }}</x-hc.button>
                </form>
                <p class="hc-hint">{{ __('smart.save_hint') }}</p>
            @else
                <p class="hc-hint">{{ __('hc.view_nothing_to_save') }}</p>
            @endif
            @if($views['error'] ?? null)
                <p class="hc-view-msg is-error" role="alert">{{ $views['error'] }}</p>
            @elseif($views['notice'] ?? null)
                <p class="hc-view-msg" role="status">{{ $views['notice'] }}</p>
            @endif
        </div>
    </section>
</div>
