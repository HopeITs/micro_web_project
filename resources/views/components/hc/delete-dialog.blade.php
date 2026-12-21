@props(['id', 'title', 'message'])

<dialog id="{{ $id }}" {{ $attributes->class('hc-meeting-delete-dialog') }}
    aria-labelledby="{{ $id }}-title" aria-describedby="{{ $id }}-message">
    <div class="hc-meeting-delete-heading">
        <span class="hc-meeting-delete-icon" aria-hidden="true"><x-hc.icon name="warning" :size="24"/></span>
        <div>
            <h2 class="hc-h2" id="{{ $id }}-title">{{ $title }}</h2>
            <p id="{{ $id }}-message">{{ $message }}</p>
        </div>
    </div>
    <div class="hc-meeting-delete-actions">{{ $slot }}</div>
</dialog>
