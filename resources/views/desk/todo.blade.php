{{-- "Asked of you": one chip per kind of work with its count, and the first lines of the chosen kind. Every kind is in the page already,
     so choosing one asks the server for nothing. --}}
@php($first = $today['segments'][0]['key'])
<section class="hc-card hc-td-pad" aria-labelledby="td-todo" x-data="{ seg: @js($first) }" data-todo>
    <div class="hc-td-head">
        <h2 id="td-todo">{{ __('desk.todo') }}</h2>
        @foreach($today['segments'] as $segment)
            @if($segment['href'] !== null && $segment['count'] > 0)
                <a class="hc-td-link" href="{{ $segment['href'] }}" x-show="seg === @js($segment['key'])" @if(! $loop->first) x-cloak @endif data-all="{{ $segment['key'] }}">{{ __('desk.all', ['n' => number_format($segment['count'])]) }}</a>
            @endif
        @endforeach
    </div>
    @if(count($today['segments']) > 1)
        <div class="hc-td-segs" role="group" aria-label="{{ __('desk.kinds') }}">
            @foreach($today['segments'] as $segment)
                <button type="button" x-on:click="seg = @js($segment['key'])" x-bind:aria-pressed="seg === @js($segment['key']) ? 'true' : 'false'" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" data-segment="{{ $segment['key'] }}" data-count="{{ $segment['count'] }}">{{ __('desk.seg.'.$segment['key']) }} <span class="num">{{ number_format($segment['count']) }}</span></button>
            @endforeach
        </div>
    @else
        <p class="hc-td-one" data-segment="{{ $first }}" data-count="{{ $today['segments'][0]['count'] }}">{{ __('desk.seg.'.$first) }} <span class="num">{{ number_format($today['segments'][0]['count']) }}</span></p>
    @endif
    @foreach($today['segments'] as $segment)
        <ul class="hc-td-list" x-show="seg === @js($segment['key'])" @if(! $loop->first) x-cloak @endif data-list="{{ $segment['key'] }}">
            @forelse($segment['rows'] as $row)
                <li data-row="{{ $row['id'] }}">
                    <span @class(['hc-td-when', 'is-late' => $row['late']])>{{ $row['when'] }}</span>
                    <div>
                        <a class="hc-td-link" href="{{ $row['href'] }}"><b dir="auto">{{ $row['name'] }}</b></a>
                        <p>@if($row['step'])<b>{{ $row['step'] }}</b>@if($row['what']){{ app()->isLocale('ar') ? '، ' : ', ' }}@endif @endif @if($row['what'])<span dir="auto">{{ $row['what'] }}</span>@endif @if($row['step'] || $row['what'])·@endif {{ $row['city'] }}@if($row['number'] !== null) · <x-hc.project-number :code="$row['code']" :number="$row['number']"/>@endif</p>
                    </div>
                    <x-hc.button variant="secondary" size="sm" :href="$row['href']" aria-label="{{ $row['action'] }}: {{ $row['name'] }}">{{ $row['action'] }}</x-hc.button>
                </li>
            @empty
                <li class="hc-td-none">{{ __('desk.nothing') }}</li>
            @endforelse
        </ul>
    @endforeach
</section>
