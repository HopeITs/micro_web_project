{{-- Live numbers of block $p.$j: still being computed (a hidden marker by which the browser loads them, chips show "…") or refused (the reason and "try again"). --}}
@foreach($figures['pending'][$p.'.'.$j] ?? [] as $wait)
    @if($wait['kind'] === 'numbers')
        <span hidden data-fig="{{ $wait['hash'] }}" data-fig-kind="numbers" data-scope="rp-b-{{ $p }}-{{ $j }}"></span>
    @endif
@endforeach
@foreach($figures['failed'][$p.'.'.$j] ?? [] as $fail)
    <div class="rpb-fig-fail is-small" role="status" wire:key="ff-{{ $fail['hash'] }}">
        <p>{{ $fail['message'] }}</p>
        <x-hc.button variant="secondary" size="sm" wire:click="retryFigure('{{ $fail['hash'] }}')">{{ __('reports_page.figure_retry') }}</x-hc.button>
    </div>
@endforeach
