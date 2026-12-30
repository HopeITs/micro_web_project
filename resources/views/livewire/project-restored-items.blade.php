{{-- The restored materials of one project, to read: what was recovered from it and what it received. --}}
<div class="fm-form">
    <section class="hc-card fm-section" aria-labelledby="ri-recovered-title">
        <h2 id="ri-recovered-title">{{ __('restored_editor.recovered_from_project') }}@if(count($panel['recovered'])) <span class="muted num">({{ count($panel['recovered']) }})</span>@endif</h2>
        @if(count($panel['recovered']) === 0)
            <p class="muted">—</p>
        @else
        <div class="hc-table-wrap"><table class="hc-table stack fm-table fm-read-table" data-smart="off">
            <thead><tr><th>{{ __('restored_editor.material') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.date') }}</th></tr></thead>
            <tbody>
            @foreach($panel['recovered'] as $row)
                <tr><td class="fm-wide is-title" data-label="{{ __('restored_editor.material') }}"><a class="hc-pf-link" href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $row->id]) }}">{{ $row->item_name }}</a></td><td class="num" data-label="{{ __('restored_editor.quantity') }}">{{ $row->quantity }}</td><td class="num" data-label="{{ __('restored_editor.date') }}">{{ $row->recovered_on ?? '—' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>
    <section class="hc-card fm-section" aria-labelledby="ri-received-title">
        <h2 id="ri-received-title">{{ __('restored_editor.received_by_project') }}@if(count($panel['received'])) <span class="muted num">({{ count($panel['received']) }})</span>@endif</h2>
        @if(count($panel['received']) === 0)
            <p class="muted">—</p>
        @else
        <div class="hc-table-wrap"><table class="hc-table stack fm-table fm-read-table" data-smart="off">
            <thead><tr><th>{{ __('restored_editor.material') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.kind') }}</th><th>{{ __('restored_editor.date') }}</th></tr></thead>
            <tbody>
            @foreach($panel['received'] as $row)
                <tr><td class="fm-wide is-title" data-label="{{ __('restored_editor.material') }}">{{ $row->item_name }}</td><td class="num" data-label="{{ __('restored_editor.quantity') }}">{{ $row->quantity }}</td><td data-label="{{ __('restored_editor.kind') }}">{{ __('restored_editor.'.$row->kind) }}</td><td class="num" data-label="{{ __('restored_editor.date') }}">{{ $row->occurred_on ?? '—' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        <p class="hc-hint">{{ __('restored_editor.receive_hint') }}</p>
    </section>
</div>
