{{-- X17.2: what "funded" means, with one press to the state alone and back (SaysConditions::fundedLine() in $funded); the list and the statistics. --}}
@if($funded !== null)
    <p class="hc-l-explain" x-data="{ seen: false, init() { try { this.seen = localStorage.getItem('hc.funded-explained') === '1' } catch (_) {} } }" x-show="! seen" data-funded-explain>
        <span>{{ __('smart.funded_explain') }}</span>
        <button type="button" class="hc-l-link" wire:click="fundedStateOnly({{ $funded === 'all' ? 'true' : 'false' }})" data-funded-toggle>{{ $funded === 'all' ? __('smart.funded_state_only') : __('smart.funded_all') }}</button>
        <button type="button" class="hc-l-link" x-on:click="seen = true; try { localStorage.setItem('hc.funded-explained', '1') } catch (_) {}">{{ __('smart.got_it') }}</button>
    </p>
@endif
