{{-- X17.2 the heading of a list: the sentence of its conditions (App\Support\Datasets\ListTitle) with the number of rows beside it; the slot holds the page's buttons. --}}
@props(['title', 'count'])
<div class="hc-l-head">
    <h1 class="hc-l-title"><span data-list-title>{{ $title }}</span> <small class="hc-l-count" aria-live="polite" data-list-count>{{ $count }}</small></h1>
    {{ $slot }}
</div>
