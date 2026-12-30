<x-layouts.hc :title="__('visits.title').' '.\App\Services\ProjectNumberAllocator::display($code, (int) $project->project_number)">
    <div class="hc-pf fm">
        <x-project.step :project="$project->id"><x-hc.back :to="route('projects.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('visits.back')"/></x-project.step>
        <x-form.head :title="__('visits.title')" :project="$project->id">
            <x-slot:facts>
                @include('visits._facts', ['facts' => [[__('visits.header.amount'), $header['amount'] ?? __('visits.header.no_loan'), true], [__('visits.header.loan_date'), $header['loan_date'], true]]])
            </x-slot:facts>
            @if($koboNew)<x-hc.button icon="plus" :href="route('kobo.visit.create', ['locale' => app()->getLocale(), 'project' => $project->id])">{{ __('kobo.new_visit') }}</x-hc.button>@endif
        </x-form.head>
        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$project->id" :city-id="$project->city_id" />
        </x-form.fold>
        <livewire:project-visits :project-id="$project->id" />
    </div>
</x-layouts.hc>
