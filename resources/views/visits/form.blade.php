<x-layouts.hc :title="__('visits.kinds.'.$kind).' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-hc.back :to="route('visits.hub', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('visits.back_visits')"/>
        @php
            $rehab = $kind === \App\Services\Field\VisitKinds::REHAB;
            $facts = [
                ...($rehab ? [] : [[__('visits.header.phone'), $header['phone'], true], [__('visits.header.address'), $header['address'], false]]),
                [__('visits.header.amount'), $header['amount'] ?? __('visits.header.no_loan'), true],
                ...($rehab ? [] : [[__('visits.header.loan_date'), $header['loan_date'], true]]),
            ];
        @endphp
        <x-form.head :title="__('visits.kinds.'.$kind)" :project="$project->id">
            <x-slot:facts>@include('visits._facts', ['facts' => $facts])</x-slot:facts>
        </x-form.head>
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:visit-form :project-id="$project->id" :kind="$kind" />
    </div>
</x-layouts.hc>
