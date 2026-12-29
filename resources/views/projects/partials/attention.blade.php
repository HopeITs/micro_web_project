@if($page['attention'] !== [])
<section class="hc-card hc-pf-card hc-pf-attention" aria-labelledby="pj-attention-title"
    x-data="{ files: {{ $page['files'] ? $page['files']['visible'] + $page['files']['hidden'] : 0 }}, others: {{ collect($page['attention'])->where('key', '!=', 'attachments')->count() }} }"
    @attachments-changed.window="files = $event.detail.total" x-show="others > 0 || files === 0">
    <h2 id="pj-attention-title"><x-hc.icon name="warning" :size="18"/>{{ __('project_page.attention.title') }}</h2>
    <ul>
        @foreach($page['attention'] as $item)
            <li data-attention="{{ $item['key'] }}" @if($item['key'] === 'attachments') x-show="files === 0" @endif>
                {{ $item['text'] }}@if($item['url']) <a class="hc-pf-link" href="{{ $item['url'] }}">{{ $item['action'] }}</a>@endif
            </li>
        @endforeach
    </ul>
</section>
@endif
