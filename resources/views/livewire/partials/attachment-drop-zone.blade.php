<div class="hc-field">
    <span class="hc-label">{{ __('attachments.files') }}<span class="req" aria-hidden="true">*</span></span>
    <div @class(['hc-drop', 'is-invalid' => $filesError !== '']) :class="{ 'is-over': over }"
        @dragenter.prevent="over = true" @dragover.prevent="over = true" @dragleave="leave($event)" @drop.prevent="drop($event)">
        <x-hc.icon name="upload" :size="26"/>
        <p class="hc-drop-text" x-text="over ? $el.dataset.over : $el.dataset.idle" data-idle="{{ __('attachments.drop') }}" data-over="{{ __('attachments.drop_now') }}">{{ __('attachments.drop') }}</p>
        <label class="hc-btn hc-btn-secondary hc-btn-sm hc-drop-button">
            <x-hc.icon name="plus" :size="16"/>{{ $chooseFilesLabel ?? __('attachments.choose_files') }}
            <input id="att-files-{{ $owner }}" x-ref="input" class="hc-drop-input" type="file" multiple wire:model="files"
                accept="{{ collect(array_keys(config('attachments.upload.types')))->map(fn ($k) => '.'.$k)->implode(',') }}"
                aria-describedby="att-files-{{ $owner }}-hint att-files-{{ $owner }}-error" aria-invalid="{{ $filesError !== '' ? 'true' : 'false' }}">
        </label>
        {{-- The kinds are Latin: isolated so their order survives a right-to-left sentence. --}}
        <p class="hc-hint" id="att-files-{{ $owner }}-hint">{{ __('attachments.hint', ['kinds' => "\u{2066}".$kinds."\u{2069}", 'max' => $maxMb, 'files' => config('attachments.upload.max_files')]) }}</p>
    </div>
    <div class="hc-drop-progress" x-show="uploading" x-cloak role="status">
        <div class="hc-progress" role="progressbar" aria-label="{{ __('attachments.upload_progress') }}" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress"><span :style="'width: ' + progress + '%'"></span></div>
        <span>{{ __('attachments.uploading') }} <span class="num" dir="ltr" x-text="progress + '%'"></span></span>
    </div>
    @if($filesError !== '')<p class="hc-error" id="att-files-{{ $owner }}-error" role="alert">{{ $filesError }}</p>@endif
</div>
