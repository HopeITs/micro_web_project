@php
    $locale = app()->getLocale();
    $en = $locale === 'en';
@endphp
<x-layouts.hc :title="__('papers.title')">
    <style>
        .paper-files { display: flex; flex-wrap: wrap; gap: 6px; }
        .paper-file { display: inline-flex; align-items: center; gap: 6px; min-height: 36px; padding: 4px 10px; border: 1px solid var(--line); border-radius: var(--radius-sm); font-size: .875rem; text-decoration: none; color: inherit; background: var(--surface); }
        .paper-file:hover { border-color: var(--brand); }
        .paper-file .fmt { font-size: .75rem; font-weight: 600; color: var(--muted); }
        .paper-file[aria-disabled="true"] { opacity: .55; pointer-events: none; }
        .paper-file-wrap { display: inline-flex; align-items: center; gap: 2px; }
        .paper-x { display: inline; margin: 0; }
        .paper-x-btn { min-width: 32px; min-height: 36px; border: 1px solid var(--line); border-radius: var(--radius-sm); background: var(--surface); color: var(--danger, #b42318); cursor: pointer; font-size: 1.125rem; line-height: 1; }
        .paper-x-btn:hover { border-color: var(--danger, #b42318); }
        .paper-manage-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 12px; padding: 16px; }
        .paper-id { font-variant-numeric: tabular-nums; color: var(--muted); font-size: .8125rem; }
    </style>
    <div class="hc-page-head">
        <div><p class="hc-eyebrow">{{ __('hc.group_tools') }}</p><h1>{{ __('papers.title') }}</h1><p>{{ __('papers.intro') }}</p></div>
        @if(! empty($manage))<x-hc.button variant="secondary" icon="settings" :href="route('papers.settings', ['locale' => $locale])">{{ __('papers.settings.open') }}</x-hc.button>@endif
    </div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    @if($errors->any())<x-hc.alert type="danger" style="margin-block-end:16px">{{ $errors->first() }}</x-hc.alert>@endif
    @if(! $installed)<x-hc.alert type="warning" style="margin-block-end:16px">{{ __('papers.not_installed') }}</x-hc.alert>@endif

    {{-- X7 T10d: the catalogue is live (shared list bar); the upload form and hidden originals below stay on the page. --}}
    <livewire:paper-library-list/>
    @if($manage !== [])
    <x-hc.card style="margin-block-start:16px">
        <h2 style="margin:0 0 4px">{{ __('papers.manage_title') }}</h2>
        <p class="muted" style="margin:0">{{ __('papers.manage_intro') }}</p>
        <form method="POST" action="{{ route('papers.upload', ['locale' => $locale]) }}" enctype="multipart/form-data">
            @csrf
            <div class="paper-manage-grid">
                <div class="hc-field"><label class="hc-label" for="m-form">{{ __('papers.m_paper') }}</label>
                    <select id="m-form" name="form" class="hc-select" required>
                        <option value="new" @selected(old('form') === 'new')>{{ __('papers.m_new_paper') }}</option>
                        @foreach(collect($forms)->groupBy('group', true) as $group => $items)
                            <optgroup label="{{ __('papers.groups.'.$group) }}">
                                @foreach($items as $id => $f)<option value="{{ $id }}" @selected(old('form') === $id)>{{ $id }} {{ \App\Services\Papers\PaperLibrary::title($id) }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select></div>
                <div class="hc-field"><label class="hc-label" for="m-city">{{ __('papers.city') }}</label>
                    <select id="m-city" name="city" class="hc-select" required>
                        @foreach($cities->whereIn('code', $manage) as $c)<option value="{{ $c->code }}" @selected(old('city') === $c->code)>{{ $en ? $c->name_en : $c->name_ar }}</option>@endforeach
                    </select></div>
                <div class="hc-field"><label class="hc-label" for="m-place">{{ __('papers.m_place') }}</label>
                    <select id="m-place" name="place" class="hc-select"><option value="">—</option><option value="IDL" @selected(old('place') === 'IDL')>{{ __('papers.cities.IDL') }}</option></select></div>
                <div class="hc-field"><label class="hc-label" for="m-variant">{{ __('papers.variant') }}</label>
                    <select id="m-variant" name="variant" class="hc-select" required>@foreach(__('papers.variants') as $v => $label)<option value="{{ $v }}" @selected(old('variant', 'syrian') === $v)>{{ $label }}</option>@endforeach</select></div>
                <div class="hc-field"><label class="hc-label" for="m-file">{{ __('papers.m_file') }}</label>
                    <input id="m-file" name="file" type="file" class="hc-input" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required></div>
            </div>
            <div class="paper-manage-grid" style="padding-block-start:0">
                <div class="hc-field"><label class="hc-label" for="m-name-ar">{{ __('papers.m_name_ar') }}</label><input id="m-name-ar" name="name_ar" class="hc-input" maxlength="150" value="{{ old('name_ar') }}"></div>
                <div class="hc-field"><label class="hc-label" for="m-name-en">{{ __('papers.m_name_en') }}</label><input id="m-name-en" name="name_en" class="hc-input" maxlength="150" value="{{ old('name_en') }}" dir="ltr"></div>
                <div class="hc-field"><label class="hc-label" for="m-group">{{ __('papers.m_group') }}</label>
                    <select id="m-group" name="group" class="hc-select">@foreach(\App\Services\Papers\PaperLibrary::GROUPS as $g)@if(\Illuminate\Support\Facades\Lang::has('papers.groups.'.$g))<option value="{{ $g }}" @selected(old('group', 'legal') === $g)>{{ __('papers.groups.'.$g) }}</option>@endif @endforeach</select></div>
            </div>
            <p class="muted" style="padding-inline:16px;margin:0">{{ __('papers.m_new_hint') }}</p>
            <div style="padding:16px"><x-hc.button type="submit" icon="plus">{{ __('papers.m_save') }}</x-hc.button></div>
        </form>

        @if($hidden !== [])
            <h3 style="margin:8px 16px 0">{{ __('papers.hidden_title') }}</h3>
            <ul style="padding:8px 16px 16px;margin:0;list-style:none;display:grid;gap:6px">
                @foreach($hidden as $file)
                    <li style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <span class="paper-id">{{ $file['form'] }}</span> {{ \App\Services\Papers\PaperLibrary::title($file['form']) }} · {{ __('papers.cities.'.($file['place'] ?? $file['city'])) }}{{ $file['variant'] !== 'syrian' ? ' · '.__('papers.variants.'.$file['variant']) : '' }} · {{ $file['format'] === 'pdf' ? 'PDF' : 'Word' }}
                        <form method="POST" action="{{ route('papers.restore', ['locale' => $locale]) }}" style="display:inline">
                            @csrf
                            <input type="hidden" name="form" value="{{ $file['form'] }}"><input type="hidden" name="city" value="{{ $file['city'] }}">
                            @if($file['place'] ?? null)<input type="hidden" name="place" value="{{ $file['place'] }}">@endif
                            <input type="hidden" name="variant" value="{{ $file['variant'] }}"><input type="hidden" name="format" value="{{ $file['format'] }}">
                            <x-hc.button type="submit" variant="secondary">{{ __('papers.restore') }}</x-hc.button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-hc.card>
    @endif
</x-layouts.hc>
