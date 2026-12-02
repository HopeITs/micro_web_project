@if(($page['needs'] ?? []) !== [])
<section class="hc-pj-needs" aria-labelledby="pj-needs-title" data-needs>
    <h2 id="pj-needs-title">{{ __('project_page.needs.title') }}</h2>
    <ul>
        @foreach($page['needs'] as $item)
            <li @class(['is-done' => $item['done']]) data-need="{{ $item['key'] }}" data-done="{{ $item['done'] ? '1' : '0' }}">
                <x-hc.icon :name="$item['done'] ? 'check' : 'clock'" :size="16" class="hc-pj-needs-mark"/>
                <span>
                    {{ $item['label'] }}<span class="sr-only"> — {{ __($item['done'] ? 'project_page.needs.done' : 'project_page.needs.open') }}</span>
                    @if($item['fact'])<span class="hc-pj-needs-fact num">{{ $item['fact'] }}</span>@endif
                    @if($item['url'])<a class="hc-link" href="{{ $item['url'] }}">{{ $item['action'] }}</a>@endif
                </span>
            </li>
        @endforeach
    </ul>
</section>
@endif
