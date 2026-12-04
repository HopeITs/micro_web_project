@php
    $locale = app()->getLocale();
@endphp
<div>
    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" :export="false">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap">
            @if($papers === [])
                <x-hc.empty :title="__('papers.none')">{{ __('hc.no_results_hint') }}</x-hc.empty>
            @else
            <table class="hc-table stack">
                <thead><tr><th>{{ __('papers.title') }}</th><th>{{ __('papers.download') }}</th></tr></thead>
                @foreach($grouped as $group => $items)
                    <tbody>
                    <tr><th colspan="2" scope="rowgroup" style="text-align:start;background:var(--canvas)">{{ __('papers.groups.'.$group) }}</th></tr>
                    @foreach($items as $paper)
                        <tr>
                            <td data-label="{{ __('papers.title') }}" style="min-width:14rem">
                                <span class="paper-id">{{ $paper['id'] }}</span> <strong>{{ $paper['title'] }}</strong><br>
                                <small class="muted">{{ $paper['fillable'] ? __('papers.fillable') : __('papers.static') }} · {{ trans_choice('papers.files_count', count($paper['files']), ['count' => count($paper['files'])]) }}</small>
                                @if(isset(\App\Services\Papers\PaperLibrary::REDRAWN[$paper['id']]))<br><a class="row-link" href="{{ route('papers.review', ['locale' => $locale, 'form' => $paper['id']]) }}"><small>{{ __('papers.review_link') }}</small></a>@endif
                            </td>
                            <td data-label="{{ __('papers.download') }}">
                                <div class="paper-files">
                                    @foreach($paper['files'] as $file)
                                        @php($label = __('papers.cities.'.($file['place'] ?? $file['city'])).($file['variant'] !== 'syrian' ? ' · '.__('papers.variants.'.$file['variant']) : ''))
                                        @php($params = ['locale' => $locale, 'form' => $paper['id'], 'city' => $file['city'], 'place' => $file['place'] ?? null, 'variant' => $file['variant'], 'format' => $file['format']])
                                        <span class="paper-file-wrap">
                                        <a class="paper-file" @if($file['installed']) href="{{ route('papers.download', $params) }}" download @else aria-disabled="true" title="{{ __('papers.missing_file') }}" @endif>
                                            <x-hc.icon name="file" :size="16"/><span>{{ $label }}</span><span class="fmt">{{ $file['format'] === 'pdf' ? 'PDF' : 'Word' }}</span>
                                            @if(! empty($file['custom']))<span class="fmt" title="{{ __('papers.added_hint') }}">· {{ $file['replaces'] ? __('papers.replaced') : __('papers.added') }}</span>@endif
                                        </a>
                                        @if(in_array($file['city'], $manage, true))
                                            <form method="POST" action="{{ route('papers.remove', ['locale' => $locale]) }}" onsubmit="return confirm(@js(__('papers.confirm_remove')))" class="paper-x">
                                                @csrf @method('DELETE')
                                                <input type="hidden" name="form" value="{{ $paper['id'] }}"><input type="hidden" name="city" value="{{ $file['city'] }}">
                                                @if($file['place'] ?? null)<input type="hidden" name="place" value="{{ $file['place'] }}">@endif
                                                <input type="hidden" name="variant" value="{{ $file['variant'] }}"><input type="hidden" name="format" value="{{ $file['format'] }}">
                                                <button type="submit" class="paper-x-btn" aria-label="{{ __('papers.remove') }}" title="{{ __('papers.remove') }}">&times;</button>
                                            </form>
                                        @endif
                                        </span>
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                @endforeach
            </table>
            @endif
        </div>
    </x-hc.card>
</div>
