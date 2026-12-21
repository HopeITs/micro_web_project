{{-- «القروض والأقساط»: one menu item, two tabs (W4: the analysis is «البحث الذكي», opened by «تحليل» on the open tab's source). Needs $current. --}}
@php($locale = app()->getLocale())
<nav class="hc-chips" aria-label="{{ __('finance.section.title') }}" style="flex-wrap:wrap; align-items:center; margin-block-end:12px">
    @foreach(['finance.loans' => ['finance.section.loans', 'wallet'], 'finance.payments' => ['finance.section.payments', 'coins']] as $name => [$label, $icon])
        <a class="hc-chip" href="{{ route($name, ['locale' => $locale]) }}" aria-pressed="{{ $name === $current ? 'true' : 'false' }}" @if($name === $current) aria-current="page" @endif><x-hc.icon :name="$icon" :size="16"/>{{ __($label) }}</a>
    @endforeach
    <span style="margin-inline-start:auto">@include('smart-search.analyze-button', ['ds' => $current === 'finance.payments' ? 'installments' : 'search_loans'])</span>
</nav>
