<section class="hc-meeting-attachments" id="attachments" aria-labelledby="meeting-attachments-title">
    <h3 class="hc-h2" id="meeting-attachments-title">{{ __('field.meeting.minutes_attachments') }}</h3>
    @if($message !== '')<x-hc.alert type="success">{{ $message }}</x-hc.alert>@endif

    @if($rows->isEmpty())
        <p class="hc-hint">{{ __('attachments.empty') }}</p>
    @else
        <div class="hc-table-wrap">
        <table class="hc-table stack">
            <thead><tr><th>{{ __('attachments.name') }}</th><th>{{ __('field.meeting.minutes_attachment_upload_date') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($rows as $file)
                @php($url = route('attachments.file', ['locale' => $locale, 'attachment' => $file->id]))
                <tr wire:key="meeting-file-{{ $file->id }}">
                    <td data-label="{{ __('attachments.name') }}"><span dir="auto">{{ $file->original_name ?: '#'.$file->id }}</span></td>
                    <td data-label="{{ __('field.meeting.minutes_attachment_upload_date') }}">{{ $file->uploaded_at ? substr((string) $file->uploaded_at, 0, 10) : '—' }}</td>
                    <td>
                    <div class="hc-meeting-file-actions">
                        @if($file->available)
                            <x-hc.button size="sm" variant="ghost" :href="$url.'?download=1'">{{ __('attachments.download') }}</x-hc.button>
                        @else
                            <x-hc.badge tone="warn">{{ __('attachments.not_moved') }}</x-hc.badge>
                        @endif
                        @if($types->isNotEmpty())
                            <x-hc.button type="button" size="sm" variant="ghost" wire:click="delete({{ $file->id }})" wire:confirm="{{ __('attachments.confirm_delete') }}">{{ __('attachments.delete') }}</x-hc.button>
                        @endif
                    </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    @endif
    @if($hidden)<p class="hc-hint">{{ trans_choice('attachments.hidden_note', $hidden, ['count' => $hidden]) }}</p>@endif

    @if($canUploadMinutes)
        @php($filesError = $errors->first('files') ?: $errors->first('files.*'))
        <form wire:submit="saveFiles" class="hc-attach" x-data="attachDrop" x-on:dragover.prevent x-on:drop.prevent
            x-on:livewire-upload-start="start()" x-on:livewire-upload-progress="progress = $event.detail.progress"
            x-on:livewire-upload-finish="stop()" x-on:livewire-upload-error="stop()" x-on:livewire-upload-cancel="stop()">
            @include('livewire.partials.attachment-drop-zone', ['chooseFilesLabel' => __('field.meeting.minutes_attachments_add')])
            @error('uploadType')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
            @if($files)
                <ul>
                    @foreach($files as $file)<li dir="auto">{{ $file->getClientOriginalName() }}</li>@endforeach
                </ul>
                <div class="hc-meeting-upload-actions">
                    <x-hc.button type="submit" variant="secondary" icon="upload" wire:loading.attr="disabled" wire:target="files,saveFiles">{{ __('attachments.upload') }}</x-hc.button>
                </div>
            @endif
        </form>
    @endif
</section>
