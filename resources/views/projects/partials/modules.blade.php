{{-- The pages of the project's other sections, one quiet row each with its live summary: those of the current stage first. --}}
@php
    $modules = collect($page['modules'])->keyBy('key');
    $rows = collect($page['focus'])->map(fn ($key) => $modules->get($key))->filter()->concat($modules->except($page['focus'])->values());
@endphp
@if($rows->isNotEmpty())
<nav class="hc-card hc-pf-card" aria-labelledby="pf-modules-title">
    <h2 id="pf-modules-title">{{ __('project_page.other_sections') }}</h2>
    <ul class="hc-pf-modules">
        @foreach($rows as $module)
            <li>
                <a href="{{ $module['url'] }}" data-module="{{ $module['key'] }}">
                    <span>{{ $module['label'] }}@if($module['alert'])<span class="hc-pf-late"><x-hc.icon name="warning" :size="16"/><span class="sr-only">{{ __('project_page.needs_attention') }}</span></span>@endif</span>
                    @if($module['lines'] !== [])<small>{{ implode(' · ', $module['lines']) }}</small>@endif
                </a>
            </li>
        @endforeach
    </ul>
</nav>
@endif
