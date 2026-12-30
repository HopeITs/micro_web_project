{{--
    X17.2 the one frame of a list screen (docs/planning/x17-one-result, Stitch 4, 9 and 11), for any Livewire list on HasSmartFilters and
    HasDatasetColumns (the data sources now; the lists on HasListBar next). It draws nothing about a source itself: the screen passes the parts.

        <x-list.frame :total="$rows->total()">
            <x-slot:head>       <x-list.title .../> with the page's buttons, <x-list.conditions .../>, notes </x-slot:head>
            <x-slot:tabs>       buttons `hc-l-tab` with aria-pressed and a count </x-slot:tabs>   (leave it out: no tabs)
            <x-list.selection-bar :actions="[...]"/>
            <x-list.table :rows :table :filters :currency :card/>
            <x-slot:foot>       the totals line and the pager </x-slot:foot>
            <x-slot:windows>    the conditions panel and the dialogs </x-slot:windows>
        </x-list.frame>

    :picks="false" for a frame whose card holds no rows to tick (the statistics); then nothing below is needed.
    tabs-label: what the tabs are, when they are not states.
    pick-rows: "select all" ticks the rows themselves (pickAllRows() of App\Livewire\Concerns\ActsOnRows), at most pick-max of them.
    :pick-sums="false": the picked rows have no figures to ask the server for.
    The component needs: PicksRows (picked, pickedAll, pickedFigures()), sortTo(), setColumnFilter(), columnFilters(), dataTable().
    Shared browser state (resources/js/modules/list.js, `hcList`): panelOpen, moreOpen, downloadOpen, saveOpen, savedOpen, selecting;
    n(), total(), isOn(id), flip(id), flipShown(), shownState(), pickAll(), unpick(), figures. The page's own buttons hide while n() > 0.
    Look: resources/css/modules/lists.css (never wider than 1240px, 44px rows, tokens only). No other screen uses these classes.
--}}
@props(['total' => 0, 'picks' => true, 'tabsLabel' => null, 'pickMax' => \App\Support\Datasets\QuerySpec::MAX_VALUES, 'pickRows' => false, 'pickSums' => true])
<div {{ $attributes->class('hc-l') }} x-data="hcList({ max: {{ $pickMax }}@if(! $picks), picks: false @endif @if($pickRows), rows: true @endif @if(! $pickSums), sums: false @endif })" data-total="{{ $total }}" :class="{ 'is-selecting': selecting || n() > 0 }">
    {{ $head ?? '' }}
    <section class="hc-l-card">
        @isset($tabs)<div class="hc-l-tabs" role="group" aria-label="{{ $tabsLabel ?? __('lists.tabs') }}">{{ $tabs }}</div>@endisset
        {{ $slot }}
    </section>
    {{ $foot ?? '' }}
    {{ $windows ?? '' }}
</div>
