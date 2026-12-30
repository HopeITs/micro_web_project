{{--
    X17.6: the notification box in the list look (<x-list.plain>). The ticks stay the component's own (`selected`, at most SELECT_LIMIT with
    "select all"); on a phone each card keeps the text, the project and the finance / visits links.
--}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $canSend = app(\App\Services\Staff\NotificationInboxService::class)->sendCities(auth()->user())->isNotEmpty();
    $columns = ['project' => ['label' => __('staff.notifications.project'), 'kind' => 'text'], 'kind' => ['label' => __('staff.notifications.kind'), 'kind' => 'list'],
        'title' => ['label' => __('staff.notifications.about'), 'kind' => 'text'], 'body' => ['label' => __('staff.notifications.body')],
        'date' => ['label' => __('staff.notifications.date'), 'kind' => 'date'], 'sender' => ['label' => __('staff.notifications.sent_by'), 'kind' => 'list']];
    foreach ($this->plainFilterSections() as $section) {
        $column = $section['key'] === 'senders' ? 'sender' : $section['key'];
        $chosen = array_column(array_filter($section['options'], fn ($o) => $o['selected']), 'value');
        $columns[$column]['filter'] = ['field' => $section['key'], 'kind' => 'multi', 'value' => implode(',', $chosen), 'selected' => $chosen, 'options' => array_column($section['options'], 'label', 'value')];
    }
@endphp
<div class="st-page st-notes" data-file-order="{{ $fileOrder }}">
<x-list.plain picks :pick-actions="[['key' => 'seen', 'icon' => 'check', 'label' => __('staff.notifications.mark_seen'), 'short' => __('staff.notifications.mark_seen'), 'click' => 'markSeen']]" :bar="$listBar" :all="__('staff.notifications.all_title')" :noun="__('staff.notifications.title')" :count="__('staff.notifications.count', ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :tab-in-title="false" :sort="$sortKey" :dir="$sortDir" :hint="__('tables.notifications_placeholder')" :empty-title="__('staff.notifications.empty')" empty-icon="bell">
    <x-slot:actions>
        @if($canSend)<x-hc.button size="sm" icon="mail" :href="route('notifications.create', ['locale' => $locale])"><span>{{ __('staff.notifications.send_title') }}</span></x-hc.button>@endif
    </x-slot:actions>
    <x-slot:notes>
        @if($notice)<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    </x-slot:notes>
    <x-slot:last><th scope="col"><span class="hc-l-th">{{ __('staff.notifications.open') }}</span></th></x-slot:last>

    <tbody>
    @foreach($rows as $row)
        @php
            $city = $en ? $row->city_name_en : $row->city_name_ar;
            $code = $row->project_id ? $row->project_code.'-'.$row->project_number : null;
            $projectUrl = $row->project_id ? route('projects.show', ['locale' => $locale, 'project' => $row->project_id]) : null;
            $links = array_filter([
                'finance' => $row->project_id && $row->links['finance'] ? route('finance.show', ['locale' => $locale, 'project' => $row->project_id]) : null,
                'visits' => $row->project_id && $row->links['visits'] ? route('visits.hub', ['locale' => $locale, 'project' => $row->project_id]) : null,
            ]);
            $text = (string) ($row->amount ?? $row->body);
            $date = substr((string) $row->notice_date, 0, 10);
            $kind = __('staff.notifications.kinds.'.$row->kind);
        @endphp
        <tr wire:key="n-{{ $row->id }}" data-row="{{ $row->id }}" :class="{ 'is-picked': isOn('{{ $row->id }}') }">
            <x-list.tick :id="$row->id" :name="$row->title ?: $row->body"/>
            <td>@if($code)<a class="st-link num ltr" href="{{ $projectUrl }}">{{ $code }}</a>@else —@endif <span class="muted">{{ $city }}</span></td>
            <td>{{ $kind }}</td>
            <td class="is-title"><span class="hc-l-text">{{ $row->title ?: '—' }}</span>
                <span class="st-phone st-body">{{ $text }}</span>
                <span class="hc-l-sub">{{ implode(' • ', array_filter([$city, $kind, $date, $row->sender ?: ''])) }}</span>
                @if($code)
                    <span class="st-phone st-links"><a class="st-link num ltr" href="{{ $projectUrl }}">{{ $code }}</a>@foreach($links as $key => $url)<a class="st-link" href="{{ $url }}">{{ __('staff.notifications.'.$key) }}</a>@endforeach</span>
                @endif
            </td>
            <td class="st-body">{{ $text }}</td>
            <td><span class="num ltr">{{ $date }}</span></td>
            <td>{{ $row->sender ?: '—' }}</td>
            <td><span class="st-links">@foreach($links as $key => $url)<a class="st-link" href="{{ $url }}">{{ __('staff.notifications.'.$key) }}</a>@endforeach</span></td>
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('staff.notifications.intro') }}</p></x-slot:foot>
</x-list.plain>
</div>
