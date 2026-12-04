@php
    $en = app()->getLocale() === 'en';
    $name = fn ($ar, $enName) => $en && $enName ? $enName : $ar;
    $money = fn ($v) => number_format((float) $v, str_contains((string) $v, '.') ? 2 : 0);
    $locale = app()->getLocale();
@endphp
<div>
    @include('partials.filters-style')
    <x-hc.card :flush="true">
        {{-- X7 T8c: the one-row list bar (views as tabs with counts, search and ask, cities, filters drawer, columns and export). --}}
        <x-hc.list-bar :bar="$listBar" :picker="$columnPicker" :export="true"/>

        {{-- The year and the month are not dataset filters (they cut the date of the view), so they stay as one compact row. --}}
        <div class="hc-toolbar" style="align-items:flex-end">
            <div class="hc-field">
                <label class="hc-label" for="pay-year">{{ __('finance.payments.year') }}</label>
                <select id="pay-year" class="hc-select" wire:model.live="year">
                    <option value="">{{ __('finance.payments.all') }}</option>
                    @for($y = now()->year + 2; $y >= 2018; $y--)<option value="{{ $y }}">{{ $y }}</option>@endfor
                </select>
            </div>
            <div class="hc-field">
                <label class="hc-label" for="pay-month">{{ __('finance.payments.month') }}</label>
                <select id="pay-month" class="hc-select" wire:model.live="month">
                    <option value="">{{ __('finance.payments.all') }}</option>
                    @for($m = 1; $m <= 12; $m++)<option value="{{ $m }}">{{ $m }}</option>@endfor
                </select>
            </div>
        </div>
        @if($relaxed)<p class="hc-hint" style="margin:0;padding:0 20px 8px">{{ __('hc.pay_view_relaxed') }}</p>@endif

        @if($totals->isNotEmpty())
        <div style="padding:12px 20px;border-block-end:1px solid var(--line)">
            <p class="hc-label" style="margin:0 0 6px">{{ __('finance.payments.totals') }}</p>
            <div class="hc-chips">
                @foreach($totals as $t)<x-hc.badge tone="brand"><span class="num">{{ $money($t->total) }}</span>&nbsp;{{ $t->currency }} · {{ __('finance.payments.count', ['count' => $t->installments]) }}</x-hc.badge>@endforeach
            </div>
            <p class="hc-hint" style="margin:6px 0 0">{{ __('finance.payments.currency_note') }}</p>
        </div>
        @endif

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('finance.payments.none')" icon="calendar">{{ __('finance.payments.none_hint') }}</x-hc.empty>
            @else
            <table class="hc-table stack" data-smart="off">
                <thead><tr>
                    @foreach($table['columns'] as $col)
                        @php($dir = $col['dir'])
                        <th scope="col" @class(['num' => $col['field']->numeric()]) aria-sort="{{ $dir === 'asc' ? 'ascending' : ($dir === 'desc' ? 'descending' : 'none') }}" wire:key="th-{{ $col['key'] }}">
                            @if($col['sortable'])
                                <button type="button" class="hc-sort @if($dir) is-sorted @endif" wire:click="sortBy('{{ $col['key'] }}', $event.shiftKey)" title="{{ __('hc.sort_hint') }}">
                                    <span>{{ $col['label'] }}</span>
                                    <span class="hc-sort-ind" aria-hidden="true">{{ $dir === 'asc' ? '▲' : ($dir === 'desc' ? '▼' : '↕') }}</span>
                                    @if($col['priority'])<sup class="hc-sort-pri">{{ $col['priority'] }}</sup>@endif
                                    @if($dir)<span class="sr-only">({{ __('hc.sort_'.$dir) }})</span>@endif
                                </button>
                            @else
                                {{ $col['label'] }}
                            @endif
                        </th>
                    @endforeach
                    <th></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr wire:key="inst-{{ $r->id }}" @class(['hc-fin-overdue' => ! $r->row_paid && $r->row_due !== null && substr((string) $r->row_due, 0, 10) < now()->toDateString()])>
                        @foreach($table['columns'] as $col)
                            @php($cell = $col['field']->cell($r))
                            <td data-label="{{ $col['label'] }}" @class(['num' => $col['field']->numeric()])>
                                @if($cell['text'] === '')
                                    {{ __('hc.not_set') }}
                                @elseif($cell['badge'])
                                    <x-hc.badge :tone="$cell['tone']" :icon="$cell['icon']">{{ $cell['text'] }}</x-hc.badge>
                                @else
                                    <span @class([$cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span>
                                @endif
                            </td>
                        @endforeach
                        <td class="full"><a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('finance.show', ['locale' => $locale, 'project' => $r->project_id]) }}"><x-hc.icon name="wallet" :size="16"/>{{ __('finance.payments.open') }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>

        @if($rows->total() > $table['per_page_choices'][0] || $rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">
                    @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
            </label>
            @if($rows->lastPage() > 1)
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
            @endif
        </div>
        @endif
    </x-hc.card>
</div>
