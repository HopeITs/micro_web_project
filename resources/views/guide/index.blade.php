<x-layouts.hc :title="__('guide.nav')">
    @include('guide.body', ['screens' => \App\Support\StaffGuide::screens(auth()->user())])
</x-layouts.hc>
