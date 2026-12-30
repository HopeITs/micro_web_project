{{-- The reports screen without an open report: a new one, the saved ones, start from scratch, the ready questions by subject. --}}
<header class="rpt-head">
    <div>
        <h1 class="rpt-h1">{{ __('data.reports_title') }}</h1>
        <p class="hc-l-note">{{ __('reports_page.lead') }}</p>
    </div>
    <x-hc.button icon="plus" wire:click="startTemplate('blank')" wire:loading.attr="disabled" data-new-report>{{ __('reports_page.start.blank') }}</x-hc.button>
</header>

@foreach(['own' => 'saved_reports', 'shared' => 'shared_with_me'] as $part => $heading)
    @if($rows[$part] !== [])
        <section class="hc-card rpt-card" aria-labelledby="rpt-{{ $part }}">
            <h2 class="rpt-h2" id="rpt-{{ $part }}">{{ __('reports_page.'.$heading) }}</h2>
            <ul class="rpt-list" x-data="{ all: false }">
                @foreach($rows[$part] as $n => $row)
                    @php($r = $row['report'])
                    <li class="rpt-row" wire:key="rep-{{ $r->id }}" @if($n >= 5) x-show="all" x-cloak @endif>
                        <a class="rpt-row-t" href="{{ route('reports.documents', ['locale' => $locale, 'r' => $r->id]) }}">
                            <strong>{{ $r->name }}</strong>
                            <span>
                                @if($part === 'shared'){{ __('reports_page.by', ['name' => $r->account?->username]) }} · @endif
                                @if($part === 'own' && $r->is_shared){{ __('reports_page.state_shared') }} · @endif
                                {{ __('reports_page.edited_ago', ['when' => $r->updated_at?->locale($locale)->diffForHumans()]) }}
                            </span>
                        </a>
                        @if($row['export'])
                            <div class="hc-l-more" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false; $refs.b.focus()">
                                <button type="button" class="hc-l-btn" x-ref="b" x-on:click="open = ! open" aria-haspopup="true" x-bind:aria-expanded="open ? 'true' : 'false'"
                                    aria-label="{{ __('reports_page.download_menu').' — '.$r->name }}"><x-hc.icon name="download" :size="18"/><span class="rpt-wide">{{ __('reports_page.download_menu') }}</span></button>
                                <div class="hc-l-menu is-more" x-show="open" x-cloak x-on:click="open = false">
                                    @foreach(['docx', 'pptx', 'xlsx', 'print'] as $format)
                                        <a href="{{ route('reports.saved.document', ['locale' => $locale, 'report' => $r->id, 'format' => $format]) }}"
                                            @if($format === 'print') target="_blank" rel="noopener" @endif>{{ __('reports_page.'.($format === 'print' ? 'download_print' : $format)) }}</a>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
                @if(count($rows[$part]) > 5)
                    <li x-show="! all"><button type="button" class="hc-l-link" x-on:click="all = true">{{ __('reports_page.show_all', ['count' => count($rows[$part])]) }}</button></li>
                @endif
            </ul>
        </section>
    @endif
@endforeach

@if($scratch['sources'] !== [])
    <section class="hc-card rpt-card" aria-labelledby="rpt-scratch">
        <h2 class="rpt-h2" id="rpt-scratch">{{ __('reports_page.scratch') }}</h2>
        @include('livewire.reports-page.scratch')
    </section>
@endif

@if($questions !== [])
    <section class="rpt-questions" aria-labelledby="rpt-questions">
        <h2 class="rpt-h2" id="rpt-questions">{{ __('reports_page.or_question') }}</h2>
        <div class="rpt-cols">
            @foreach($questions as $subject)
                <div class="rpt-col">
                    <h3>{{ $subject['label'] }}</h3>
                    <ul>
                        @foreach($subject['items'] as $item)
                            <li><a href="{{ $item['href'] }}" data-ready-report>{{ $item['label'] }}</a></li>
                        @endforeach
                        @if($subject['more'] > 0)
                            <li><a class="is-more" href="{{ $subject['href'] }}" aria-label="{{ __('reports_page.more_questions', ['count' => $subject['more']]).' — '.$subject['label'] }}">{{ __('reports_page.more_questions', ['count' => $subject['more']]) }}</a></li>
                        @endif
                    </ul>
                </div>
            @endforeach
        </div>
    </section>
@endif

<p class="rpt-ready"><button type="button" class="hc-l-link" wire:click="startTemplate('city_statistical')" wire:loading.attr="disabled">{{ __('reports_page.start.city_statistical') }}</button>
    <span class="hc-l-note">{{ __('reports_page.start_hint.city_statistical') }}</span></p>
