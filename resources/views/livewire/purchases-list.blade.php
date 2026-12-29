<div data-file-order="{{ $fileOrder }}">
    {{-- X17.2.4: the shared list screen; the tabs are the purchasing categories. --}}
    <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :add="$add" :error="$error" :tabs-label="__('purchases_list.columns.category')"/>
</div>
