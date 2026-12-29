@php
    $en = app()->getLocale() === 'en';
    $label = fn ($m) => $m ? ($en && $m->name_en ? $m->name_en : $m->name_ar) : __('hc.not_set');
@endphp
<section class="hc-card hc-pf-card" aria-labelledby="pf-info-title">
    <h2 id="pf-info-title">{{ __('project_file.info') }}</h2>
    <dl class="hc-pf-info">
        <div><dt>{{ __('hc.request_date') }}</dt><dd class="num">{{ $project->request_date?->format('Y-m-d') ?? __('hc.not_set') }}</dd></div>
        <div><dt>{{ __('hc.requested') }}</dt><dd class="num">{{ $project->requested_amount !== null ? number_format((float) $project->requested_amount) : __('hc.not_set') }}</dd></div>
        <div><dt>{{ __('hc.career') }}</dt><dd>{{ $label($project->career) }}</dd></div>
        <div><dt>{{ __('hc.category') }}</dt><dd>{{ $label($project->projectCategory) }}</dd></div>
        <div><dt>{{ __('hc.type') }}</dt><dd>{{ $label($project->projectType) }}</dd></div>
        <div><dt>{{ __('hc.donor') }}</dt><dd>{{ $label($project->donor) }}</dd></div>
        <div><dt>{{ __('hc.address') }}</dt><dd dir="auto">{{ $project->place_address ?: __('hc.not_set') }}</dd></div>
        @if($project->legacy_id)<div><dt>{{ __('hc.legacy_number') }}</dt><dd class="num">{{ $project->legacy_id }}</dd></div>@endif
    </dl>
</section>
