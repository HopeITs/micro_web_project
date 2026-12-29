{{--
    X17.2: the families list in the new list look (resources/views/components/list; the contract is at the top of its frame, here without
    ticks). Top to bottom: the sentence of the conditions with the count and the page's buttons; the condition chips and the small search; the
    tabs with the households; the totals and the pages. One row per household; the toggle opens its members under it. The order is chosen
    from the column name; on a phone each row is a card.
--}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $total = $households->total();
    $canExport = $listBar['can_export'];
    // column key => [label, kind of the order words]
    $columns = ['head' => [__('families.head'), 'text'], 'city' => [__('hc.city'), null], 'number' => [__('people.family_number'), 'text'],
        'members' => [__('families.members'), 'number'], 'residents' => [__('families.residents'), 'number'], 'working' => [__('families.working'), 'number'],
        'children' => [__('families.children'), 'number'], 'projects' => [__('people.projects'), null]];
    $paste = "const t = (\$event.clipboardData || window.clipboardData).getData('text'); if (/[\\r\\n]/.test(t)) { \$event.preventDefault(); \$el.setRangeText(t.split(/[\\r\\n]+/).map(s => s.trim()).filter(Boolean).join(', '), \$el.selectionStart, \$el.selectionEnd, 'end'); \$el.dispatchEvent(new Event('input', { bubbles: true })); }";
@endphp
<x-list.frame :total="$total" :picks="false" class="fam-index">
    <x-slot:head>
        <x-list.title :title="$title" :count="trans_choice('families.count', $total, ['count' => number_format($total)])">
            <div class="hc-l-acts" role="group" aria-label="{{ __('lists.actions') }}">
                @if($canAdd)
                    {{-- A new household starts with its beneficiary. --}}
                    <x-hc.button size="sm" icon="plus" :href="route('people.create', ['locale' => $locale])" data-new-person><span>{{ __('families.new') }}</span></x-hc.button>
                @endif
                <div class="hc-l-own hc-l-desk">
                    @if($canExport)
                        <button type="button" class="hc-l-btn" wire:click="exportTable('xlsx')" wire:loading.attr="disabled" wire:target="exportTable" data-export="xlsx"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                    @endif
                    @include('smart-search.analyze-button', ['ds' => 'family_members'])
                </div>
                @php $analyzeUrl = \App\Support\SmartSearch::analyzeUrl(auth()->user(), 'family_members'); @endphp
                @if($canExport || $analyzeUrl !== null)
                    <div class="hc-l-more hc-l-phone" x-on:click.outside="moreOpen = false" x-on:keydown.escape.stop="moreOpen = false; $refs.more.focus()">
                        <button type="button" class="hc-l-btn is-icon" x-ref="more" x-on:click="moreOpen = ! moreOpen" aria-haspopup="menu" :aria-expanded="moreOpen ? 'true' : 'false'" aria-label="{{ __('lists.more_actions') }}" title="{{ __('lists.more_actions') }}" data-open="more"><span aria-hidden="true">⋮</span></button>
                        <div class="hc-l-menu is-more" x-show="moreOpen" x-cloak role="menu" x-on:click="moreOpen = false">
                            @if($canExport)
                                <button type="button" role="menuitem" wire:click="exportTable('xlsx')"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                            @endif
                            @if($analyzeUrl !== null)
                                <a role="menuitem" href="{{ $analyzeUrl }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </x-list.title>

        <x-list.conditions :chips="$chips">
            <x-slot:sort>
                <label class="hc-l-btn hc-l-order hc-l-phone"><span aria-hidden="true">⇅</span><span class="sr-only">{{ __('lists.sort') }}</span>
                    <select wire:change="sortTo($event.target.value)">
                        <option value="">{{ __('lists.sort') }}</option>
                        @foreach($columns as $key => [$label, $kind])
                            @continue($kind === null)
                            <option value="{{ $key }}" @selected($sort === $key && $direction === 'asc' && ($key !== 'head' || $dir !== ''))>{{ $label }}: {{ __('lists.sort_up.'.$kind) }}</option>
                            <option value="-{{ $key }}" @selected($sort === $key && $direction === 'desc' && ($key !== 'head' || $dir !== ''))>{{ $label }}: {{ __('lists.sort_down.'.$kind) }}</option>
                        @endforeach
                    </select>
                </label>
            </x-slot:sort>
            <x-slot:search>
                {{-- Typing searches the list; Enter reads the words as conditions. A column pasted from Excel becomes commas (any of them). --}}
                <form class="hc-l-search" role="search" x-on:submit.prevent="$wire.askSearch()">
                    <x-hc.icon name="search" :size="18"/>
                    <label class="sr-only" for="fam-q">{{ __('lists.search_here') }}</label>
                    <input id="fam-q" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" title="{{ __('families.search_placeholder') }}. {{ __('families.search_hint') }}" maxlength="200" autocomplete="off" x-on:paste="{{ $paste }}" data-ask="search">
                </form>
            </x-slot:search>
        </x-list.conditions>

        @if($askNote !== '')<p class="hc-l-note" role="status" data-ask-note>{{ $askNote }}</p>@endif
    </x-slot:head>

    <x-slot:tabs>
        @foreach($listBar['tabs'] as $tab)
            <button type="button" class="hc-l-tab" wire:key="tab-{{ $tab['key'] }}" wire:click="selectTab('{{ $tab['key'] }}')" aria-pressed="{{ $tab['active'] ? 'true' : 'false' }}" data-tab="{{ $tab['key'] }}">{{ $tab['label'] }} <b>{{ number_format($tab['count']) }}</b></button>
        @endforeach
    </x-slot:tabs>

    <div class="hc-l-scroll" x-ref="scroll" wire:loading.class="is-busy">
    @if($households->isEmpty())
        <div><x-hc.empty :title="__('hc.no_results')" icon="users">{{ __('families.no_results_hint') }}</x-hc.empty></div>
    @else
        {{-- Server-side search, sort and pages: the client-side table tools stay off. --}}
        <table class="hc-table hc-l-table fam-table" data-smart="off">
            <thead><tr>
                <th scope="col" class="fam-c-toggle"><span class="sr-only">{{ __('families.show_members') }}</span></th>
                @foreach($columns as $key => [$label, $kind])
                    <th scope="col" @class(['num' => $kind === 'number']) @if($kind !== null) aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif wire:key="fth-{{ $key }}">
                        @if($kind === null)
                            <span class="fam-th">{{ $label }}</span>
                        @else
                            <div class="hc-l-col" x-data="hcColumnMenu" x-on:keydown.escape.stop="close()" x-on:click.outside="open = false">
                                <button type="button" class="hc-l-col-btn" x-ref="button" x-on:click="toggle()" aria-haspopup="dialog" :aria-expanded="open ? 'true' : 'false'" aria-controls="fam-col-{{ $key }}" data-column="{{ $key }}">
                                    <span class="hc-l-col-name">{{ $label }}</span>
                                    @if($sort === $key)<span class="hc-l-dir" aria-hidden="true">{{ $direction === 'asc' ? '▲' : '▼' }}</span><span class="sr-only">({{ __('hc.sort_'.$direction) }})</span>
                                    @else<x-hc.icon name="chevron" :size="14"/>@endif
                                </button>
                                <div id="fam-col-{{ $key }}" class="hc-l-menu" x-ref="menu" x-show="open" x-cloak x-trap="open" role="dialog" aria-label="{{ __('lists.column_menu', ['field' => $label]) }}">
                                    <div class="hc-l-menu-part" role="group" aria-label="{{ __('lists.sort') }}">
                                        @foreach(['asc' => ['sort_up', $key], 'desc' => ['sort_down', '-'.$key]] as $way => [$words, $value])
                                            @php $on = $sort === $key && $direction === $way; @endphp
                                            <button type="button" wire:click="sortTo('{{ $value }}')" x-on:click="close()" aria-pressed="{{ $on ? 'true' : 'false' }}">{{ __('lists.'.$words.'.'.$kind) }}@if($on)<x-hc.icon name="check" :size="16"/>@endif</button>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        @endif
                    </th>
                @endforeach
            </tr></thead>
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
                <tr class="fam-row">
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
                    <td data-label="{{ $columns['city'][0] }}">{{ $city }}</td>
                    <td data-label="{{ $columns['number'][0] }}" class="fam-c-number">
                        <span class="ltr num" dir="ltr">{{ $h->family_number }}</span>
                        @if($h->shared)<span class="hc-l-state" data-shared><x-hc.icon name="copy" :size="16"/><span>{{ __('families.shared_badge', ['count' => $h->holders]) }}</span></span>@endif
                    </td>
                    <td class="num" data-label="{{ $columns['members'][0] }}">{{ $h->members }}</td>
                    <td class="num" data-label="{{ $columns['residents'][0] }}">{{ $h->residents }}</td>
                    <td class="num" data-label="{{ $columns['working'][0] }}">{{ $h->working }}</td>
                    <td class="num" data-label="{{ $columns['children'][0] }}">{{ $h->children }}</td>
                    <td class="is-state fam-c-projects" data-label="{{ $columns['projects'][0] }}">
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
                    <td colspan="{{ count($columns) + 1 }}">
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
        </table>
    @endif
    </div>

    <x-slot:foot>
        <div class="hc-l-totals" role="group" aria-label="{{ __('lists.totals') }}">
            <p data-figures>{{ __('families.summary', ['members' => number_format($totals['members']), 'children' => number_format($totals['children']), 'age' => \App\Services\People\FamilyService::CHILD_AGE]) }}</p>
        </div>
        <div class="hc-pagination">
            <span aria-live="polite">{{ __('families.results', ['count' => number_format($total)]) }}@if($households->lastPage() > 1) · {{ __('hc.page', ['page' => $households->currentPage(), 'pages' => $households->lastPage()]) }}@endif</span>
            @if($total > \App\Services\People\FamilyService::PER_PAGE[0])
                <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                    <select class="hc-select" wire:model.live="perPage">@foreach(\App\Services\People\FamilyService::PER_PAGE as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select>
                </label>
            @endif
            @if($households->lastPage() > 1)
                <nav aria-label="pagination">
                    <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$households->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                    <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $households->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
                </nav>
            @endif
        </div>
        <p class="hc-l-note">{{ __('families.intro') }}</p>
    </x-slot:foot>

    <x-slot:windows>
        {{-- The conditions, closed until asked for: the search on a phone, the cities, the sizes and the extras. --}}
        <div class="hc-drawer-root" x-show="panelOpen" x-cloak x-on:keydown.escape.window="panelOpen = false" data-conditions-panel>
            <div class="hc-overlay" x-on:click="panelOpen = false" aria-hidden="true"></div>
            <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('lists.conditions') }}" x-trap.noscroll="panelOpen">
                <header>
                    <h2>{{ __('lists.conditions') }}</h2>
                    <button type="button" class="hc-icon-btn" x-on:click="panelOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
                </header>
                <div class="hc-drawer-body">
                    <div class="hc-l-panel">
                        <form class="hc-l-search hc-l-phone" role="search" x-on:submit.prevent="$wire.askSearch(); panelOpen = false">
                            <x-hc.icon name="search" :size="18"/>
                            <label class="sr-only" for="fam-q-panel">{{ __('lists.search_here') }}</label>
                            <input id="fam-q-panel" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" maxlength="200" autocomplete="off">
                        </form>
                        @if(count($listBar['cities']) > 1)
                            <fieldset class="hc-l-cities" data-cities>
                                <legend>{{ __('hc.cities') }}</legend>
                                @foreach($listBar['cities'] as $id => $label)
                                    <label class="hc-city-check" wire:key="city-{{ $id }}">
                                        <input type="checkbox" @checked(in_array((string) $id, $listBar['chosen_cities'], true)) wire:click="toggleCity({{ (int) $id }})"> <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                        <x-hc.plain-filters :filters="$this->plainFilterSections()"/>
                    </div>
                </div>
                <footer>
                    <x-hc.button x-on:click="panelOpen = false">{{ __('hc.list_bar.show_results', ['count' => number_format($total)]) }}</x-hc.button>
                    @if($chips !== [])
                        <x-hc.button variant="ghost" wire:click="clearFilters">{{ __('lists.clear_all') }}</x-hc.button>
                    @endif
                </footer>
            </section>
        </div>
    </x-slot:windows>
</x-list.frame>
