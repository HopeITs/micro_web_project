<x-layouts.hc :title="__('restored.preview_title')">
    <x-hc.back :to="route('restored.index', ['locale' => app()->getLocale()])" :label="__('restored.title')"/>
    <div class="hc-l ri-preview">
    <x-list.title :title="__('restored.preview_title')" :count="trans_choice('restored.count', $rows->total(), ['count' => number_format($rows->total())])"/>
    <x-hc.alert type="info">{{ __('restored.preview_hint') }}</x-hc.alert>
    <section class="hc-l-card">
        <form method="get" class="ri-preview-bar">
            <x-hc.field :label="__('hc.search')" for="preview-q"><input id="preview-q" class="hc-input" name="q" value="{{ $search }}" maxlength="200"></x-hc.field>
            <x-hc.field :label="__('restored.columns.city')" for="preview-city"><select id="preview-city" class="hc-select" name="city"><option value="">{{ __('hc.list_bar.all_cities') }}</option>@foreach($cities as $option)<option value="{{ $option->id }}" @selected($city === (int) $option->id)>{{ app()->isLocale('en') ? ($option->name_en ?: $option->name_ar) : $option->name_ar }}</option>@endforeach</select></x-hc.field>
            <x-hc.button type="submit">{{ __('restored.preview_search') }}</x-hc.button>
            <a href="{{ route('restored.preview', ['locale' => app()->getLocale()]) }}">{{ __('restored.preview_clear') }}</a>
        </form>
        <div class="hc-table-wrap"><table class="hc-table stack ri-preview-table"><thead><tr>
            <th>{{ __('restored.columns.item') }}</th><th>{{ __('restored.columns.number') }}</th><th>{{ __('restored.columns.category') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored.preview_state') }}</th><th>{{ __('restored.preview_prices') }}</th>
        </tr></thead><tbody>
            @forelse($rows as $row)
                <tr>
                    <td data-label="{{ __('restored.columns.item') }}"><strong>{{ in_array($row['item_name'], ['', '.'], true) ? __('restored.preview_unknown_name') : $row['item_name'] }}</strong><p class="hc-hint">{{ $row['description'] }}</p></td>
                    <td data-label="{{ __('restored.columns.number') }}"><a href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $row['project_id']]) }}">{{ $row['city_code'] }}-{{ $row['project_number'] }}</a></td>
                    <td data-label="{{ __('restored.columns.category') }}">{{ $row['category'] ?: '—' }}</td>
                    <td data-label="{{ __('restored_editor.quantity') }}">{{ $row['quantity'] ?? __('restored.preview_unit_review') }}</td>
                    <td data-label="{{ __('restored.preview_state') }}">{{ implode(' / ', $row['states']) ?: '—' }}@if(count($row['states']) > 1)<p class="hc-hint">{{ __('restored.preview_state_conflict') }}</p>@endif</td>
                    <td data-label="{{ __('restored.preview_prices') }}">@foreach($row['prices'] as $price)<p><strong>{{ $price['label'] }}:</strong> {{ implode(' / ', $price['values']) }}</p>@endforeach</td>
                </tr>
            @empty<tr><td colspan="6"><x-hc.empty :title="__('restored.none')">{{ __('restored.preview_empty') }}</x-hc.empty></td></tr>@endforelse
        </tbody></table></div>
        <div class="hc-pagination"><span>{{ __('hc.results', ['count' => number_format($rows->total())]) }}</span><div>@if($rows->previousPageUrl())<a class="hc-btn hc-btn-secondary" href="{{ $rows->previousPageUrl() }}">{{ __('hc.previous') }}</a>@endif @if($rows->nextPageUrl())<a class="hc-btn hc-btn-secondary" href="{{ $rows->nextPageUrl() }}">{{ __('hc.next') }}</a>@endif</div></div>
    </section>
    </div>
</x-layouts.hc>
