<x-layouts.hc :title="__('audit.title').' · '.__('audit.tab_desktop')">
    <div class="adm-page">
        @include('admin._audit-tabs', ['current' => 'admin.audit.desktop'])
        {{-- X7 T10d: the list is live; its own access check runs on every round trip. --}}
        <livewire:admin-audit-desktop-list/>
    </div>
</x-layouts.hc>
