{{--
    X8.5c: "Add to a report", beside the download action of the data page and of the summary. $reportMenu is null for an account that
    may not open the report documents (no button then). A new report starts with this result as its first page; one of the person's
    own reports gets it as a page at its end. The report the builder sent the person from comes first.
--}}
@if($reportMenu !== null)
    <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false" data-add-report>
        <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu" data-add-document title="{{ __('data.add_to_report_hint') }}">
            <x-hc.icon name="file" :size="16"/><span class="hc-act-text">{{ __('data.add_to_report') }}</span> <span aria-hidden="true">▾</span>
        </button>
        <div class="hc-dropdown hc-filter-menu hc-add-report-menu" x-show="open" x-cloak role="menu" aria-label="{{ __('data.add_to_report_where') }}">
            <p class="hc-hint">{{ __('data.add_to_report_where') }}</p>
            @if($reportMenu['target'] !== null)
                <button type="button" role="menuitem" wire:click="addToReport({{ $reportMenu['target']['id'] }})" @click="open = false" data-add-target>
                    {{ __('data.add_to_target', ['name' => $reportMenu['target']['name']]) }}<small class="hc-hint">{{ __('data.add_to_report_end_hint') }}</small>
                </button>
            @endif
            <button type="button" role="menuitem" wire:click="addToReport(null)" @click="open = false" data-add-new>
                {{ __('data.add_to_new_report') }}<small class="hc-hint">{{ __('data.add_to_new_report_hint') }}</small>
            </button>
            @foreach($reportMenu['reports'] as $r)
                @continue($reportMenu['target'] !== null && $reportMenu['target']['id'] === $r['id'])
                <button type="button" role="menuitem" wire:key="add-r-{{ $r['id'] }}" wire:click="addToReport({{ $r['id'] }})" @click="open = false" data-add-existing>
                    {{ $r['name'] }}<small class="hc-hint">{{ __('data.add_to_report_end_hint') }}</small>
                </button>
            @endforeach
            @if($reportMenu['more'])
                <a role="menuitem" href="{{ route('reports.documents', ['locale' => app()->getLocale()]) }}" data-add-more>{{ __('data.add_to_report_more') }}</a>
            @endif
        </div>
    </div>
@endif
