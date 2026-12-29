<div data-file-order="{{ $fileOrder }}">
    {{-- X17.2.4: the shared list screen; the tabs are the application path. --}}
    <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :add="$add" :analyze="$analyze" :error="$error"/>
</div>
