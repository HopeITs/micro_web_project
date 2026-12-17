<section class="hc-meeting-attachments" id="attachments" aria-labelledby="meeting-attachments-title">
    <h3 class="hc-h2" id="meeting-attachments-title">{{ __('field.meeting.minutes_attachments') }}</h3>
    @if($message !== '')<x-hc.alert type="success">{{ $message }}</x-hc.alert>@endif

    @if($rows->isEmpty())
        <p class="hc-hint">{{ __('attachments.empty') }}</p>
    @else
        <ul class="hc-meeting-attachment-list">
            @foreach($rows as $file)
                @php($url = route('attachments.file', ['locale' => $locale, 'attachment' => $file->id]))
                <li wire:key="meeting-file-{{ $file->id }}">
                    <span dir="auto">{{ $file->original_name ?: '#'.$file->id }}</span>
                    <div class="hc-toolbar">
                        @if($file->available)
                            <x-hc.button size="sm" variant="ghost" :href="$url.'?download=1'">{{ __('attachments.download') }}</x-hc.button>
                        @else
                            <x-hc.badge tone="warn">{{ __('attachments.not_moved') }}</x-hc.badge>
                        @endif
                        @if($types->isNotEmpty())
                            <x-hc.button type="button" size="sm" variant="ghost" wire:click="delete({{ $file->id }})" wire:confirm="{{ __('attachments.confirm_delete') }}">{{ __('attachments.delete') }}</x-hc.button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @if($hidden)<p class="hc-hint">{{ trans_choice('attachments.hidden_note', $hidden, ['count' => $hidden]) }}</p>@endif

    @if($types->isNotEmpty())
        <form wire:submit="saveFiles" class="hc-meeting-attachment-upload">
            @if($types->count() > 1)
                <x-hc.field :label="__('attachments.type')" for="minutes-attachment-type" :error="$errors->first('uploadType')" :required="true">
                    <select id="minutes-attachment-type" class="hc-select" wire:model="uploadType">
                        <option value="">{{ __('attachments.choose_type') }}</option>
                        @foreach($types as $t)<option value="{{ $t->id }}">{{ $name($t) }}</option>@endforeach
                    </select>
                </x-hc.field>
            @else
                @error('uploadType')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
            @endif
            <label class="hc-btn hc-btn-secondary hc-btn-sm hc-meeting-file-picker">
                <x-hc.icon name="plus" :size="16"/>{{ __('field.meeting.minutes_attachments_add') }}
                <input type="file" class="hc-drop-input" multiple wire:model="files"
                    accept="{{ collect(array_keys(config('attachments.upload.types')))->map(fn ($kind) => '.'.$kind)->implode(',') }}"
                    aria-label="{{ __('field.meeting.minutes_attachments_add') }}">
            </label>
            <span class="hc-hint" wire:loading wire:target="files,saveFiles" role="status">{{ __('attachments.uploading') }}</span>
            @if($files)
                <ul>
                    @foreach($files as $file)<li dir="auto">{{ $file->getClientOriginalName() }}</li>@endforeach
                </ul>
                <x-hc.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="files,saveFiles">{{ __('attachments.upload') }}</x-hc.button>
            @endif
            @if($filesError = ($errors->first('files') ?: $errors->first('files.*')))
                <p class="hc-error" role="alert">{{ $filesError }}</p>
            @endif
        </form>
    @endif
</section>
