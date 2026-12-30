{{-- Needs $current (the route name of the open source). M4.19: the two sources of the audit log. X17.6: the tab look of the lists. --}}
@php($locale = app()->getLocale())
<nav class="hc-l-tabs adm-tabs" aria-label="{{ __('audit.title') }}">
    @foreach(['admin.audit' => ['audit.tab_web', 'globe'], 'admin.audit.desktop' => ['audit.tab_desktop', 'folder']] as $name => [$label, $icon])
        <a class="hc-l-tab" href="{{ route($name, ['locale' => $locale]) }}" @if($name === $current) aria-current="page" @endif><x-hc.icon :name="$icon" :size="16"/>{{ __($label) }}</a>
    @endforeach
</nav>
