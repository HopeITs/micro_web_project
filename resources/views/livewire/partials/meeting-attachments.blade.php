<section class="hc-meeting-attachments" id="attachments" aria-labelledby="meeting-attachments-title"
    x-data="{ fileToDelete: null, deleting: false }">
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
                            <x-hc.button type="button" size="sm" variant="ghost"
                                x-on:click="fileToDelete = {{ $file->id }}; $refs.deleteDialog.showModal()">{{ __('attachments.delete') }}</x-hc.button>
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

    <dialog class="hc-install-dialog hc-meeting-delete-dialog" x-ref="deleteDialog" wire:ignore.self
        x-on:cancel="if (deleting) $event.preventDefault()"
        x-on:close="fileToDelete = null"
        aria-labelledby="meeting-file-delete-title" aria-describedby="meeting-file-delete-message">
        <h3 class="hc-h2" id="meeting-file-delete-title">{{ __('attachments.delete') }}</h3>
        <p id="meeting-file-delete-message">{{ __('attachments.confirm_delete') }}</p>
        <div class="hc-meeting-delete-actions">
            <x-hc.button type="button" variant="secondary" autofocus x-bind:disabled="deleting"
                x-on:click="$refs.deleteDialog.close()">{{ __('people.cancel') }}</x-hc.button>
            <x-hc.button type="button" x-bind:disabled="deleting" x-on:click="
                if (deleting || fileToDelete === null) return;
                deleting = true;
                try {
                    await $wire.delete(fileToDelete);
                    $refs.deleteDialog.close();
                } finally {
                    deleting = false;
                }
            ">{{ __('attachments.delete') }}</x-hc.button>
        </div>
    </dialog>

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
