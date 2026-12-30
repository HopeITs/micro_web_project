<div>
@if($home === null)
    <section class="hc-card fm-section" id="family"><h2>{{ __('people.family') }}</h2><p class="muted">{{ __('families.not_in_family') }}</p></section>
@else
    @php
        $locale = app()->getLocale();
        $members = $home['members'];
        $headName = $home['head_name'];
        $number = $home['family']->family_number;
        $familyUrl = route('families.show', ['locale' => $locale, 'family' => $home['family']->id]).'#h-'.$home['head_id'];
        $totals = $home['totals'];
        // On a person's page the reminders about stored figures stay on the family page.
        $gaps = collect($home['flags'])->reject(fn ($f) => $f['tone'] === 'info')->values();
    @endphp
    <section class="hc-card fm-section fam-home" id="{{ $compact ? 'family' : 'h-'.$home['head_id'] }}">
        <header class="fam-home-head">
            <div>
                <h2>{{ $headName === null ? __('families.no_head_title') : __('families.family_of', ['name' => $headName]) }}</h2>
                {{-- On the family page the number is the page's heading and the size is in the totals. --}}
                @if($compact)<p class="muted">{{ __('people.family_number') }}: <span class="ltr num">{{ $number }}</span> · {{ trans_choice('families.member_count', $totals['members'], ['count' => $totals['members']]) }}</p>@endif
            </div>
            <div class="fam-actions">
                @if($compact)<x-hc.button size="sm" variant="ghost" icon="users" :href="$familyUrl">{{ __('families.open') }}</x-hc.button>@endif
                @if($editable && $home['head_person'] !== null)<x-hc.button size="sm" variant="secondary" icon="plus" wire:click="openAdd">{{ __('people.add_member') }}</x-hc.button>@endif
            </div>
        </header>

        @if($notice)<div wire:key="notice"><x-hc.alert type="success">{{ $notice }}</x-hc.alert></div>@endif
        @error('member')<div><x-hc.alert type="danger">{{ $message }}</x-hc.alert></div>@enderror

        @if(! $compact)
        <dl class="fm-figures fam-figures">
            <div><dt>{{ __('families.members') }}</dt><dd class="num" data-total="members">{{ $totals['members'] }}</dd></div>
            <div><dt>{{ __('families.residents') }}</dt><dd class="num" data-total="residents">{{ $totals['residents'] }}</dd></div>
            <div><dt>{{ __('families.working') }}</dt><dd class="num" data-total="working">{{ $totals['working'] }}</dd></div>
            <div><dt>{{ __('families.children_under', ['age' => \App\Services\People\FamilyService::CHILD_AGE]) }}</dt><dd class="num" data-total="children">{{ $totals['children'] }}</dd></div>
            <div><dt>{{ __('families.income') }}</dt><dd data-total="income" class="ltr num">{{ $totals['income'] === null ? '—' : number_format($totals['income']) }}</dd></div>
            <div><dt>{{ __('people.projects') }}</dt><dd class="num" data-total="projects">{{ $totals['projects'] }}</dd></div>
        </dl>
        @endif

        @if($compact && $gaps->isNotEmpty())
            <p><a class="hc-pf-link fam-attention-link" href="{{ $familyUrl }}"><x-hc.icon name="warning" :size="16"/>{{ __('families.attention_count', ['count' => $gaps->count()]) }}</a></p>
        @elseif(! $compact && $home['flags'] !== [])
            <x-form.fold class="fam-attention" :title="__('families.attention')" :note="(string) count($home['flags'])" :open="true">
                <ul class="fm-lines">
                @foreach($home['flags'] as $flag)
                    <li class="is-{{ $flag['tone'] }}" wire:key="flag-{{ $flag['key'] }}" data-flag="{{ $flag['key'] }}">
                        <span class="fam-flag">
                            <span>@if($flag['tone'] === 'danger')<x-hc.icon name="warning" :size="16"/>@endif{{ __('families.flags.'.$flag['key']) }}</span>
                            @if(str_starts_with($flag['key'], 'counts'))
                                <small>{{ __('families.counts_detail', [
                                    'stored_all' => $flag['stored']['family_size'] ?? '—', 'stored_home' => $flag['stored']['household_size'] ?? '—',
                                    'all' => $flag['computed']['family_size'], 'home' => $flag['computed']['household_size']]) }}</small>
                            @endif
                        </span>
                        <span class="fm-line-acts">
                            @if(str_starts_with($flag['key'], 'counts') && $editable)<x-hc.button size="sm" variant="secondary" icon="sync" wire:click="recount" wire:loading.attr="disabled">{{ __('families.recount') }}</x-hc.button>@endif
                            @foreach($flag['members'] as $m)
                                @if($editable)
                                    <button type="button" class="hc-pf-link" wire:click="startEdit({{ $m->id }})">{{ $m->name }}</button>
                                @else
                                    <a class="hc-pf-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $m->person_id]) }}">{{ $m->name }}</a>
                                @endif
                            @endforeach
                        </span>
                    </li>
                @endforeach
                </ul>
            </x-form.fold>
        @endif

        @php($tabs = $compact ? ['members'] : ['members', 'work', 'health', 'assets', 'aid', 'projects'])
        <div @if(! $compact) x-data="hcTabs('hc.family.tab', @js($tabs), 'members')" @endif>
            @if(! $compact)
            <div class="hc-tabs" role="tablist" aria-label="{{ __('families.family') }}" @keydown="keys($event)">
                @foreach($tabs as $tab)
                    @php($amount = match ($tab) { 'members' => $totals['members'], 'projects' => $totals['projects'], default => collect($records[$tab])->sum(fn ($rows) => $rows->count()) })
                    <button type="button" role="tab" id="tab-{{ $home['head_id'] }}-{{ $tab }}" data-tab="{{ $tab }}" aria-controls="panel-{{ $home['head_id'] }}-{{ $tab }}"
                            :aria-selected="tab === '{{ $tab }}'" aria-selected="{{ $tab === 'members' ? 'true' : 'false' }}" :tabindex="tab === '{{ $tab }}' ? 0 : -1" @click="select('{{ $tab }}')">{{ __('families.tabs.'.$tab) }} <span>{{ $amount }}</span></button>
                @endforeach
            </div>
            @endif

            <div @if(! $compact) role="tabpanel" id="panel-{{ $home['head_id'] }}-members" aria-labelledby="tab-{{ $home['head_id'] }}-members" x-show="tab === 'members'" @endif>
                @if($members->isEmpty())
                    <p class="muted">{{ __('people.no_family') }}</p>
                @else
                <table @class(['fam-people', 'is-compact' => $compact]) data-smart="off">
                    <thead><tr>
                        <th>{{ __('people.name') }}</th><th>{{ __('people.fields.sex') }}</th><th>{{ __('families.age') }}</th><th>{{ __('people.fields.person_state_id') }}</th>
                        @if(! $compact)<th>{{ __('people.fields.marital_status_id') }}</th><th>{{ __('families.education') }}</th><th>{{ __('families.work') }}</th>@endif
                        @if($editable)<th><span class="sr-only">{{ __('people.edit') }}</span></th>@endif
                    </tr></thead>
                    <tbody>
                    @foreach($members as $m)
                    <tr wire:key="m-{{ $m->id }}" @class(['fam-member', 'is-head' => $m->is_head, 'is-self' => $m->person_id === $personId])>
                        <td class="fam-c-name">
                            @if($m->person_id === $personId)<strong>{{ $m->name }}</strong>
                            @else<a class="fam-name" href="{{ route('people.show', ['locale' => $locale, 'person' => $m->person_id]) }}">{{ $m->name }}</a>@endif
                            <span class="fam-sub">
                                {{ $m->is_head ? __('families.head') : ($m->relation ?? __('families.no_relation')) }}@if($compact && $m->person_id === $personId) · {{ __('families.this_person') }}@endif
                                @if(! $compact)@if($m->national_number) · <span class="ltr num">{{ $m->national_number }}</span>@elseif(! $m->has_national) · {{ __('families.no_national') }}@endif @endif
                            </span>
                        </td>
                        <td @class(['is-empty' => ! $m->sex])>{{ $m->sex ? __('people.'.$m->sex) : '—' }}</td>
                        <td @class(['is-empty' => $m->age === null])>{{ $m->age === null ? '—' : $m->age }}@if($m->birth_year) <span class="muted num">({{ $m->birth_year }})</span>@endif</td>
                        <td @class(['is-empty' => ! $m->state])>{{ $m->state ?? '—' }}</td>
                        @if(! $compact)
                        @php($education = collect([$m->education_level, $m->education_degree, $m->education_specialty])->filter()->unique()->implode(' · '))
                        <td @class(['is-empty' => ! $m->marital])>{{ $m->marital ?? '—' }}</td>
                        <td @class(['is-empty' => $education === ''])>{{ $education ?: '—' }}</td>
                        <td @class(['is-empty' => ! $m->working && $m->has_work === null && $m->income === null])>
                            @if($m->working){{ $m->work_text !== '' ? $m->work_text : __('families.works') }}@elseif($m->has_work === false){{ __('families.not_working') }}@else—@endif
                            @if($m->income !== null)<span class="fam-income">{{ __('families.income_short') }} <span class="ltr num">{{ number_format($m->income) }}</span></span>@endif
                        </td>
                        @endif
                        @if($editable)
                        {{-- One action on a row; removing from the family is inside the edit. --}}
                        <td class="fam-c-act"><button type="button" class="hc-pf-link" wire:click="startEdit({{ $m->id }})" aria-label="{{ __('people.edit') }}: {{ $m->name }}">{{ __('people.edit') }}</button></td>
                        @endif
                    </tr>
                    @endforeach
                    </tbody>
                </table>
                @endif
            </div>

            @if(! $compact)
                @foreach(['work', 'health', 'assets', 'aid'] as $tab)
                    <div role="tabpanel" id="panel-{{ $home['head_id'] }}-{{ $tab }}" aria-labelledby="tab-{{ $home['head_id'] }}-{{ $tab }}" x-show="tab === '{{ $tab }}'" x-cloak>
                        @include('people._records', ['tab' => $tab, 'tables' => $records[$tab], 'members' => $members])
                    </div>
                @endforeach
                <div role="tabpanel" id="panel-{{ $home['head_id'] }}-projects" aria-labelledby="tab-{{ $home['head_id'] }}-projects" x-show="tab === 'projects'" x-cloak>
                    @if($home['projects']->isEmpty())
                        <p class="muted">{{ __('families.no_projects_family') }}</p>
                    @else
                    <div class="hc-table-wrap"><table class="hc-table stack fm-table fam-projects" data-smart="off">
                        <thead><tr><th>{{ __('hc.number') }}</th><th>{{ __('hc.project') }}</th><th>{{ __('families.applicant') }}</th><th>{{ __('families.state') }}</th><th>{{ __('hc.request_date') }}</th></tr></thead>
                        <tbody>
                        @foreach($home['projects'] as $pr)
                            @php($who = $members->firstWhere('person_id', $pr->person_id))
                            <tr wire:key="pr-{{ $pr->id }}-{{ $pr->person_id }}">
                                <td data-label="{{ __('hc.number') }}"><a class="row-link" href="{{ route('projects.show', ['locale' => $locale, 'project' => $pr->id]) }}"><x-hc.project-number :code="$pr->code" :number="$pr->project_number"/></a></td>
                                <td data-label="{{ __('hc.project') }}">{{ $pr->name ?: __('hc.not_set') }}</td>
                                <td data-label="{{ __('families.applicant') }}">{{ $who?->name }} <span class="muted">{{ $pr->role }}</span></td>
                                <td data-label="{{ __('families.state') }}">@if($pr->state)<x-list.row-state :cell="['state_en' => $pr->state_en, 'text' => $pr->state, 'tone' => null]"/><x-hc.mini-path :state="$pr->state_en"/>@else{{ __('hc.stage_'.$pr->application_stage) }}@endif</td>
                                <td data-label="{{ __('hc.request_date') }}" class="num">{{ $pr->request_date ? substr($pr->request_date, 0, 10) : '—' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                    @endif
                </div>
            @endif
        </div>
    </section>

    @if($open)
        @include('people._member-drawer')
    @endif
@endif
</div>
