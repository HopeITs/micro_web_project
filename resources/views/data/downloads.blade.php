<x-layouts.hc :title="__('data.tab.downloads')">
    <x-hc.data-hub/>

    <div class="hc-downloads">
        @foreach($extracts as $extract)
            <section class="hc-card hc-download" data-extract="{{ $extract['key'] }}">
                <div class="hc-download-icon" aria-hidden="true"><x-hc.icon :name="['applications' => 'file', 'families' => 'home-heart', 'projects' => 'folder', 'people' => 'users', 'payments' => 'coins'][$extract['key']]" :size="22"/></div>
                <div class="hc-download-text">
                    <h2>{{ __('data.extract.'.$extract['key']) }}</h2>
                    <p>{{ __('data.extract_hint.'.$extract['key']) }}</p>
                    @if($extract['rows'] !== null)
                        <span class="hc-download-size">{{ __('data.rows', ['count' => number_format($extract['rows'])]) }}</span>
                    @endif
                </div>
                <div class="hc-download-actions">
                    @foreach(['xlsx' => 'Excel', 'csv' => 'CSV'] as $format => $label)
                        <form method="POST" action="{{ route('data.download', ['locale' => app()->getLocale(), 'extract' => $extract['key']]) }}">
                            @csrf
                            <input type="hidden" name="format" value="{{ $format }}">
                            <x-hc.button type="submit" :variant="$format === 'xlsx' ? 'primary' : 'secondary'" size="sm" icon="download">{{ $label }}</x-hc.button>
                        </form>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>

    <x-hc.card :title="__('data.how_title')" style="margin-block-start:20px">
        <dl class="hc-download-notes">
            <div><dt>{{ __('data.def_sensitive') }}</dt><dd>{{ __('data.def_sensitive_text') }}</dd></div>
            <div><dt>{{ __('data.def_cities') }}</dt><dd>{{ __('data.cities_note') }}</dd></div>
            <div><dt>{{ __('data.definitions_sheet') }}</dt><dd>{{ __('data.definitions_note') }}</dd></div>
        </dl>
    </x-hc.card>
</x-layouts.hc>
