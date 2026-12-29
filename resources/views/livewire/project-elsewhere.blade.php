{{-- X17.3.6 this project's rows in the other lists, each a link to that list on this project alone; nothing when there are none. --}}
<div class="hc-pf-elsewhere">
    @if($links !== [])
        <nav class="hc-card hc-pf-card" aria-labelledby="pf-elsewhere-title">
            <h2 id="pf-elsewhere-title">{{ __('project_file.elsewhere.title') }}</h2>
            <ul>
                @foreach($links as $link)
                    <li><a href="{{ $link['url'] }}" data-elsewhere="{{ $link['key'] }}" data-count="{{ $link['count'] }}"><x-hc.icon :name="$link['icon']" :size="18"/>{{ $link['label'] }}</a></li>
                @endforeach
            </ul>
        </nav>
    @endif
</div>
