{{-- X17.3.6 under the words of an empty list: the same list without one of its conditions, with its true number of rows. without: EasesSearching::withoutOne(). --}}
@props(['without' => []])
@if($without !== [])
    <div class="hc-l-without" role="group" aria-label="{{ __('lists.without_label') }}">
        @foreach($without as $w)
            <button type="button" class="hc-l-btn" wire:key="without-{{ $loop->index }}" wire:click="{{ $w['click'] }}" title="{{ $w['label'] }}" data-without="{{ $w['count'] }}"><span>{{ __('lists.without', ['condition' => $w['label']]) }}</span> <b class="num">{{ trans_choice('lists.count.rows', $w['count'], ['count' => number_format($w['count'])]) }}</b></button>
        @endforeach
    </div>
@endif
