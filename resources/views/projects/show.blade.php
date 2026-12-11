{{--
    The project page (X7 T1, docs/planning/x7-guided-work): the path is the spine of the page. Who and what (header) · the path beside
    the work of the current stage: its name and state, the next step with its one action, what needs attention, the sections that
    belong to this stage (the others one line below) · tabs for the content itself. Every fact appears once; the data and every
    permission come from App\Support\ProjectWorkspace.
--}}
@php($number = \App\Services\ProjectNumberAllocator::display($project->city->code, (int) $project->project_number))
<x-layouts.hc :title="$number">
    <div class="hc-pj" x-data="projectTabs(@js($page['tabs']))">
        <x-hc.back :to="route('projects.index', ['locale' => app()->getLocale()])" :label="__('hc.back')"/>

        @include('projects.partials.header')

        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif

        <div @class(['hc-pj-file', 'has-path' => $page['status']])>
        @if($page['status'])
            <aside class="hc-pj-path" aria-label="{{ __('hc.path_title') }}">
                <x-hc.stage-bar :current="$page['status']['path']['current']" :mode="$page['status']['path']['mode']" :tone="$page['status']['path']['tone']" :dates="$page['status']['dates']"/>
            </aside>
        @endif
        <div class="hc-pj-work">
            @if($page['status'])
            <div class="hc-pj-stage-head">
                <h2>{{ $page['status']['path']['current'] ? __('hc.path_'.$page['status']['path']['current']) : __('project_page.current_state') }}</h2>
                <x-hc.badge :tone="$page['status']['tone']" :icon="$page['status']['icon']" class="hc-pj-status" data-project-status title="{{ __('hc.state') }}">{{ $page['status']['label'] }}</x-hc.badge>
            </div>
            @endif
            @if($page['tracks'])<livewire:project-next-step :project-id="$project->id" />@endif

            {{-- X7: drawer. The list completes three small items in a side drawer; it refreshes itself after a save. --}}
            @if($page['tracks'])<livewire:project-needs :project-id="$project->id" />@endif
            @include('projects.partials.attention')
            @include('projects.partials.modules')

        <div class="hc-pj-body">
            <div class="hc-pj-tabs" role="tablist" aria-label="{{ __('project_page.tabs.label') }}" @keydown="key($event)">
                @foreach($page['tabs'] as $tab)
                    <button type="button" role="tab" class="hc-pj-tab" id="pj-tab-{{ $tab }}" data-tab="{{ $tab }}" aria-controls="pj-panel-{{ $tab }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? 0 : -1 }}"
                        :aria-selected="tab === '{{ $tab }}'" :tabindex="tab === '{{ $tab }}' ? 0 : -1" @click="open('{{ $tab }}')">
                        {{ __('project_page.tabs.'.$tab) }}
                        @if($tab === 'attachments')
                            <span class="hc-pj-count num" x-data="{ total: {{ $page['files']['visible'] }} }" @attachments-changed.window="total = $event.detail.visible" x-text="total">{{ $page['files']['visible'] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>

            <div class="hc-pj-panel" role="tabpanel" id="pj-panel-overview" data-tab-panel="overview" aria-labelledby="pj-tab-overview" x-show="tab === 'overview'">
                @include('projects.partials.overview')
            </div>
            @if($page['tracks'])
            <div class="hc-pj-panel" role="tabpanel" id="pj-panel-progress" data-tab-panel="progress" aria-labelledby="pj-tab-progress" x-show="tab === 'progress'" x-cloak>
                <div class="hc-pj-columns">
                    <livewire:project-lifecycle :project-id="$project->id" />
                    <livewire:project-tasks :project-id="$project->id" />
                </div>
            </div>
            @endif
            {{-- The panel component decides itself what the account may see; it renders nothing without attachment grants. --}}
            <div class="hc-pj-panel" @if($page['files']) role="tabpanel" id="pj-panel-attachments" data-tab-panel="attachments" aria-labelledby="pj-tab-attachments" x-show="tab === 'attachments'" x-cloak @else hidden @endif>
                <livewire:attachments-panel owner="project" :owner-id="$project->id" :counted="false" />
            </div>
            @if(in_array('story', $page['tabs'], true))
            <div class="hc-pj-panel" role="tabpanel" id="pj-panel-story" data-tab-panel="story" aria-labelledby="pj-tab-story" x-show="tab === 'story'" x-cloak>
                <livewire:website-story-panel :project-id="$project->id" />
            </div>
            @endif
            @if($page['papers'] !== [])
            <div class="hc-pj-panel" role="tabpanel" id="pj-panel-papers" data-tab-panel="papers" aria-labelledby="pj-tab-papers" x-show="tab === 'papers'" x-cloak>
                @include('projects.partials.papers')
            </div>
            @endif
        </div>
        </div>
        </div>
    </div>
</x-layouts.hc>
