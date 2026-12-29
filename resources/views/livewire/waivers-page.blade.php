{{--
    X17.3.2: the waivers in the new list look (<x-list.plain>). "New waiver" opens the form in a window (the same fields and checks); the reason of a
    row (the whole card on a phone) opens the window of its waiver: Excel, e-mail to IT, undo.
--}}
@php
    $label = fn ($row, $ar = 'name_ar', $enName = 'name_en') => $en && ($row->{$enName} ?? null) ? $row->{$enName} : $row->{$ar};
    $money = fn ($v) => number_format((float) $v, str_contains((string) $v, '.') && (float) $v != (int) $v ? 2 : 0);
    $one = fn (string $words) => "\u{2068}".$words."\u{2069}"; // a date beside a word keeps its place in Arabic
    $columns = ['reason' => ['label' => __('finance.waivers.reason'), 'kind' => 'text'], 'city' => ['label' => __('finance.waivers.city'), 'kind' => 'text'], 'scope' => ['label' => __('finance.waivers.scope')],
        'from' => ['label' => __('finance.waivers.from'), 'kind' => 'date'], 'to' => ['label' => __('finance.waivers.to'), 'kind' => 'date'],
        'projects' => ['label' => __('finance.waivers.projects_col'), 'kind' => 'number'], 'installments' => ['label' => __('finance.waivers.count_col'), 'kind' => 'number'], 'state' => ['label' => __('finance.waivers.state')]];
    $total = count($history);
    $bar = ['id' => 'waivers', 'search' => '', 'placeholder' => '', 'chips' => [], 'cities' => [], 'chosen_cities' => [], 'tabs' => [], 'can_export' => false];
