{{-- X13.2: the account's activities of the coming seven days, and the late ones still open. --}}
<x-hc.card :title="__('agenda.desk.title')" :flush="true">
    <x-slot:actions><a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('agenda.index', ['locale' => app()->getLocale()]) }}" data-agenda-open>{{ __('agenda.desk.all') }}</a></x-slot:actions>
    @if($agenda === [])
        <p class="muted" style="margin:0;padding:14px 16px" data-agenda-empty>{{ __('agenda.desk.none') }}</p>
    @else
        <ul class="hc-agenda-desk">
            @foreach(array_slice($agenda, 0, 12) as $a)
                @php($late = $a['on_date'] < now()->toDateString())
                <li @class(['is-late' => $late]) data-desk-activity="{{ $a['id'] }}">
                    <span><strong>{{ $a['kind'] }}</strong>@if($a['project']) · <a href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $a['project_id']]) }}#progress"><bdi>{{ $a['project'] }}</bdi></a>@endif
                        @if($a['beneficiary'])<span class="muted"> · {{ $a['beneficiary'] }}</span>@endif</span>
                    <a class="muted num" href="{{ route('agenda.index', ['locale' => app()->getLocale(), 'month' => substr($a['on_date'], 0, 7), 'day' => $a['on_date']]) }}">@if($late)<b class="hc-follow-late">{{ __('agenda.desk.late') }}</b> @endif{{ $a['on_date'] }}@if($a['starts_at']) {{ $a['starts_at'] }}@endif</a>
                </li>
            @endforeach
        </ul>
    @endif
</x-hc.card>
