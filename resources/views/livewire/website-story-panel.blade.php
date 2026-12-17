<div class="hc-story" style="display:grid;gap:12px;max-width:820px">
    @php($locked = $story['status'] === 'sent')
    <p style="margin:0"><strong>{{ __('story.status.'.($story['status'] ?? 'new')) }}</strong>
        @if($locked && $story['sent_at'])<span class="muted num"> · {{ substr((string) $story['sent_at'], 0, 10) }}</span>@endif
        @if($story['web'])<span> · <a href="{{ $story['web'] }}" target="_blank" rel="noopener noreferrer">{{ __('story.on_website') }}</a></span>@endif</p>
    @if($story['return_note'] && ! $locked)<x-hc.alert type="warning">{{ $story['return_note'] }}</x-hc.alert>@endif

    <dl style="display:flex;flex-wrap:wrap;gap:6px 20px;margin:0" data-story-facts>
        @foreach($story['facts'] as $key => $value)
            <div><dt class="muted" style="display:inline">{{ __('story.facts.'.$key) }}:</dt> <dd style="display:inline;margin:0">{{ $value ?? '—' }}</dd></div>
        @endforeach
    </dl>

    @if($story['loss_story'])
        <details><summary>{{ __('story.loss_story') }}</summary><p dir="auto" style="white-space:pre-line">{{ $story['loss_story'] }}</p></details>
    @endif

    @if($story['progress'] !== null)
        @php($progress = $story['progress'])
        <section data-story-progress style="display:grid;gap:6px;border:1px solid var(--hc-line, #d8dde6);border-radius:8px;padding:10px">
            <p style="margin:0"><strong>{{ __('story.progress.title') }}:</strong>
                <span data-stage="{{ $progress['stage'] }}">{{ __('story.progress.'.$progress['stage']) }}</span></p>
            @if($progress['story'] || $progress['name'] || $progress['skills'])
                <details><summary>{{ __('story.progress.english') }}</summary>
                    @foreach(['name' => 'name', 'story' => 'story', 'skills' => 'skills'] as $key => $label)
                        @if($progress[$key])<p style="margin:6px 0 0"><span class="muted">{{ __('story.progress.'.$label) }}:</span><br><span dir="auto" style="white-space:pre-line">{{ strip_tags($progress[$key]) }}</span></p>@endif
                    @endforeach
                </details>
            @endif
        </section>
    @endif

    @foreach(['story' => 10, 'skills' => 3] as $key => $rows)
        <label style="display:grid;gap:4px"><span>{{ __('story.fields.'.$key) }}</span>
            <textarea class="hc-input" rows="{{ $rows }}" dir="auto" maxlength="5000" wire:model="form.{{ $key }}" @disabled($locked)></textarea>
            @error('form.'.$key)<span class="hc-error">{{ $message }}</span>@enderror
        </label>
    @endforeach

    @if($story['governorates'] !== [])
        <label style="display:grid;gap:4px;max-width:260px"><span>{{ __('story.fields.governorate') }}</span>
            <select class="hc-input" wire:model="form.governorate" @disabled($locked)>
                <option value="">—</option>
                @foreach($story['governorates'] as $value)<option value="{{ $value }}">{{ __('story.governorates.'.$value) }}</option>@endforeach
            </select>
            @error('form.governorate')<span class="hc-error">{{ $message }}</span>@enderror
        </label>
    @endif

    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:end" x-data="{ failed: false }">
        @foreach(['latitude', 'longitude'] as $key)
            <label style="display:grid;gap:4px;flex:1 1 160px"><span>{{ __('story.fields.'.$key) }}</span>
                <input class="hc-input ltr" type="text" inputmode="decimal" data-digits="decimal" wire:model="form.{{ $key }}" @disabled($locked)>
                @error('form.'.$key)<span class="hc-error">{{ $message }}</span>@enderror
            </label>
        @endforeach
        @unless($locked)
            <x-hc.button type="button" size="sm" variant="ghost" icon="map"
                x-on:click="failed = false; navigator.geolocation ? navigator.geolocation.getCurrentPosition((p) => { $wire.set('form.latitude', p.coords.latitude.toFixed(7), false); $wire.set('form.longitude', p.coords.longitude.toFixed(7), false) }, () => failed = true, { enableHighAccuracy: true }) : failed = true">{{ __('story.here') }}</x-hc.button>
            <span class="hc-error" x-show="failed" x-cloak>{{ __('story.no_position') }}</span>
        @endunless
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        @if($locked)
            <x-hc.button type="button" size="sm" variant="ghost" wire:click="reopen">{{ __('story.reopen') }}</x-hc.button>
        @else
            <x-hc.button type="button" size="sm" variant="ghost" wire:click="save" wire:loading.attr="disabled">{{ __('story.save') }}</x-hc.button>
            <x-hc.button type="button" size="sm" wire:click="send" wire:confirm="{{ __('story.confirm_send') }}" wire:loading.attr="disabled">{{ __('story.send') }}</x-hc.button>
        @endif
        <span role="status">{{ $message }}</span>
    </div>
</div>
