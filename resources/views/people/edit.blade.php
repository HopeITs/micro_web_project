<x-layouts.hc :title="\App\Services\People\PeopleService::fullName($person)">
    <x-hc.back :to="route('people.show', ['locale' => app()->getLocale(), 'person' => $person->id])" :label="__('people.back_person')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow">{{ __('people.edit_title') }}</p><h1>{{ \App\Services\People\PeopleService::fullName($person) }}</h1></div></div>
    <livewire:person-form :person-id="$person->id" />
</x-layouts.hc>
