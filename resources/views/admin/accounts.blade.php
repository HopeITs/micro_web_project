<x-layouts.hc :title="__('admin.title')">
    <div class="adm-page">
        @include('admin._nav')
        {{-- X7 T10d: the list is live; its own access check runs on every round trip. --}}
        <livewire:admin-accounts-list/>
        <p class="adm-note">{{ __('admin.intro') }}</p>
    </div>
</x-layouts.hc>
