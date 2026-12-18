@php
    $locale = app()->getLocale();
    $dropdowns = [
        'years' => ['label' => __('field.meeting.year'), 'options' => $yearOptions->mapWithKeys(fn ($y) => [(int) $y => (string) $y])->all(), 'chosen' => $chosenYears, 'all' => __('field.meeting.all_years')],
        'careers' => ['label' => __('field.meeting.career'), 'options' => $careerNames, 'chosen' => $chosenCareers, 'all' => __('field.meeting.all_careers')],
    ];
    if ($permitted->count() > 1) {
        $dropdowns['cities'] = ['label' => __('hc.cities'), 'options' => $cityNames, 'chosen' => $chosenCities, 'all' => __('hc.list_bar.all_cities')];
    }
    $chips = [];
    foreach ($dropdowns as $group => $d) {
        foreach ($d['chosen'] as $id) {
            isset($d['options'][$id]) && $chips[] = ['group' => $group, 'id' => $id, 'label' => $d['label'], 'text' => $d['options'][$id]];
        }
    }
@endphp
<div>
    <div class="hc-page-head"><div><h1>{{ __('field.meeting.report') }}</h1><p>{{ __('field.meeting.report_intro') }}</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <x-hc.button variant="secondary" icon="arrow" :href="route('meetings.index', ['locale' => $locale])">{{ __('field.meeting.back') }}</x-hc.button>
            <x-hc.button variant="secondary" icon="download" :href="route('meetings.report.export', ['locale' => $locale] + $exportQuery)" data-export="xlsx">{{ __('field.meeting.export') }}</x-hc.button>
        </div></div>

    <x-hc.card style="margin-block-end:16px">
        <div class="hc-list-bar">
            <div class="hc-data-bar">
                @foreach($dropdowns as $group => $d)
                    <div class="hc-filter-add" x-data="{ open: false, q: '' }" @click.outside="open = false" @keydown.escape.stop="open = false" wire:key="dd-{{ $group }}">
                        <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" aria-controls="rep-{{ $group }}" data-open="{{ $group }}">
                            {{ $d['label'] }}: {{ $d['chosen'] === [] ? $d['all'] : (count($d['chosen']) === 1 ? ($d['options'][$d['chosen'][0]] ?? '—') : __('field.meeting.chosen_count', ['count' => count($d['chosen'])])) }} <span aria-hidden="true">▾</span>
                        </button>
                        <div id="rep-{{ $group }}" class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="group" aria-label="{{ $d['label'] }}">
                            @if(count($d['options']) > 8)
                                <input type="search" class="hc-input" x-model="q" placeholder="{{ __('hc.search') }}" aria-label="{{ __('hc.search') }}" style="margin-block-end:6px">
                            @endif
                            @forelse($d['options'] as $id => $text)
                                <label class="hc-city-check" wire:key="{{ $group }}-{{ $id }}" x-show="q === '' || @js(mb_strtolower($text)).includes(q.toLowerCase())">
                                    <input type="checkbox" @checked(in_array($id, $d['chosen'], true)) wire:click="toggle('{{ $group }}', {{ (int) $id }})"> <span>{{ $text }}</span>
                                </label>
                            @empty
                                <p class="muted" style="padding:6px 10px">{{ __('field.meeting.report_none') }}</p>
                            @endforelse
                        </div>
                    </div>
                @endforeach
            </div>
            @if($chips !== [])
                <div class="hc-applied" role="group" aria-label="{{ __('hc.filters') }}">
                    @foreach($chips as $chip)
                        <span class="hc-filter-chip" wire:key="chip-{{ $chip['group'] }}-{{ $chip['id'] }}">
                            <span class="hc-filter-chip-main"><span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['text'] }}</span></span>
                            <button type="button" class="hc-filter-chip-x" wire:click="toggle('{{ $chip['group'] }}', {{ $chip['id'] }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                        </span>
                    @endforeach
                    <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">{{ __('hc.clear') }}</x-hc.button>
                </div>
            @endif
        </div>
    </x-hc.card>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:12px;margin-block-end:16px">
        <x-hc.stat :label="__('field.meeting.stat_meetings')" :value="number_format($totals->meetings)"/>
        <x-hc.stat :label="__('field.meeting.invited')" :value="number_format($totals->invited)"/>
        <x-hc.stat :label="__('field.meeting.attendance')" :value="number_format($totals->attending)"/>
        <x-hc.stat :label="__('field.meeting.absent')" :value="number_format($totals->absent)"/>
    </div>
    @if($drafts > 0)<x-hc.alert type="info" style="margin-block-end:16px">{{ __('field.meeting.drafts_note', ['count' => $drafts]) }}</x-hc.alert>@endif

    <x-hc.card style="margin-block-end:16px"><h2 class="hc-h2">{{ __('field.meeting.per_career') }}</h2>
        @if($perCareer->isEmpty())<p class="muted">{{ __('field.meeting.report_none') }}</p>@else
        <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.career') }}</th><th>{{ __('field.meeting.stat_meetings') }}</th><th>{{ __('field.meeting.attendance') }}</th></tr></thead>
            <tbody>@foreach($perCareer as $r)<tr><td>{{ $r->label }}</td><td><span class="num">{{ $r->meetings }}</span></td><td><span class="num">{{ $r->attending }}</span></td></tr>@endforeach</tbody></table></div>@endif
    </x-hc.card>

    <x-hc.card style="margin-block-end:16px"><h2 class="hc-h2">{{ __('field.meeting.interests') }}</h2><p class="muted">{{ __('field.meeting.interests_hint') }}</p>
        @forelse($interests as $i)
            <details style="margin-block-end:8px"><summary><strong>{{ $i->number }}. {{ $i->label }}</strong> — <span class="num">{{ $i->count }}</span></summary>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.name') }}</th><th>{{ __('field.meeting.speciality') }}</th><th>{{ __('field.meeting.project') }}</th><th>{{ __('staff.tasks.city') }}</th><th>{{ __('field.meeting.date') }}</th></tr></thead>
                    <tbody>@foreach($i->people as $p)<tr><td>{{ $p->name }}</td><td>{{ $p->speciality ?: '—' }}</td><td class="num ltr">{{ $p->project ?? '—' }}</td><td>{{ $p->city }}</td><td class="num ltr"><a href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $p->meeting]) }}">{{ $p->date }}</a></td></tr>@endforeach</tbody></table></div></details>
        @empty<p class="muted">{{ __('field.meeting.report_none') }}</p>@endforelse
    </x-hc.card>

    <x-hc.card><h2 class="hc-h2">{{ __('field.meeting.answers') }}</h2>
        @foreach($questions as $q)
            <details style="margin-block-end:8px"><summary><strong>{{ $q->number }}. {{ $q->label }}</strong></summary>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.option') }}</th><th>{{ __('field.meeting.stat_meetings') }}</th>@if($q->counted)<th>{{ __('field.meeting.persons') }}</th>@endif</tr></thead>
                    <tbody>@foreach($q->options as $o)<tr><td>{{ $o->label }}</td><td><span class="num">{{ $o->meetings }}</span></td>@if($q->counted)<td><span class="num">{{ $o->persons }}</span></td>@endif</tr>@endforeach</tbody></table></div></details>
        @endforeach
    </x-hc.card>
</div>
