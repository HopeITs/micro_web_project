{{--
    X16 «تقريري» (App\Livewire\MyReport): 2. arrange the results the person collected with «+ إلى التقرير», 3. title and download.
    One primary button (PDF). Every change is saved at once; the full editor opens the same saved report.
--}}
@php($locale = app()->getLocale())
<div class="hc-basket">
    <div class="hc-basket-top">
        <a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('analyze', ['locale' => $locale]) }}" data-basket-back><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>{{ __('basket.back') }}</a>
        @if($reportId !== null)
            <a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('reports.documents', ['locale' => $locale, 'r' => $reportId]) }}" data-full-editor><x-hc.icon name="edit" :size="16"/>{{ __('basket.full_editor') }}</a>
        @endif
    </div>
    <h1 class="hc-basket-h1">{{ __('basket.mine') }}</h1>

    @if($error)
        <x-hc.alert type="danger" wire:key="basket-error">{{ $error }}</x-hc.alert>
    @endif

    @if($results === [])
        <x-hc.empty :title="__('basket.empty_title')" icon="file">{{ __('basket.empty_text') }}</x-hc.empty>
    @else
        <x-hc.card :title="'1. '.__('basket.step_arrange')" :subtitle="__('basket.arrange_hint')">
            <ol class="hc-basket-list" x-data="basketSort" data-basket-list>
                @foreach($results as $n => $r)
                    <li class="hc-basket-item" wire:key="basket-{{ $reportId }}-{{ $r['page'] }}-{{ md5($r['title'].$r['kind']) }}" data-key="{{ $r['page'] }}">
                        <div class="hc-basket-row">
                            <span class="hc-basket-handle" title="{{ __('basket.drag') }}" aria-hidden="true">⋮⋮</span>
                            <span class="hc-basket-n">{{ $n + 1 }}</span>
                            <div class="hc-basket-name">
                                <strong>{{ $r['title'] }}</strong>
                                @if($r['source'] !== '')<small class="hc-hint">{{ $r['source'] }}</small>@endif
                            </div>
                            <div class="hc-basket-move">
                                <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="move({{ $r['page'] }}, -1)" @disabled($n === 0)
                                        aria-label="{{ __('basket.up') }} — {{ __('basket.item_of', ['n' => $n + 1, 'count' => count($results)]) }}" data-basket-up>▲</button>
                                <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="move({{ $r['page'] }}, 1)" @disabled($n === count($results) - 1)
                                        aria-label="{{ __('basket.down') }} — {{ __('basket.item_of', ['n' => $n + 1, 'count' => count($results)]) }}" data-basket-down>▼</button>
                                <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="remove({{ $r['page'] }})" data-basket-remove
                                        aria-label="{{ __('basket.remove') }} — {{ $r['title'] }}"><x-hc.icon name="x" :size="16"/></button>
                            </div>
                        </div>
                        <div class="hc-basket-opts">
                            <div class="hc-chips" role="group" aria-label="{{ __('basket.show_as') }}">
                                @foreach(\App\Services\Reports\Saved\ReportBasket::KINDS as $kind)
                                    <button type="button" class="hc-chip" aria-pressed="{{ $kind === $r['kind'] ? 'true' : 'false' }}"
                                            @if($kind !== $r['kind']) wire:click="setKind({{ $r['page'] }}, '{{ $kind }}')" @endif data-kind="{{ $kind }}">
                                        {{ $kind === 'number' ? __('basket.number') : __('reports_page.kind.'.$kind) }}
                                    </button>
                                @endforeach
                            </div>
                            <label class="hc-basket-comment">
                                <span class="sr-only">{{ __('basket.comment') }}</span>
                                <input type="text" class="hc-input" maxlength="{{ \App\Services\Reports\Saved\ReportBasket::MAX_COMMENT }}" value="{{ $r['comment'] }}"
                                       placeholder="{{ __('basket.comment') }} — {{ __('basket.comment_placeholder') }}"
                                       x-on:change="$wire.setComment({{ $r['page'] }}, $event.target.value)" x-on:keydown.enter.prevent="$event.target.blur()" data-basket-comment>
                            </label>
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-hc.card>

        <x-hc.card :title="'2. '.__('basket.step_download')" :subtitle="__('basket.auto')">
            <label class="hc-basket-title">
                <span>{{ __('basket.title') }}</span>
                <input type="text" class="hc-input" wire:model.live.blur="title" maxlength="{{ \App\Services\Reports\Saved\ReportStore::MAX_NAME }}" data-basket-title>
            </label>
            @if($export)
                <div class="hc-basket-files" data-basket-files>
                    <a class="hc-btn hc-btn-primary" target="_blank" rel="noopener" href="{{ route('reports.saved.document', ['locale' => $locale, 'report' => $reportId, 'format' => 'print']) }}" data-format="print"><x-hc.icon name="printer" :size="18"/>{{ __('basket.pdf') }}</a>
                    <a class="hc-btn hc-btn-secondary" href="{{ route('reports.saved.document', ['locale' => $locale, 'report' => $reportId, 'format' => 'docx']) }}" data-format="docx"><x-hc.icon name="download" :size="18"/>{{ __('basket.docx') }}</a>
                    <a class="hc-btn hc-btn-secondary" href="{{ route('reports.saved.document', ['locale' => $locale, 'report' => $reportId, 'format' => 'pptx']) }}" data-format="pptx"><x-hc.icon name="download" :size="18"/>{{ __('basket.pptx') }}</a>
                </div>
            @else
                <x-hc.alert type="warning">{{ __('basket.no_export') }}</x-hc.alert>
            @endif
        </x-hc.card>

        <p class="hc-basket-new">
            <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="startNew" wire:confirm="{{ __('basket.start_new_hint') }}" data-basket-new><x-hc.icon name="plus" :size="16"/>{{ __('basket.start_new') }}</button>
        </p>
    @endif
</div>
