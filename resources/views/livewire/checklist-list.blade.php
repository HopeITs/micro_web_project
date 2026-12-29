<div class="ckl" data-file-order="{{ $fileOrder }}">
    {{-- X17.3: the shared list screen; the tabs are the application path. The button starts a checklist: the project by its number or the beneficiary's name. --}}
    <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :add="$add" :error="$error" :picks="false"/>
</div>
