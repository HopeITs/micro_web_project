<x-layouts.hc :title="__('identity.title').' · '.\App\Services\People\PeopleService::fullName($person)">
    <div class="hc-pf fm">
        <livewire:identity-review :person-id="$person->id" :attachment-id="$attachment" />
    </div>
</x-layouts.hc>
