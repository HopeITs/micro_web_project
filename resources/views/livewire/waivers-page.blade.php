@php
    $label = fn ($row, $ar = 'name_ar', $enName = 'name_en') => $en && ($row->{$enName} ?? null) ? $row->{$enName} : $row->{$ar};
    $money = fn ($v) => number_format((float) $v, str_contains((string) $v, '.') && (float) $v != (int) $v ? 2 : 0);
@endphp
<div class="hc-grid">
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif

    <x-hc.card :title="__('finance.waivers.title')">
        <form wire:submit="applyWaiver" class="hc-fin-sections">
            <div class="hc-fin-grid">
                @if($cities->count() > 1)
                <x-hc.field :label="__('finance.waivers.city')" for="w-city" :error="$errors->first('city')" required>
                    <select class="hc-select" id="w-city" wire:model.live="city"><option value="">—</option>@foreach($cities as $c)<option value="{{ $c->id }}">{{ $label($c, 'name_ar', 'name_en') }}</option>@endforeach</select>
                </x-hc.field>
                @endif
                <x-hc.field :label="__('finance.waivers.scope')" for="w-scope" :error="$errors->first('scope')" required>
                    <select class="hc-select" id="w-scope" wire:model.live="scope">@foreach(\App\Services\Finance\InstallmentWaivers::SCOPES as $s)<option value="{{ $s }}">{{ __('finance.waivers.scopes.'.$s) }}</option>@endforeach</select>
                </x-hc.field>
                @if($scope === 'group')
                <x-hc.field :label="__('finance.waivers.group')" for="w-group" :error="$errors->first('group_id')" required>
                    <select class="hc-select" id="w-group" wire:model.live="groupId"><option value="">—</option>@foreach($groups as $g)<option value="{{ $g->id }}">{{ $label($g) }}</option>@endforeach</select>
                </x-hc.field>
                @elseif($scope === 'project')
                <x-hc.field :label="__('finance.waivers.project')" for="w-project" :error="$errors->first('project')" :hint="__('finance.waivers.project_hint')" required>
                    <input class="hc-input ltr" id="w-project" wire:model.blur="project" autocomplete="off">
                </x-hc.field>
                @endif
            </div>
            <div class="hc-fin-grid">
                <x-hc.field :label="__('finance.waivers.from')" for="w-from" :error="$errors->first('from')" required><input class="hc-input num ltr" type="date" id="w-from" wire:model.live="from"></x-hc.field>
                <x-hc.field :label="__('finance.waivers.to')" for="w-to" :error="$errors->first('to')" :hint="__('finance.waivers.period_hint')" required><input class="hc-input num ltr" type="date" id="w-to" wire:model.live="to"></x-hc.field>
            </div>
            <div class="hc-fin-grid">
                <x-hc.field class="hc-fin-wide" :label="__('finance.waivers.reason')" for="w-reason" :error="$errors->first('reason')" required><input class="hc-input" id="w-reason" wire:model="reason" maxlength="255"></x-hc.field>
                <x-hc.field class="hc-fin-wide" :label="__('finance.waivers.message')" for="w-message" :error="$errors->first('message')" :hint="__('finance.waivers.message_hint')"><textarea class="hc-textarea" id="w-message" wire:model="message" rows="3"></textarea></x-hc.field>
                <x-hc.field :label="__('finance.waivers.email')" for="w-email" :error="$errors->first('email')" :hint="__('finance.waivers.email_hint')"><input class="hc-input ltr" type="email" id="w-email" wire:model="email" autocomplete="off"></x-hc.field>
            </div>

            @if($summary !== [])
            <div class="hc-fin-preview">
                @if($summary['installments'] === 0)
                    <p>{{ __('finance.waivers.preview_none') }}</p>
                @else
                    <p><strong>{{ __('finance.waivers.preview_summary', ['projects' => $summary['projects'], 'installments' => $summary['installments']]) }}</strong>
                        @foreach($summary['totals'] as $cur => $sum) · <bdi class="num">{{ $money($sum) }} {{ $cur }}</bdi>@endforeach</p>
                    <ul>@foreach($summary['rows'] as $r)<li class="num"><span><bdi>{{ $r['project'] }}</bdi> × {{ $r['count'] }}</span><strong><bdi>{{ $money($r['amount']) }} {{ $r['currency'] }}</bdi></strong></li>@endforeach</ul>
                @endif
            </div>
            @endif

            <div class="hc-fin-actions">
                <x-hc.button variant="secondary" icon="eye" wire:click="previewWaiver" wire:loading.attr="disabled" wire:target="previewWaiver">{{ __('finance.waivers.preview') }}</x-hc.button>
                <x-hc.button type="submit" icon="check" wire:loading.attr="disabled" wire:target="applyWaiver" wire:confirm="{{ __('finance.waivers.apply_confirm') }}" :disabled="$summary === [] || ($summary['installments'] ?? 0) === 0">{{ __('finance.waivers.apply') }}</x-hc.button>
            </div>
        </form>
    </x-hc.card>

    <x-hc.card :title="__('finance.waivers.history')" :flush="true">
        @if($history->isEmpty())
            <x-hc.empty :title="__('finance.waivers.history_none')" icon="calendar"/>
        @else
        <div class="hc-table-wrap">
            <table class="hc-table stack">
                <thead><tr><th>{{ __('finance.waivers.city') }}</th><th>{{ __('finance.waivers.scope') }}</th><th>{{ __('finance.waivers.from') }}</th><th>{{ __('finance.waivers.reason') }}</th><th></th><th></th></tr></thead>
                <tbody>
                @foreach($history as $w)
                    <tr wire:key="w-{{ $w->id }}">
                        <td data-label="{{ __('finance.waivers.city') }}">{{ $label($w, 'city_ar', 'city_en') }}</td>
                        <td data-label="{{ __('finance.waivers.scope') }}">{{ __('finance.waivers.scopes.'.$w->scope) }}</td>
                        <td data-label="{{ __('finance.waivers.from') }}" class="num">{{ $day($w->period_from) }} → {{ $day($w->period_to) }}</td>
                        <td data-label="{{ __('finance.waivers.reason') }}">{{ $w->reason }}<p class="hc-hint" style="margin:2px 0 0">{{ __('finance.waivers.touched', ['projects' => $w->projects, 'installments' => $w->waived]) }}</p></td>
                        <td>@if($w->reverted_at)<x-hc.badge>{{ __('finance.waivers.reverted') }}</x-hc.badge>@else<x-hc.badge tone="ok">{{ __('finance.waivers.applied') }}</x-hc.badge>@endif</td>
                        <td class="full">
                            @unless($w->reverted_at)
                            <div class="hc-fin-wh">
                                <x-hc.button variant="secondary" size="sm" icon="download" :href="route('waivers.export', ['locale' => app()->getLocale(), 'waiver' => $w->id])">{{ __('finance.waivers.export') }}</x-hc.button>
                                <input class="hc-input ltr" type="email" placeholder="it@…" aria-label="{{ __('finance.waivers.email') }}" wire:model="emails.{{ $w->id }}" value="{{ $w->notify_email }}">
                                <x-hc.button variant="secondary" size="sm" icon="mail" wire:click="sendWaiver({{ $w->id }})" wire:loading.attr="disabled" wire:target="sendWaiver({{ $w->id }})">{{ __('finance.waivers.send') }}</x-hc.button>
                                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="revertWaiver({{ $w->id }})" wire:confirm="{{ __('finance.waivers.revert_confirm') }}">{{ __('finance.waivers.revert') }}</x-hc.button>
                            </div>
                            @if($w->notified_at)<p class="hc-hint" style="margin:4px 0 0">{{ __('finance.waivers.sent_at', ['date' => $day($w->notified_at)]) }} · <span class="ltr">{{ $w->notify_email }}</span></p>@endif
                            @endunless
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
        <p class="hc-hint" style="margin:0;padding:12px 16px">{{ __('finance.waivers.no_phones') }}</p>
    </x-hc.card>
</div>
