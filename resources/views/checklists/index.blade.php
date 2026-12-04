@php
    $canAdd = app(\App\Services\AccountAccess::class)->cities(auth()->user(), 'assessments.manage')->isNotEmpty();
@endphp
<x-layouts.hc :title="__('checklists.list.title')">
    <div class="hc-page-head">
        <div><h1>{{ __('checklists.list.title') }}</h1><p>{{ __('checklists.list.intro') }}</p></div>
        {{-- Start a checklist from here (owner request 22 Nov 2026): choose the project by number or beneficiary name. --}}
        @if($canAdd)<livewire:project-picker target="checklists.show" capability="assessments.manage" :label="__('checklists.list.add')" />@endif
    </div>

    {{-- X7 T8c: the live list on the shared list bar; the old address (q, state, cities, sort, dir) is mapped by the component. --}}
    <livewire:checklist-list :initial="$initial" />
</x-layouts.hc>
