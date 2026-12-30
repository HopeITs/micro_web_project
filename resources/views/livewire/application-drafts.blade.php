<div @if($drafts === []) hidden @endif>
    @if($drafts !== [])
    @php($locale = app()->getLocale())
    {{-- A few drafts stand open; many are folded in one line. --}}
    <x-form.fold class="fm-panel" :title="__('applications.drafts.title').' ('.count($drafts).')'" :open="count($drafts) <= 2">
        <ul class="fm-lines">
        @foreach($drafts as $d)
            <li wire:key="draft-{{ $d['id'] }}">
                <div><strong>{{ $d['person'] ?: (\Illuminate\Support\Str::limit($d['name'], 60) ?: '—') }}</strong>@if($d['person'] && $d['name']) · {{ \Illuminate\Support\Str::limit($d['name'], 60) }}@endif
                    <small><span class="ltr">{{ ($codes[$d['city']] ?? '').'-'.$d['number'] }}</span>@if($d['project_id']) · {{ __('applications.drafts.edit_of_saved') }}@endif · {{ __('applications.drafts.saved') }} <bdi class="num">{{ str_replace('T', ' ', substr($d['saved_at'], 0, 16)) }}</bdi></small></div>
                <div class="fm-line-acts">
                    <x-hc.button size="sm" variant="secondary" :href="$d['project_id'] ? route('applications.edit', ['locale' => $locale, 'project' => $d['project_id']]) : route('applications.create', ['locale' => $locale, 'draft' => $d['id']])">{{ __('applications.drafts.resume') }}</x-hc.button>
                    <x-hc.button size="sm" variant="ghost" wire:click="discard('{{ $d['id'] }}')" wire:confirm="{{ __('applications.drafts.confirm_discard') }}">{{ __('applications.drafts.discard') }}</x-hc.button>
                </div>
            </li>
        @endforeach
        </ul>
        <p class="hc-hint">{{ __('applications.drafts.intro', ['days' => \App\Services\Drafts\ApplicationDraftStore::RETENTION_DAYS]) }}</p>
    </x-form.fold>
    @endif
</div>
