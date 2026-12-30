<x-layouts.hc :title="\App\Services\People\PeopleService::fullName($person)">
    <div class="hc-pf fm">
        <x-hc.back :to="route('people.show', ['locale' => app()->getLocale(), 'person' => $person->id])" :label="__('people.back_person')"/>
        <x-form.head :title="__('people.edit_title')">
            <x-slot:facts><li><strong dir="auto">{{ \App\Services\People\PeopleService::fullName($person) }}</strong></li></x-slot:facts>
        </x-form.head>
        <livewire:person-form :person-id="$person->id" />
    </div>
</x-layouts.hc>
