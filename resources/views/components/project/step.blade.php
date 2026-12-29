{{--
    X17.3.6 the previous and the next file of the list this one was opened from, beside the back button of every page of a project's file;
    nothing when the file was opened another way (App\Support\FileOrder). The links of the page that stay in this file keep the list too, and a
    step keeps the open tab (resources/js/modules/file-order.js).
--}}
@props(['project'])
@php($around = app(\App\Support\FileOrder::class)->around(request(), auth()->user(), (int) $project))
<div class="hc-step-row" @if($around) data-file-order="{{ $around['list'] }}" data-file="{{ (int) $project }}" @endif>
    {{ $slot }}
    @if($around)
        <nav class="hc-step" aria-label="{{ __('project_file.step.label') }}">
            @foreach(['prev', 'next'] as $way)
                @if($way === 'next')<span class="hc-step-n">{{ __('project_file.step.n', ['n' => number_format($around['n']), 'of' => $around['of']]) }}</span>@endif
                @if($around[$way])
                    <a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ $around[$way]['url'] }}" rel="{{ $way }}" data-step="{{ $way }}" title="{{ $around[$way]['number'] }}">@if($way === 'prev')<x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>@endif{{ __('project_file.step.'.$way) }}<span class="sr-only"> {{ $around[$way]['number'] }}</span>@if($way === 'next')<x-hc.icon name="arrow" :size="16"/>@endif</a>
                @else
                    <span class="hc-btn hc-btn-ghost hc-btn-sm is-off" aria-disabled="true">@if($way === 'prev')<x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>@endif{{ __('project_file.step.'.$way) }}@if($way === 'next')<x-hc.icon name="arrow" :size="16"/>@endif</span>
                @endif
            @endforeach
        </nav>
    @endif
</div>
