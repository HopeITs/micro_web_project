{{-- Needs $current (the route name of the open source). M4.19: the two sources of the audit log. X7 T10d: the export is the list bar's one Excel button. --}}
@php($locale = app()->getLocale())
<style>
    .audit-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 20px; border-block-end: 1px solid var(--line); }
    .audit-head .hc-chips { flex-wrap: wrap; }
    @media (max-width: 640px) { .audit-head { padding: 12px 16px; } }
</style>
<div class="audit-head">
    <nav class="hc-chips" aria-label="{{ __('audit.title') }}">
        @foreach(['admin.audit' => ['audit.tab_web', 'globe'], 'admin.audit.desktop' => ['audit.tab_desktop', 'folder']] as $name => [$label, $icon])
            <a class="hc-chip" href="{{ route($name, ['locale' => $locale]) }}" aria-pressed="{{ $name === $current ? 'true' : 'false' }}" @if($name === $current) aria-current="page" @endif><x-hc.icon :name="$icon" :size="16"/>{{ __($label) }}</a>
        @endforeach
    </nav>
</div>
