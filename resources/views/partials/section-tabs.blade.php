{{-- The tabs of a section (App\Support\Sections). $section = requests | people; $current = the tab's key. --}}
<nav class="fam-viewtabs" style="overflow-x:auto;max-width:100%" aria-label="{{ __('hc.section_views') }}"
     x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'center' })">
    @foreach(\App\Support\Sections::tabs($section, auth()->user()) as $tab)
        <a href="{{ $tab['url'] }}" style="flex:none;white-space:nowrap" data-section-tab="{{ $tab['key'] }}" @if($current === $tab['key']) aria-current="page" @endif>{{ $tab['label'] }}</a>
    @endforeach
</nav>