@endphp
<div class="mo-page">
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif

    {{-- The history holds the latest 50, as before: the title says so when it is full. --}}
    <x-list.plain :bar="$bar" :conditions="false" :search-model="null" :all="__('finance.waivers.title')" :noun="__('finance.waivers.title')" :total="$total"
        :count="$total >= 50 ? __('finance.waivers.latest', ['count' => $total]) : trans_choice('finance.waivers.count', $total, ['count' => $total])"
        :columns="$columns" :sort="ltrim($sort, '-')" :dir="str_starts_with($sort, '-') ? 'desc' : 'asc'" table="mo-table" empty-icon="calendar" :empty-title="__('finance.waivers.history_none')">
        <x-slot:actions><x-hc.button size="sm" icon="plus" wire:click="openForm" aria-haspopup="dialog" data-waiver-add><span>{{ __('finance.waivers.new') }}</span></x-hc.button></x-slot:actions>
        <x-slot:last><th scope="col"><span class="sr-only">{{ __('finance.waivers.next') }}</span></th></x-slot:last>

        <tbody>
        @foreach($history as $w)
            @php($cell = $w->reverted_at ? ['text' => __('finance.waivers.reverted'), 'tone' => null, 'icon' => 'return'] : ['text' => __('finance.waivers.applied'), 'tone' => null, 'icon' => 'check'])
            <tr wire:key="w-{{ $w->id }}">
                <td class="is-title" data-label="{{ $columns['reason']['label'] }}">
                    <button type="button" class="row-link" wire:click="openWaiver({{ $w->id }})" title="{{ $w->reason }}" aria-haspopup="dialog" data-waiver-open><span>{{ $w->reason }}</span></button>
                    <x-list.phone-card :words="[$label($w, 'city_ar', 'city_en'), $one($day($w->period_from))]" click="openWaiver({{ $w->id }})"/>
                </td>
                <td data-label="{{ $columns['city']['label'] }}">{{ $label($w, 'city_ar', 'city_en') }}</td>
                <td data-label="{{ $columns['scope']['label'] }}"><span class="hc-l-text">{{ __('finance.waivers.scopes.'.$w->scope) }}</span></td>
                <td data-label="{{ $columns['from']['label'] }}"><span class="ltr num mo-date">{{ $day($w->period_from) }}</span></td>
                <td data-label="{{ $columns['to']['label'] }}"><span class="ltr num mo-date">{{ $day($w->period_to) }}</span></td>
                <td class="num" data-label="{{ $columns['projects']['label'] }}">{{ $w->projects }}</td>
                <td class="num" data-label="{{ $columns['installments']['label'] }}">{{ $w->waived }}</td>
                <td class="is-state" data-label="{{ $columns['state']['label'] }}"><x-list.row-state :cell="$cell"/>
                    @if(! $w->reverted_at && $w->notified_at)<span class="mo-sub" title="{{ $w->notify_email }}">{{ __('finance.waivers.sent_at', ['date' => $day($w->notified_at)]) }}</span>@endif</td>
                <td class="mo-act">@if(! $w->reverted_at && ! $w->notified_at)<x-hc.button size="sm" variant="secondary" wire:click="openWaiver({{ $w->id }})" data-waiver-send>{{ __('finance.waivers.send') }}</x-hc.button>@endif</td>
            </tr>
        @endforeach
        </tbody>

        <x-slot:foot><div class="mo-notes"><p class="hc-l-note">{{ __('finance.waivers.intro') }}</p><p class="hc-l-note">{{ __('finance.waivers.no_phones') }}</p></div></x-slot:foot>
    </x-list.plain>

    @if($adding)
        <x-hc.drawer class="mo-window" id="waiver-new" :title="__('finance.waivers.new')" close="closeWindows">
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
        </x-hc.drawer>
    @endif

    @if($waiver !== null)
        <x-hc.drawer class="mo-window" id="waiver-open" :title="$waiver->reason" close="closeWindows">
            <div class="hc-agenda-decision" data-waiver-window>
                @if($errors->has('waiver'))<x-hc.alert type="danger">{{ $errors->first('waiver') }}</x-hc.alert>@endif
                <dl class="mo-facts">
                    <dt>{{ __('finance.waivers.state') }}</dt><dd>{{ __($waiver->reverted_at ? 'finance.waivers.reverted' : 'finance.waivers.applied') }}</dd>
                    <dt>{{ __('finance.waivers.city') }}</dt><dd>{{ $label($waiver, 'city_ar', 'city_en') }}</dd>
                    <dt>{{ __('finance.waivers.scope') }}</dt><dd>{{ __('finance.waivers.scopes.'.$waiver->scope) }}</dd>
                    <dt>{{ __('finance.waivers.from') }}</dt><dd><span class="ltr num">{{ $day($waiver->period_from) }}</span></dd>
                    <dt>{{ __('finance.waivers.to') }}</dt><dd><span class="ltr num">{{ $day($waiver->period_to) }}</span></dd>
                    <dt>{{ __('finance.waivers.count_col') }}</dt><dd>{{ __('finance.waivers.touched', ['projects' => $waiver->projects, 'installments' => $waiver->waived]) }}</dd>
                    @if($waiver->notified_at)<dt>{{ __('finance.waivers.sent') }}</dt><dd><span class="ltr num">{{ $day($waiver->notified_at) }}</span> · <span class="ltr" dir="ltr">{{ $waiver->notify_email }}</span></dd>@endif
                </dl>
                @unless($waiver->reverted_at)
                    <div class="mo-send">
                        <x-hc.field :label="__('finance.waivers.email')" for="w-mail" :error="$errors->first('email')"><input class="hc-input ltr" type="email" id="w-mail" placeholder="it@…" wire:model="emails.{{ $waiver->id }}" autocomplete="off"></x-hc.field>
                        <x-hc.button icon="mail" wire:click="sendWaiver({{ $waiver->id }})" wire:loading.attr="disabled" wire:target="sendWaiver">{{ __('finance.waivers.send') }}</x-hc.button>
                    </div>
                @endunless
            </div>
            @unless($waiver->reverted_at)
                <x-slot:footer>
                    <x-hc.button variant="secondary" icon="download" :href="route('waivers.export', ['locale' => app()->getLocale(), 'waiver' => $waiver->id])">{{ __('finance.waivers.export') }}</x-hc.button>
                    <x-hc.button variant="ghost" icon="x" wire:click="revertWaiver({{ $waiver->id }})" wire:confirm="{{ __('finance.waivers.revert_confirm') }}" data-waiver-revert>{{ __('finance.waivers.revert') }}</x-hc.button>
                </x-slot:footer>
            @endunless
        </x-hc.drawer>
    @endif
</div>
