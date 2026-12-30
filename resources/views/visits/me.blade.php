<x-layouts.hc :title="__('visits.me.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-hc.back :to="route('visits.hub', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('visits.back_visits')"/>
        <x-form.head :title="__('visits.me.title')" :project="$project->id" :person="$person">
            <x-slot:facts>
                @include('visits._facts', ['facts' => [
                    ...($subject->beneficiary ? [] : [[__('visits.header.person'), $subject->role ?: __('visits.me.partner'), false]]),
                    [__('visits.header.phone'), $subject->mobile, true],
                    [__('visits.header.amount'), $header['amount'] ?? __('visits.header.no_loan'), true],
                    [__('visits.header.loan_date'), $header['loan_date'], true],
                ]])
            </x-slot:facts>
        </x-form.head>
        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
        @if(session('partner'))
            @php($partner = session('partner'))
            <x-hc.alert type="info">{{ __('visits.me.partner_offer', ['n' => $partner['number'], 'name' => $partner['name']]) }}
                <a class="hc-btn hc-btn-secondary hc-btn-sm" style="margin-inline-start:8px" href="{{ route('visits.me.create', ['locale' => app()->getLocale(), 'project' => $project->id, 'person' => $partner['id'], 'number' => $partner['number']]) }}">{{ __('visits.me.partner_go') }}</a></x-hc.alert>
        @endif
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:me-visit-form :project-id="$project->id" :person-id="$person" :visit-id="$visit" :suggested="$number" />
    </div>
</x-layouts.hc>
