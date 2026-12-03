{{-- "What this stage needs" (X7 T1b) with the X7: drawer for a stage task, the clearance paper and the donor (App\Livewire\ProjectNeeds). --}}
<div x-data x-on:needs-saved.window="$nextTick(() => $el.querySelector('#pj-needs-title')?.focus())">
@if($items !== [])
<section class="hc-pj-needs" aria-labelledby="pj-needs-title" data-needs>
    <h2 id="pj-needs-title" tabindex="-1">{{ __('project_page.needs.title') }}</h2>
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    <ul>
        @foreach($items as $i => $item)
            <li wire:key="need-{{ $item['key'] }}-{{ $item['drawer'] ?? $i }}" @class(['is-done' => $item['done']]) data-need="{{ $item['key'] }}" data-done="{{ $item['done'] ? '1' : '0' }}">
                <x-hc.icon :name="$item['done'] ? 'check' : 'clock'" :size="16" class="hc-pj-needs-mark"/>
                <span>
                    {{ $item['label'] }}<span class="sr-only"> — {{ __($item['done'] ? 'project_page.needs.done' : 'project_page.needs.open') }}</span>
                    @if($item['fact'])<span class="hc-pj-needs-fact num">{{ $item['fact'] }}</span>@endif
                    @if($item['drawer'])
                        <button type="button" class="hc-link hc-pj-needs-act" data-drawer="{{ $item['drawer'] }}" wire:click="open('{{ $item['drawer'] }}')"
                            aria-haspopup="dialog" wire:loading.attr="disabled">{{ $item['action'] }}</button>
                    @elseif($item['url'])<a class="hc-link" href="{{ $item['url'] }}">{{ $item['action'] }}</a>@endif
                </span>
            </li>
        @endforeach
    </ul>
</section>
@endif

@if($current)
    @php($kind = explode(':', $drawer)[0])
    <x-hc.drawer id="pj-needs-drawer" :title="__('project_page.needs.drawer.'.$kind.'_title')">
        <form id="pj-needs-form" class="hc-pj-needs-form" wire:submit="{{ ['task' => 'saveTask', 'clearance' => 'saveClearance', 'donor' => 'saveDonor'][$kind] }}" novalidate>
            @if($kind === 'task')
                <p class="hc-pj-needs-subject">{{ $current['label'] }}</p>
                <div class="hc-field">
                    <label class="hc-check" for="pj-needs-done">
                        <input type="checkbox" id="pj-needs-done" wire:model="taskDone" aria-invalid="{{ $errors->has('taskDone') ? 'true' : 'false' }}"
                            @error('taskDone') aria-describedby="pj-needs-done-error" @enderror>
                        {{ __('project_page.needs.drawer.task_done') }}
                    </label>
                    @error('taskDone')<p class="hc-error" id="pj-needs-done-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <x-hc.field :label="__('project_page.needs.drawer.task_date')" for="pj-needs-date" :hint="__('project_page.needs.drawer.task_date_hint')">
                    <input class="hc-input num" id="pj-needs-date" type="date" value="{{ now()->toDateString() }}" readonly aria-describedby="pj-needs-date-hint">
                </x-hc.field>
            @elseif($kind === 'clearance')
                @php($kinds = implode(', ', array_keys(config('attachments.upload.types'))))
                <p class="muted">{{ __('project_page.needs.drawer.clearance_note') }}</p>
                <x-hc.field :label="__('project_page.needs.drawer.clearance_file')" for="pj-needs-file" :error="$errors->first('clearanceFile')" required>
                    <input class="hc-input" id="pj-needs-file" type="file" wire:model="clearanceFile"
                        accept="{{ collect(array_keys(config('attachments.upload.types')))->map(fn ($k) => '.'.$k)->implode(',') }}"
                        aria-describedby="pj-needs-file-hint pj-needs-file-error" aria-invalid="{{ $errors->has('clearanceFile') ? 'true' : 'false' }}">
                    <p class="hc-hint" id="pj-needs-file-hint">{{ __('attachments.hint', ['kinds' => "\u{2066}".$kinds."\u{2069}", 'max' => (int) config('attachments.upload.max_kb') / 1024, 'files' => 1]) }}</p>
                    <p class="hc-hint" wire:loading wire:target="clearanceFile" role="status">{{ __('attachments.uploading') }}</p>
                </x-hc.field>
            @else
                <x-hc.field :label="__('project_page.needs.drawer.donor')" for="pj-needs-donor" :error="$errors->first('donorId')" required>
                    <select class="hc-select" id="pj-needs-donor" wire:model="donorId" aria-invalid="{{ $errors->has('donorId') ? 'true' : 'false' }}" @error('donorId') aria-describedby="pj-needs-donor-error" @enderror>
                        <option value="">—</option>
                        @foreach($donors as $d)<option value="{{ $d->id }}">{{ $locale === 'en' && $d->name_en ? $d->name_en : $d->name_ar }}</option>@endforeach
                    </select>
                </x-hc.field>
            @endif
        </form>
        <x-slot:footer>
            <x-hc.button type="submit" form="pj-needs-form" icon="check" wire:loading.attr="disabled" wire:target="saveTask,saveClearance,saveDonor,clearanceFile">{{ __('project_page.needs.drawer.save') }}</x-hc.button>
            <x-hc.button variant="ghost" wire:click="close">{{ __('project_page.needs.drawer.cancel') }}</x-hc.button>
        </x-slot:footer>
    </x-hc.drawer>
@endif
</div>
