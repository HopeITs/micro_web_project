<x-layouts.hc :title="__('data.reports_title')">
    {{-- W4 «البحث الذكي», modes «جدول» and «رسم» (the records are /explore, the same head): every source the account reads. --}}
    <x-hc.data-hub/>
    <livewire:pivot-workbench />
</x-layouts.hc>
