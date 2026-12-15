<div class="hc-grid">
    <x-hc.card>
        <h2>{{ __('restored_editor.recovered_from_project') }}</h2>
        <div class="hc-table-wrap"><table class="hc-table stack"><thead><tr><th>{{ __('restored_editor.material') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.date') }}</th></tr></thead><tbody>
        @foreach($panel['recovered'] as $row)<tr><td><a href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $row->id]) }}">{{ $row->item_name }}</a></td><td>{{ $row->quantity }}</td><td>{{ $row->recovered_on ?? '—' }}</td></tr>@endforeach
        </tbody></table></div>
    </x-hc.card>
    <x-hc.card>
        <h2>{{ __('restored_editor.received_by_project') }}</h2>
        <div class="hc-table-wrap"><table class="hc-table stack"><thead><tr><th>{{ __('restored_editor.material') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.kind') }}</th><th>{{ __('restored_editor.date') }}</th></tr></thead><tbody>
        @foreach($panel['received'] as $row)<tr><td>{{ $row->item_name }}</td><td>{{ $row->quantity }}</td><td>{{ __('restored_editor.'.$row->kind) }}</td><td>{{ $row->occurred_on ?? '—' }}</td></tr>@endforeach
        </tbody></table></div>
        <p class="hc-hint">{{ __('restored_editor.receive_hint') }}</p>
    </x-hc.card>
</div>
