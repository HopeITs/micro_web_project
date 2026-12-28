{{-- X4 W3b: the tab strip of "Visits" (the Kobo forms, schedule, results, statistics, and its data tabs: App\Support\Sections). --}}
@php($current = collect(\App\Support\VisitsHub::TABS)->search(fn ($tab) => request()->routeIs($tab['route'])))
@include('partials.section-tabs', ['section' => 'visits', 'current' => $current])
