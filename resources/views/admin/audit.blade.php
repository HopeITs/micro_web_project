<x-layouts.hc :title="__('audit.title')">
    <div class="adm-page">
        @include('admin._audit-tabs', ['current' => 'admin.audit'])
        {{-- X7 T10d: the list is live; its own access check runs on every round trip. --}}
        <livewire:admin-audit-list/>
    </div>
</x-layouts.hc>
