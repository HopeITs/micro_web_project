{{-- «القروض والأقساط»: one menu item, three tabs. Needs $current (the route name of the open tab). --}}
@php($locale = app()->getLocale())
<nav class="hc-chips" aria-label="{{ __('finance.section.title') }}" style="flex-wrap:wrap; margin-block-end:12px">
    @foreach(['finance.loans' => ['finance.section.loans', 'wallet'], 'finance.payments' => ['finance.section.payments', 'coins'], 'finance.analysis' => ['finance.section.analysis', 'chart']] as $name => [$label, $icon])
        <a class="hc-chip" href="{{ route($name, ['locale' => $locale]) }}" aria-pressed="{{ $name === $current ? 'true' : 'false' }}" @if($name === $current) aria-current="page" @endif><x-hc.icon :name="$icon" :size="16"/>{{ __($label) }}</a>
    @endforeach
</nav>
