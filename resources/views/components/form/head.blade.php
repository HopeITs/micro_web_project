{{--
    X17.5 the head of a form or a record page: what the page is and its state, then whose file it belongs to, on one line. The look is the head
    of the project file (project-file.css). Everything comes from the project itself, inside the cities of the account (CityScope).
    :title the page · :project the project's id (left out on a page without a file yet; a `facts` slot is then shown alone) · :person one applicant of it, else the beneficiary.
    The slot holds the page's quiet buttons (print…); the red button is in x-form.bar.
--}}
@props(['title', 'project' => null, 'person' => null])
@php
    $file = $project ? \App\Models\Project::with(['city', 'projectApplicants.person', 'projectStateHistory' => fn ($q) => $q->where('is_current', true)->with('projectState')])->find($project) : null;
    $applicants = $file?->projectApplicants->filter(fn ($a) => $a->person !== null)->sortBy(fn ($a) => [$a->role === \App\Services\Applications\ApplicationService::BENEFICIARY ? 0 : 1, $a->id]);
    $who = $applicants ? ($applicants->firstWhere('person_id', $person) ?? $applicants->first())?->person : null;
    $state = $file?->projectStateHistory->first()?->projectState;
    $en = app()->isLocale('en');
@endphp
<header class="hc-pf-head fm-head">
    <div class="hc-pf-identity">
        <div class="hc-pf-titleline">
            <h1>{{ $title }}</h1>
            @if($state)<x-hc.badge :tone="\App\Support\ProjectStatus::tone($state->name_en)" :icon="\App\Support\ProjectStatus::icon($state->name_en)" class="hc-pf-status" title="{{ __('hc.state') }}">{{ $en && $state->name_en ? $state->name_en : $state->name_ar }}</x-hc.badge>@endif
        </div>
        {{-- A record that is not a project (a person, a family) gives its own facts in the `facts` slot. --}}
        @if($file || isset($facts))
        <ul class="hc-pf-facts" @if($file) data-form-file @endif>
            @if($file)
            @if($who)<li><strong dir="auto">{{ trim(implode(' ', array_filter([$who->first_name, $who->father_name, $who->last_name]))) }}</strong></li>@endif
            <li><bdi>{{ \Illuminate\Support\Str::limit((string) $file->name, 70) }}</bdi></li>
            <li>{{ $en ? $file->city->name_en : $file->city->name_ar }}</li>
            <li><x-hc.project-number :code="$file->city->code" :number="$file->project_number"/></li>
            @endif
            {{ $facts ?? '' }}
        </ul>
        @endif
    </div>
    @if($slot->isNotEmpty())<div class="hc-pf-actions">{{ $slot }}</div>@endif
</header>
