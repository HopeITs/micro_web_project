{{--
    Mini path (X7 T1c): the application path as six dots beside a project's state chip in lists.
    Reached stages filled, the current one ringed, later ones hollow; paused / stopped / withdrawn / complete
    take the stage bar's tone. Display only: the chip with the state word stays. Reads in page direction.
    Fed with the state name the row already has (ProjectStatus mapping, no query); earlier = earlier states, for "Withdrew".
--}}
@props(['state' => null, 'earlier' => []])
@php
    $stages = \App\Support\ProjectStatus::STAGES;
    $known = $state !== null && \App\Support\ProjectStatus::stage($state) !== null || $state === 'Withdrew';
    $mode = \App\Support\ProjectStatus::mode($state);
    // A withdrawal without its history cannot say where it stopped: no stage is claimed.
    $current = $state === 'Withdrew' && $earlier === [] ? null : \App\Support\ProjectStatus::path($state, $earlier)['current'];
    $index = $current === null ? false : array_search($current, $stages, true);
@endphp
@if($known)
@php
    $label = $index === false
        ? __('hc.path_state_withdrawn')
        : __('hc.path_mini', ['n' => $index + 1, 'total' => count($stages), 'stage' => __('hc.path_'.$current)])
            .($mode === 'now' ? '' : ' ('.__('hc.path_state_'.$mode).')');
@endphp
<span {{ $attributes->class(['hc-mini-path', 'is-'.$mode]) }} role="img" aria-label="{{ $label }}" title="{{ $label }}">
    @foreach($stages as $i => $key)
        <i @class(['is-done' => $index !== false && ($i < $index || ($i === $index && $mode === 'complete')), 'is-here' => $index !== false && $i === $index && $mode !== 'complete', 'is-todo' => $index === false || $i > $index]) aria-hidden="true"></i>
    @endforeach
</span>
@endif
