{{-- X7 T9c: the shared back button (App\Support\BackLink). :to / :label = the logical parent, used when no page of this site came before. --}}
@props(['to', 'label', 'bare' => false])
@php($back = \App\Support\BackLink::resolve(request(), $to, $label))
@if($bare)
<x-hc.button variant="ghost" :href="$back['url']"><x-hc.icon name="arrow" :size="18" class="hc-back-icon"/>{{ $back['label'] }}</x-hc.button>
@else
<p style="margin-block-end:12px"><a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ $back['url'] }}"><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>{{ $back['label'] }}</a></p>
@endif
