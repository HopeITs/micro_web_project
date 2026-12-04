<x-layouts.hc :title="__('audit.title').' · '.__('audit.tab_desktop')">
    <div class="hc-page-head">
        <div><p class="hc-eyebrow">{{ __('hc.group_tools') }}</p><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1>{{ __('audit.title') }}</h1><x-hc.badge>{{ __('audit.read_only') }}</x-hc.badge></div><p>{{ __('audit.desktop_intro') }}</p></div>
    </div>

    {{-- X7 T10d: the list is live (shared list bar); its own access check runs on every round trip. --}}
    <livewire:admin-audit-desktop-list/>
</x-layouts.hc>
