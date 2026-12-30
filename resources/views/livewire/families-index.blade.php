{{--
    X17.2: the families list in the new list look (<x-list.plain>). One row per household; the toggle opens its members under it. On a phone
    each row is a card.
--}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $columns = ['head' => ['label' => __('families.head'), 'kind' => 'text'], 'city' => ['label' => __('hc.city')], 'number' => ['label' => __('people.family_number'), 'kind' => 'text'],
        'members' => ['label' => __('families.members'), 'kind' => 'number'], 'residents' => ['label' => __('families.residents'), 'kind' => 'number'], 'working' => ['label' => __('families.working'), 'kind' => 'number'],
        'children' => ['label' => __('families.children'), 'kind' => 'number'], 'projects' => ['label' => __('people.projects')]];
    $analyzeUrl = \App\Support\SmartSearch::analyzeUrl(auth()->user(), 'family_members');
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('families.all_title')" :noun="__('families.title')" :count="trans_choice('families.count', $households->total(), ['count' => number_format($households->total())])"
    :rows="$households" :columns="$columns" :sort="$sort" :dir="$direction" :hint="__('families.search_placeholder').'. '.__('families.search_hint')" :per-page="\App\Services\People\FamilyService::PER_PAGE"
    table="fam-table" class="fam-index" empty-icon="users" :empty-text="__('families.no_results_hint')">
    <x-slot:actions>
        @if($canAdd)
            {{-- A new household starts with its beneficiary. --}}
            <x-hc.button size="sm" icon="plus" :href="route('people.create', ['locale' => $locale])" data-new-person><span>{{ __('families.new') }}</span></x-hc.button>
        @endif
    </x-slot:actions>
    <x-slot:own>@include('smart-search.analyze-button', ['ds' => 'family_members'])</x-slot:own>
    <x-slot:menu>@if($analyzeUrl !== null)<a role="menuitem" href="{{ $analyzeUrl }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>@endif</x-slot:menu>
    <x-slot:lead><th scope="col" class="fam-c-toggle"><span class="sr-only">{{ __('families.show_members') }}</span></th></x-slot:lead>

            @foreach($households as $h)
            @php
                $url = route('families.show', ['locale' => $locale, 'family' => $h->family_id]).'#h-'.$h->head_id;
                $city = $en ? $h->city->name_en : $h->city->name_ar;
                $name = $h->head_name ?? __('families.no_head');
                $notes = array_values(array_filter([
                    $h->heads === 0 ? ['text' => __('families.no_head_short'), 'late' => true] : null,
                    $h->incomplete > 0 ? ['text' => __('families.incomplete', ['count' => $h->incomplete]), 'late' => false] : null,
                    $h->counts_differ ? ['text' => __('families.counts_differ'), 'late' => false] : null,
                ]));
                $matched = $h->matched->isEmpty() ? '' : __('families.matched').' '.$h->matched->take(3)->pluck('name')->implode($en ? ', ' : '، ');
                $state = $h->latest?->state ? ['text' => $h->latest->state, 'state_en' => $h->latest->state_en, 'tone' => \App\Support\ProjectStatus::tone($h->latest->state_en), 'icon' => \App\Support\ProjectStatus::icon($h->latest->state_en)] : null;
                $rowId = $h->family_id.'-'.$h->head_id;
            @endphp
            <tbody class="fam-group" wire:key="hh-{{ $rowId }}" x-data="{ open: false }" :class="{ 'is-open': open }">
                <tr class="fam-row" data-row="{{ $rowId }}" :class="{ 'is-picked': isOn('{{ $rowId }}') }">
                    @if($picks)<x-list.tick :id="$rowId" :name="$name"/>@endif
                    <td class="fam-c-toggle">
                        <button type="button" class="hc-icon-btn" x-on:click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-controls="fm-{{ $rowId }}" aria-label="{{ __('families.show_members') }}: {{ $h->head_name ?? $h->family_number }}"><x-hc.icon name="chevron" class="fam-chev"/></button>
                    </td>
                    {{-- Two lines: the name, then what matched the search, else the notes and the mobile. --}}
                    <td class="is-title fam-c-head">
                        <a class="row-link" href="{{ $url }}" title="{{ $name }}"><span>{{ $name }}</span></a>
                        @if($matched !== '' || $notes !== [] || $h->mobile)
                            {{-- One line: the whole of it is in the tooltip, and the notes are listed again under the row when it is opened. --}}
                            <span class="fam-line" title="{{ implode(' · ', array_filter([$matched, ...array_column($notes, 'text')])) }}">
                                @if($matched !== '')<span class="fam-match">{{ $matched }}</span>@endif
                                @if($h->mobile)<a class="ltr fam-tel" dir="ltr" href="tel:{{ preg_replace('/[^\d+]/', '', $h->mobile) }}">{{ $h->mobile }}</a>@endif
                                @if($notes !== [])
                                    <span @class(['fam-note', 'is-late' => $h->heads === 0]) data-note><x-hc.icon name="warning" :size="16"/>{{ implode(' · ', array_column($notes, 'text')) }}</span>
                                @endif
                            </span>
                        @endif
                        <x-list.phone-card :words="[$h->family_number, $city]" :href="$url"/>
                    </td>
                    <td data-label="{{ $columns['city']['label'] }}">{{ $city }}</td>
                    <td data-label="{{ $columns['number']['label'] }}" class="fam-c-number">
                        <span class="ltr num" dir="ltr">{{ $h->family_number }}</span>
                        @if($h->shared)<span class="hc-l-state" data-shared><x-hc.icon name="copy" :size="16"/><span>{{ __('families.shared_badge', ['count' => $h->holders]) }}</span></span>@endif
                    </td>
                    <td class="num" data-label="{{ $columns['members']['label'] }}">{{ $h->members }}</td>
                    <td class="num" data-label="{{ $columns['residents']['label'] }}">{{ $h->residents }}</td>
                    <td class="num" data-label="{{ $columns['working']['label'] }}">{{ $h->working }}</td>
                    <td class="num" data-label="{{ $columns['children']['label'] }}">{{ $h->children }}</td>
                    <td class="is-state fam-c-projects" data-label="{{ $columns['projects']['label'] }}">
                        @if($h->latest)
                            <span class="fam-project">
                                <x-hc.project-number :code="$h->latest->code" :number="$h->latest->project_number"/>
                                @if($h->projects > 1)<span class="hc-l-unit num" title="{{ __('families.projects_total', ['count' => $h->projects]) }}">+{{ $h->projects - 1 }}</span>@endif
                            </span>
                            @if($state)<x-list.row-state :cell="$state"/>@endif
                        @else
                            <span class="hc-l-none">{{ __('families.no_projects') }}</span>
                        @endif
                    </td>
                </tr>
                <tr class="fam-detail" id="fm-{{ $rowId }}" x-show="open" x-cloak>
                    <td colspan="{{ count($columns) + 1 + ($picks ? 1 : 0) }}">
                        {{-- What a phone card leaves out: the counts, the mobile and the path of the latest project. --}}
                        <p class="fam-facts-line">
                            @foreach($notes as $note)<span @class(['hc-l-state', 'is-late' => $note['late']])><x-hc.icon name="warning" :size="16"/><span>{{ $note['text'] }}</span></span>@endforeach
                            <span class="hc-l-phone">{{ __('families.members') }}: <b class="num">{{ $h->members }}</b></span>
                            <span class="hc-l-phone">{{ __('families.residents') }}: <b class="num">{{ $h->residents }}</b></span>
                            <span class="hc-l-phone">{{ __('families.working') }}: <b class="num">{{ $h->working }}</b></span>
                            <span class="hc-l-phone">{{ __('families.children') }}: <b class="num">{{ $h->children }}</b></span>
                            @if($h->shared)<span class="hc-l-phone">{{ __('families.shared_badge', ['count' => $h->holders]) }}</span>@endif
                            @if($h->mobile)<a class="hc-l-phone ltr fam-tel" dir="ltr" href="tel:{{ preg_replace('/[^\d+]/', '', $h->mobile) }}">{{ $h->mobile }}</a>@endif
                            @if($h->latest?->state)<span class="fam-path">{{ __('people.projects') }}: <x-hc.project-number :code="$h->latest->code" :number="$h->latest->project_number"/> {{ $h->latest->state }} <x-hc.mini-path :state="$h->latest->state_en"/></span>@endif
                        </p>
                        <ul class="fam-mini">
                            @foreach($h->people as $m)
                                <li @class(['is-head' => $m->is_head, 'is-match' => $h->matched->contains('person_id', $m->person_id)])>
                                    <a href="{{ route('people.show', ['locale' => $locale, 'person' => $m->person_id]) }}">{{ $m->name }}</a>
                                    @if($m->is_head)<x-hc.badge tone="brand">{{ __('families.head') }}</x-hc.badge>@else<span class="fam-role">{{ $m->relation ?? __('families.no_relation') }}</span>@endif
                                    <span class="muted">{{ collect([$m->age === null ? null : __('families.age_years', ['age' => $m->age]), $m->state, $m->working ? __('families.works') : null])->filter()->implode(' · ') }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <x-hc.button size="sm" variant="secondary" icon="users" :href="$url">{{ __('families.open') }}</x-hc.button>
                    </td>
                </tr>
            </tbody>
            @endforeach

    <x-slot:totals><p data-figures>{{ __('families.summary', ['members' => number_format($totals['members']), 'children' => number_format($totals['children']), 'age' => \App\Services\People\FamilyService::CHILD_AGE]) }}</p></x-slot:totals>
    <x-slot:foot><p class="hc-l-note">{{ __('families.intro') }}</p></x-slot:foot>
</x-list.plain>
