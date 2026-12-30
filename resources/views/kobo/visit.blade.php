<x-layouts.hc :title="__('kobo.visit.title').' '.$number">
    <div class="hc-pf fm">
        <x-hc.back :to="route('kobo.index', ['locale' => app()->getLocale()])" :label="__('kobo.visit.back')"/>
        <x-form.head :title="__('kobo.visit.title')" :project="$project->id">
            <x-slot:facts>
                @include('visits._facts', ['facts' => [[__('visits.header.phone'), $header['phone'], true], [__('visits.header.amount'), $header['amount'] ?? __('visits.header.no_loan'), true], [__('visits.header.loan_date'), $header['loan_date'], true]]])
            </x-slot:facts>
            @if($submission)<a class="hc-btn hc-btn-ghost" href="{{ route('kobo.visit.print', ['locale' => app()->getLocale(), 'submission' => $submission]) }}" target="_blank" rel="noopener"><x-hc.icon name="printer" :size="18"/>{{ __('kobo.visit.print') }}</a>@endif
        </x-form.head>
        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:kobo-visit-form :project-id="$project->id" :submission-id="$submission" :start="$formUid" />
    </div>
</x-layouts.hc>
