{{--
    The project file (X17.5; picture approved by the owner, 29 Dec 2026): whose file it is and its state · the next step with the one red
    button, over the three phases · tabs: overview (loan, steps, activities, needs beside what is missing, the details and the other
    sections) · state and its history · attachments · papers · website story. Every fact appears once; the data and every permission come
    from App\Support\ProjectWorkspace. Old addresses (#progress, #follow-path, #lifecycle, #installments, #papers…) open their tab.
--}}
@php
    $number = \App\Services\ProjectNumberAllocator::display($project->city->code, (int) $project->project_number);
    $hasMain = $page['tracks'] || $page['lent'];
@endphp
<x-layouts.hc :title="$number">
    <div class="hc-pf" x-data="projectTabs(@js($page['tabs']))" @open-step.window="tab = 'overview'" x-on:show-phase.window="go('#progress')">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.index', ['locale' => app()->getLocale()])" :label="__('hc.back')"/></x-project.step>

        @include('projects.partials.header')

        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif

        @if($page['tracks'])
            <livewire:project-next-step :project-id="$project->id" />
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        @endif

        @if(count($page['tabs']) > 1)
        <div class="hc-pf-tabs" role="tablist" aria-label="{{ __('project_page.tabs.label') }}" @keydown="key($event)">
            @foreach($page['tabs'] as $key)
            <button type="button" role="tab" id="pj-tab-{{ $key }}" data-tab="{{ $key }}" aria-controls="pj-panel-{{ $key }}" aria-selected="{{ $key === 'overview' ? 'true' : 'false' }}"
                :aria-selected="tab === '{{ $key }}'" tabindex="{{ $key === 'overview' ? 0 : -1 }}" :tabindex="tab === '{{ $key }}' ? 0 : -1" @click="open('{{ $key }}')">
                {{ __(($key === 'state' ? 'project_file' : 'project_page').'.tabs.'.$key) }}@if($key === 'attachments') <span class="num" x-data="{ total: {{ $page['files']['visible'] }} }" @attachments-changed.window="total = $event.detail.visible" x-text="total">{{ $page['files']['visible'] }}</span>@endif
            </button>
            @endforeach
        </div>
        @endif

        <div class="hc-pf-panels">
            <div class="hc-pf-panel" @if(count($page['tabs']) > 1) role="tabpanel" aria-labelledby="pj-tab-overview" @endif id="pj-panel-overview" data-tab-panel="overview" x-show="tab === 'overview'">
                <div id="overview" @class(['hc-pf-cols', 'is-single' => ! $hasMain])>
                    @if($hasMain)
                    <div class="hc-pf-stack">
                        @if($page['lent'])@include('projects.partials.loan-amounts')@endif
                        @if($page['tracks'])
                        <div class="hc-pf-stack" id="progress">
                            <livewire:project-follow-path :project-id="$project->id" />
                            {{-- X7: drawer. What this stage still needs (clearance paper, donor, loan…) completes in a side drawer and refreshes itself. --}}
                            <livewire:project-needs :project-id="$project->id" />
                        </div>
                        @endif
                    </div>
                    @endif
                    <div class="hc-pf-stack">
                        @include('projects.partials.attention')
                        @include('projects.partials.overview')
                        @include('projects.partials.modules')
                        <livewire:project-elsewhere :project-id="$project->id"/>
                    </div>
                </div>
            </div>

            @if(in_array('state', $page['tabs'], true))
            <div class="hc-pf-panel hc-pf-stack" role="tabpanel" id="pj-panel-state" data-tab-panel="state" aria-labelledby="pj-tab-state" x-show="tab === 'state'" x-cloak>
                @if($page['status'])
                <div class="hc-pj-stagebar">
                    <x-hc.stage-bar :current="$page['status']['path']['current']" :mode="$page['status']['path']['mode']" :tone="$page['status']['path']['tone']" :dates="$page['status']['dates']"/>
                </div>
                @endif
                @if($page['tracks'])<livewire:project-lifecycle :project-id="$project->id" />@endif
            </div>
            @endif

            {{-- The panel component decides itself what the account may see; it renders nothing without attachment grants. --}}
            <div class="hc-pf-panel" @if($page['files']) role="tabpanel" id="pj-panel-attachments" data-tab-panel="attachments" aria-labelledby="pj-tab-attachments" x-show="tab === 'attachments'" x-cloak @else hidden @endif>
                <livewire:attachments-panel owner="project" :owner-id="$project->id" :counted="false" />
            </div>
            @if($page['papers'] !== [])
            <div class="hc-pf-panel" role="tabpanel" id="pj-panel-papers" data-tab-panel="papers" aria-labelledby="pj-tab-papers" x-show="tab === 'papers'" x-cloak>
                <div id="papers">@include('projects.partials.papers')</div>
            </div>
            @endif
            @if(in_array('story', $page['tabs'], true))
            <div class="hc-pf-panel" role="tabpanel" id="pj-panel-story" data-tab-panel="story" aria-labelledby="pj-tab-story" x-show="tab === 'story'" x-cloak>
                <div id="story"><livewire:website-story-panel :project-id="$project->id" /></div>
            </div>
            @endif
        </div>
    </div>
</x-layouts.hc>
