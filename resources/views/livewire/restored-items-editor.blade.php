{{--
    X14 one editor in the look of X17.5 for its three pages: adding recovered materials (project first, then one sheet-like row per material),
    the record of one material, and selling / handing over / destroying several at once. Each part that saves has its own x-data="formPage()"
    and its own "saved" event, so saving one never forgets what was typed in another. RestoredItemsService rechecks every write.
--}}
@php
    $item = $panel['item'] ?? null;
    $headProject = $item !== null ? $panel['source_project']->id : $projectId;
    $headTitle = $item?->item_name ?? __($batch->isNotEmpty() ? 'restored_editor.dispose' : 'restored.add');
@endphp
<div class="fm-form ri-editor">
    <x-form.head :title="$headTitle" :project="$headProject">
        @if($project)<x-hc.button type="button" variant="ghost" size="sm" wire:click="changeProject">{{ __('restored_editor.change_project') }}</x-hc.button>@endif
    </x-form.head>
    @if($notice)<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @if($errors->any())<x-hc.alert type="danger"><ul>@foreach(array_unique($errors->all()) as $error)<li>{{ $error }}</li>@endforeach</ul></x-hc.alert>@endif

    @if(!$panel && $batch->isEmpty())
        @include('restored-items.recovery-form')
    @else
        @if($panel)
            @php($en = app()->isLocale('en'))
            <section class="hc-card fm-section" aria-labelledby="ri-item-title">
                <h2 id="ri-item-title">{{ __('restored.details') }}</h2>
                <dl class="fm-figures">
                    <div><dt>{{ __('restored_editor.available') }}</dt><dd class="num">{{ $panel['balance'] }} / {{ $item->quantity }}</dd></div>
                    <div><dt>{{ __('restored_editor.category') }}</dt><dd>{{ $en && $item->category_en ? $item->category_en : ($item->category_ar ?? '—') }}</dd></div>
                    <div><dt>{{ __('restored_editor.purchase_price') }}</dt><dd class="num"><bdi>{{ $item->purchase_price ?? '—' }} {{ $item->purchase_currency }}</bdi></dd></div>
                    <div><dt>{{ __('restored_editor.invoice_number') }}</dt><dd><bdi>{{ $item->invoice_number ?? '—' }}</bdi> · <span class="num">{{ $item->invoice_date ?: '—' }}</span></dd></div>
                </dl>
                <dl class="fm-facts">
                    <div><dt>{{ __('restored_editor.new_price') }}</dt><dd class="num"><bdi>{{ $item->current_new_price ?? '—' }} {{ $item->current_new_price !== null ? $item->currency : '' }}</bdi></dd></div>
                    <div><dt>{{ __('restored_editor.used_price') }}</dt><dd class="num"><bdi>{{ $item->current_used_price ?? '—' }} {{ $item->current_used_price !== null ? $item->currency : '' }}</bdi></dd></div>
                    <div class="is-wide"><dt>{{ __('restored_editor.description') }}</dt><dd dir="auto">{{ $item->description ?: '—' }}</dd></div>
                </dl>
                @if($item->source_disposition_id)<p class="hc-hint">{{ __('restored_editor.rerecovered') }}</p>@endif
                @if($panel['previous_item_id'])<p><a class="hc-pf-link" href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $panel['previous_item_id']]) }}">{{ __('restored_editor.previous_lot') }} · {{ $panel['previous_project']->number ?? '' }}</a></p>@endif
                @if($panel['canManage'])
                    <div x-data="formPage()" x-on:valuation-saved.window="touched = false">
                        <x-form.fold wire:key="valuation-fold" :title="__('restored_editor.valuation_title')" :open="$errors->has('fields.*')">
                            <form wire:submit="saveValuation" class="fm-main">
                                @include('restored-items.valuation-fields', ['path' => 'valuation', 'errorPath' => 'fields'])
                                <div class="fm-inline">
                                    <x-hc.button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="saveValuation">{{ __('restored_editor.save_valuation') }}</x-hc.button>
                                    <span class="fm-state" x-show="touched" x-cloak role="status"><span class="is-open"><i></i>{{ __('forms.page.unsaved') }}</span></span>
                                </div>
                            </form>
                        </x-form.fold>
                    </div>
                @endif
            </section>

            <section class="hc-card fm-section" aria-labelledby="ri-history-title">
                <h2 id="ri-history-title">{{ __('restored_editor.history') }}</h2>
                @if(count($panel['dispositions']) === 0)
                    <p class="muted">—</p>
                @else
                <div class="hc-table-wrap"><table class="hc-table stack fm-table fm-read-table" data-smart="off">
                    <thead><tr><th>{{ __('restored_editor.date') }}</th><th>{{ __('restored_editor.kind') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.recipient') }}</th><th>{{ __('restored_editor.amount') }}</th></tr></thead>
                    <tbody>
                    @foreach($panel['dispositions'] as $movement)
                        <tr wire:key="movement-{{ $movement->id }}">
                            <td class="num" data-label="{{ __('restored_editor.date') }}">{{ $movement->occurred_on ?? '—' }}</td>
                            <td data-label="{{ __('restored_editor.kind') }}">{{ __('restored_editor.'.$movement->kind) }}</td>
                            <td class="num" data-label="{{ __('restored_editor.quantity') }}">{{ $movement->quantity }}</td>
                            <td class="fm-wide" data-label="{{ __('restored_editor.recipient') }}">@if($movement->target_project){{ $movement->target_city_code }}-{{ $movement->target_project_number }} · {{ $movement->target_beneficiary }}@else{{ $movement->recipient_name ?? '—' }}@endif</td>
                            <td class="num" data-label="{{ __('restored_editor.amount') }}"><bdi>{{ $movement->amount ?? '—' }} {{ $movement->currency }}</bdi></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @endif
                @if(count($panel['returned_lots']) > 0)
                <ul class="fm-lines">
                    @foreach($panel['returned_lots'] as $returned)<li><a class="hc-pf-link" href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $returned->id]) }}">{{ __('restored_editor.next_lot') }} · {{ $returned->source_city_code }}-{{ $returned->source_project_number }} · {{ $returned->quantity }} · {{ $returned->recovered_on ?? '—' }}</a></li>@endforeach
                </ul>
                @endif
            </section>
        @endif

        @if(($panel && $panel['canManage'] && $panel['balance'] > 0) || $batch->isNotEmpty())
            <div x-data="formPage()" x-on:disposition-saved.window="touched = false">
            <form wire:submit="saveDisposition" class="fm-with-bar">
                <section class="hc-card fm-section" aria-labelledby="ri-dispose-title">
                    <h2 id="ri-dispose-title">{{ __('restored_editor.dispose') }}</h2>
                    <div class="fm-grid">
                        <x-form.field size="s" :label="__('restored_editor.kind')" for="disposition.kind" :error="$errors->first('rows.*.kind')"><select id="disposition.kind" class="hc-select" wire:model.live="disposition.kind">@foreach(['sale','free','destroy'] as $kind)<option value="{{ $kind }}">{{ __('restored_editor.'.$kind) }}</option>@endforeach</select></x-form.field>
                        <x-form.field size="s" :label="__('restored_editor.date')" for="disposition.occurred_on" :error="$errors->first('rows.*.occurred_on')"><input id="disposition.occurred_on" class="hc-input" type="date" wire:model="disposition.occurred_on"></x-form.field>
                        @if($disposition['kind'] === 'sale')<x-form.field size="s" :label="__('restored_editor.currency')" for="disposition.currency" :error="$errors->first('rows.*.currency')"><select id="disposition.currency" class="hc-select" wire:model="disposition.currency"><option value="SYP">SYP</option><option value="USD">USD</option></select></x-form.field>@endif
                        @if($disposition['kind'] !== 'destroy')
                            <div class="fm-w ri-target">
                                @if($targetProjectId)
                                    <div class="ri-selected-project"><p><span class="hc-label">{{ __('restored_editor.target_project') }}</span> <strong class="ltr">{{ $targetLabel }}</strong></p><x-hc.button type="button" variant="ghost" size="sm" wire:click="clearTarget" data-changes>{{ __('restored_editor.change_project') }}</x-hc.button></div>
                                @else
                                    <div class="fm-pick" data-form-skip>
                                        <x-hc.field :label="__('restored_editor.target_project')" for="targetSearch" :error="$errors->first('rows.*.target_project_id')"><input class="hc-input" id="targetSearch" wire:model.live.debounce.300ms="targetSearch" autocomplete="off"></x-hc.field>
                                    </div>
                                    @if($targetResults !== [])<div class="ri-project-results">@foreach($targetResults as $result)<button type="button" class="ri-project-option" data-changes wire:click="chooseTarget({{ $result['project'] }})"><strong>{{ $result['title'] }}</strong><small>{{ $result['meta'] }}</small></button>@endforeach</div>@endif
                                @endif
                            </div>
                            @if(!$targetProjectId)<x-form.field size="l" :label="__('restored_editor.recipient')" for="disposition.recipient_name" :error="$errors->first('rows.*.recipient_name')"><input id="disposition.recipient_name" class="hc-input" wire:model="disposition.recipient_name"></x-form.field>@endif
                        @endif
                    </div>
                    <div class="ri-dispose-list">
                    @foreach($panel ? [$panel] : $batch as $entry)
                        @php($lotId = $entry['item']->id)
                        <div class="ri-dispose-material" wire:key="lot-{{ $lotId }}">
                            <p><strong>{{ $entry['item']->item_name }}</strong><small>{{ __('restored_editor.available') }} {{ $entry['balance'] }}</small></p>
                            <x-hc.field :label="__('restored_editor.quantity')" :for="'quantities.'.$lotId.'.quantity'" :error="$errors->first('rows.'.$loop->index.'.quantity')"><input id="quantities.{{ $lotId }}.quantity" class="hc-input" inputmode="numeric" wire:model="quantities.{{ $lotId }}.quantity"></x-hc.field>
                            @if($disposition['kind'] === 'sale')<x-hc.field :label="__('restored_editor.amount')" :for="'quantities.'.$lotId.'.amount'" :error="$errors->first('rows.'.$loop->index.'.amount')"><input id="quantities.{{ $lotId }}.amount" class="hc-input" inputmode="decimal" wire:model="quantities.{{ $lotId }}.amount"></x-hc.field>@endif
                        </div>
                    @endforeach
                    </div>
                    <div class="fm-grid">
                        <x-form.field size="l" :label="__('restored_editor.notes')" for="disposition.notes" :error="$errors->first('rows.*.notes')"><textarea id="disposition.notes" class="hc-textarea" wire:model="disposition.notes" rows="2"></textarea></x-form.field>
                    </div>
                </section>
                <x-form.bar>
                    <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveDisposition" :wire:confirm="__('restored_editor.confirm_dispose')">{{ __('restored_editor.save_disposition') }}</x-hc.button>
                </x-form.bar>
            </form>
            </div>
        @endif
    @endif
</div>
