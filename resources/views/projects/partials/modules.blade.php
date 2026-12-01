{{-- X7 T1: the sections of the current stage as tiles; every other section stays one click away in a single line under them. --}}
@php([$here, $other] = collect($page['modules'])->partition(fn ($m) => in_array($m['key'], $page['focus'], true)))
@if($page['modules'] !== [])
<nav class="hc-pj-modules" aria-label="{{ __('project_page.modules') }}">
    @if($here->isNotEmpty())
    <ul>
        @foreach($here as $module)
            <li><x-project.tile :module="$module"/></li>
        @endforeach
    </ul>
    @endif
    @if($other->isNotEmpty())
    <div class="hc-pj-modlinks">
        <span class="muted">{{ $here->isEmpty() ? __('project_page.modules') : __('project_page.other_sections') }}</span>
        <ul>
            @foreach($other as $module)
                <li><a class="hc-pj-modlink @if($module['alert']) is-alert @endif" href="{{ $module['url'] }}" data-module="{{ $module['key'] }}"><x-hc.icon :name="$module['icon']" :size="16"/>{{ $module['label'] }}@if($module['alert'])<x-hc.icon name="warning" :size="14"/><span class="sr-only">{{ __('project_page.needs_attention') }}</span>@endif</a></li>
            @endforeach
        </ul>
    </div>
    @endif
</nav>
@endif
