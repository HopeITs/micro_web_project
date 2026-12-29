{{-- Whose file it is, before anything else: the beneficiary, the state (once on the page), then the project itself. --}}
@php($applicant = $page['applicant'])
<header class="hc-pf-head">
    <div class="hc-pf-identity">
        <div class="hc-pf-titleline">
            <h1 dir="auto">
                @if(! $applicant){{ $project->name }}
                @elseif($applicant['url'])<a href="{{ $applicant['url'] }}" title="{{ __('project_page.open_person') }}">{{ $applicant['name'] }}</a>
                @else{{ $applicant['name'] }}@endif
            </h1>
            @if($page['status'])<x-hc.badge :tone="$page['status']['tone']" :icon="$page['status']['icon']" class="hc-pf-status" data-project-status title="{{ __('hc.state') }}">{{ $page['status']['label'] }}</x-hc.badge>@endif
        </div>
        <ul class="hc-pf-facts">
            @if($applicant)<li><bdi>{{ $project->name }}</bdi></li>@endif
            <li>{{ app()->getLocale() === 'en' ? $project->city->name_en : $project->city->name_ar }}</li>
            <li><x-hc.project-number :code="$project->city->code" :number="$project->project_number"/><x-project.copy :value="$number" :label="__('hc.number')"/></li>
            <li>{{ __('hc.stage_'.$project->application_stage) }}</li>
        </ul>
        @if(! $applicant)<p class="muted">{{ __('project_page.no_applicant') }}</p>
        @elseif($applicant['mobile'] !== '' || $applicant['national'] !== '')
        <ul class="hc-pf-facts hc-pf-contact" aria-label="{{ __('hc.applicant') }}">
            @if($applicant['mobile'] !== '')
            <li>
                <x-hc.icon name="phone" :size="17"/><span class="sr-only">{{ __('hc.mobile') }}:</span>
                @if($applicant['tel'])<a class="num" dir="ltr" href="tel:{{ $applicant['tel'] }}" title="{{ __('project_page.call') }}">{{ $applicant['mobile'] }}</a>
                @else<span class="num" dir="auto">{{ $applicant['mobile'] }}</span>@endif
                <x-project.copy :value="$applicant['mobile']" :label="__('hc.mobile')"/>
            </li>
            @endif
            @if($applicant['national'] !== '')
            <li>
                <x-hc.icon name="id" :size="17"/><span>{{ __('hc.national_number') }}</span>
                <span class="num" dir="ltr">{{ $applicant['national'] }}</span>
                <x-project.copy :value="$applicant['national']" :label="__('hc.national_number')"/>
            </li>
            @endif
        </ul>
        @endif
    </div>

    <div class="hc-pf-actions">
        @if($page['papers'] !== [])
            <x-hc.button icon="printer" variant="secondary" href="#papers">{{ __('project_page.papers.button') }}</x-hc.button>
        @endif
        @if($page['write'])
            <x-hc.button icon="edit" variant="secondary" :href="route('applications.edit', ['locale' => app()->getLocale(), 'project' => $project->id])">{{ __('applications.edit') }}</x-hc.button>
        @endif
        <livewire:desk-pin :project-id="$project->id" :key="'pin-'.$project->id"/>
    </div>
</header>
