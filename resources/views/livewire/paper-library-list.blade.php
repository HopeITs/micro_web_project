{{--
    X17.3: the library in the list look (<x-list.plain>): tabs by kind. One paper has many files (city, version, format), so its row keeps them all beside
    each other, as before, instead of one 44px line.
--}}
@php($locale = app()->getLocale())
<x-list.plain :bar="$listBar" :all="__('papers.all_title')" :noun="__('papers.title')" :count="trans_choice('papers.count', count($papers), ['count' => count($papers)])"
    :total="count($papers)" :columns="$columns" :tabs-label="__('papers.kind')" table="pap-table" :empty-title="__('papers.none')" :empty-text="__('hc.no_results_hint')">
    <x-slot:own>@if($manage !== [])<a class="hc-l-btn" href="{{ route('papers.settings', ['locale' => $locale]) }}"><x-hc.icon name="settings" :size="18"/>{{ __('papers.settings.open') }}</a>@endif</x-slot:own>
    <x-slot:menu>@if($manage !== [])<a role="menuitem" href="{{ route('papers.settings', ['locale' => $locale]) }}"><x-hc.icon name="settings" :size="18"/>{{ __('papers.settings.open') }}</a>@endif</x-slot:menu>

    @foreach($grouped as $group => $items)
        <tbody wire:key="pg-{{ $group }}">
        <tr class="pap-group"><th colspan="2" scope="rowgroup">{{ __('papers.groups.'.$group) }}</th></tr>
        @foreach($items as $paper)
            <tr wire:key="p-{{ $paper['id'] }}">
                <td class="is-title" data-label="{{ __('papers.m_paper') }}">
                    <span class="paper-id">{{ $paper['id'] }}</span> <strong>{{ $paper['title'] }}</strong>
                    <span class="pap-line">{{ $paper['fillable'] ? __('papers.fillable') : __('papers.static') }} · {{ trans_choice('papers.files_count', count($paper['files']), ['count' => count($paper['files'])]) }}
                        @if(isset(\App\Services\Papers\PaperLibrary::REDRAWN[$paper['id']])) · <a href="{{ route('papers.review', ['locale' => $locale, 'form' => $paper['id']]) }}">{{ __('papers.review_link') }}</a>@endif</span>
                </td>
                <td data-label="{{ __('papers.files_col') }}">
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

    <x-slot:foot><p class="hc-l-note">{{ __('papers.intro') }}</p></x-slot:foot>
</x-list.plain>
