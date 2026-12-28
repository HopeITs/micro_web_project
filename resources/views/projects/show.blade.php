{{--
    The project page (design approved by the owner, 17 Dec 2026): who and what (header, with the one status chip) · the path as one
    horizontal bar · the next step · what needs attention · the work: the steps of the path beside the overview and the state, both
    always open · section cards (a card with an arrow opens another page, one without opens its panel under the strip: attachments,
    website story, papers). Every fact appears once; the data and every permission come from App\Support\ProjectWorkspace.
--}}
@php($number = \App\Services\ProjectNumberAllocator::display($project->city->code, (int) $project->project_number))
<x-layouts.hc :title="$number">
    <div class="hc-pj" x-data="projectTabs(@js($page['tabs']))">
        <x-hc.back :to="route('projects.index', ['locale' => app()->getLocale()])" :label="__('hc.back')"/>

        @include('projects.partials.header')

        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif

        <div class="hc-pj-work">
            @if($page['status'])
                <div class="hc-pj-stagebar">
                    <x-hc.stage-bar :current="$page['status']['path']['current']" :mode="$page['status']['path']['mode']" :tone="$page['status']['path']['tone']" :dates="$page['status']['dates']"/>
                </div>
            @endif
            @if($page['tracks'])<livewire:project-next-step :project-id="$project->id" /><livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />@endif
            @include('projects.partials.attention')

            <div class="hc-pj-core">
                @if($page['tracks'])
                <div class="hc-pj-stack" id="progress">
                    {{-- X7: drawer. What this stage still needs (clearance paper, donor, loan…) completes in a side drawer and refreshes itself. --}}
                    <livewire:project-needs :project-id="$project->id" />
                    <livewire:project-follow-path :project-id="$project->id" />
                </div>
                @endif
                <div class="hc-pj-stack" id="overview">
                    @include('projects.partials.overview')
                    @if($page['tracks'])<livewire:project-lifecycle :project-id="$project->id" />@endif
                </div>
            </div>

            @include('projects.partials.modules')

            <div class="hc-pj-body">
                {{-- The panel component decides itself what the account may see; it renders nothing without attachment grants. --}}
                <div class="hc-pj-panel" @if($page['files']) role="region" id="pj-panel-attachments" data-tab-panel="attachments" aria-labelledby="pj-tab-attachments" x-show="tab === 'attachments'" x-cloak @else hidden @endif>
                    <livewire:attachments-panel owner="project" :owner-id="$project->id" :counted="false" />
                </div>
                @if(in_array('story', $page['tabs'], true))
                <div class="hc-pj-panel" role="region" id="pj-panel-story" data-tab-panel="story" aria-labelledby="pj-tab-story" x-show="tab === 'story'" x-cloak>
                    <livewire:website-story-panel :project-id="$project->id" />
                </div>
                @endif
                @if($page['papers'] !== [])
                <div class="hc-pj-panel" role="region" id="pj-panel-papers" data-tab-panel="papers" aria-labelledby="pj-tab-papers" x-show="tab === 'papers'" x-cloak>
                    @include('projects.partials.papers')
                </div>
                @endif
            </div>
        </div>
    </div>
</x-layouts.hc>
