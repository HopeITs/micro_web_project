<x-layouts.hc :title="__('kobo.visit.title').' '.$number">
    <x-hc.back :to="route('kobo.index', ['locale' => app()->getLocale()])" :label="__('kobo.visit.back')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow"><span class="ltr">{{ $number }}</span> · {{ $project->name }}</p><h1>{{ __('kobo.visit.title') }}</h1></div>
        @if($submission)<a class="hc-btn hc-btn-ghost" href="{{ route('kobo.visit.print', ['locale' => app()->getLocale(), 'submission' => $submission]) }}" target="_blank" rel="noopener"><x-hc.icon name="printer" :size="18"/>{{ __('kobo.visit.print') }}</a>@endif
    </div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:12px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
    <livewire:kobo-visit-form :project-id="$project->id" :submission-id="$submission" :start="$formUid" />
</x-layouts.hc>
