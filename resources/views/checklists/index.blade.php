<x-layouts.hc :title="__('checklists.list.title')">
    {{-- X17.3: the heading and the buttons are the list's own (the sentence of its conditions). The old address (q, state, cities, sort, dir) is mapped by the component. --}}
    <livewire:checklist-list :initial="$initial" />
</x-layouts.hc>
