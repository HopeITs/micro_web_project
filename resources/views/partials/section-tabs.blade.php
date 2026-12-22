{{-- The tabs of a section (App\Support\Sections). $section; $current = the tab's key. One tab shows no strip. --}}
@php($tabs = auth()->user() ? \App\Support\Sections::tabs($section, auth()->user(), (string) ($current ?? '')) : [])
@if(count($tabs) > 1)
    <nav class="fam-viewtabs" style="overflow-x:auto;max-width:100%" aria-label="{{ __('hc.section_views') }}"
         x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'center' })">
        @foreach($tabs as $tab)
            <a href="{{ $tab['url'] }}" style="flex:none;white-space:nowrap" data-section-tab="{{ $tab['key'] }}" @if($current === $tab['key']) aria-current="page" @endif>{{ $tab['label'] }}</a>
        @endforeach
    </nav>
@endif
