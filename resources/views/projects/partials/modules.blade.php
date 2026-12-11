{{--
    One kind of control for every section of a project (owner, 11 Dec 2026): a card. A card of another page is a link, a card of this
    page (overview, state and tasks, attachments, papers, website story) opens its panel below and stays marked. Cards of the current
    stage come first and carry their live lines; each group has its own tint: money, field work, assessment, files, website.
--}}
@php
    $groupOf = ['finance' => 'money', 'purchasing' => 'money', 'visits' => 'field', 'special-cases' => 'field', 'checklist' => 'assess', 'strength' => 'assess',
        'executive' => 'files', 'annex' => 'files', 'attachments' => 'files', 'papers' => 'files', 'overview' => 'core', 'progress' => 'core', 'story' => 'web'];
    $tabIcon = ['overview' => 'home', 'progress' => 'route', 'attachments' => 'folder', 'papers' => 'printer', 'story' => 'globe'];
    $modules = collect($page['modules'])->keyBy('key');
    $cards = [];
    $add = function (string $key, bool $big) use (&$cards, $modules, $page, $groupOf, $tabIcon) {
        if ($modules->has($key)) {
            $m = $modules[$key];
            $cards[] = ['kind' => 'link', 'key' => $key, 'icon' => $m['icon'], 'label' => $m['label'], 'url' => $m['url'], 'lines' => $big ? $m['lines'] : array_slice($m['lines'], 0, 1),
                'percent' => $big ? $m['percent'] : null, 'alert' => $m['alert'], 'group' => $groupOf[$key] ?? 'files', 'big' => $big];
        } elseif (in_array($key, $page['tabs'], true)) {
            $cards[] = ['kind' => 'tab', 'key' => $key, 'icon' => $tabIcon[$key], 'label' => __('project_page.tabs.'.$key), 'url' => null, 'lines' => [],
                'percent' => null, 'alert' => false, 'group' => $groupOf[$key], 'big' => false];
        }
    };
    foreach ($page['focus'] as $key) { $add($key, true); }
    foreach (['overview', 'progress'] as $key) { $add($key, false); }
    foreach ($modules->keys()->diff($page['focus']) as $key) { $add($key, false); }
    foreach (['attachments', 'papers', 'story'] as $key) { $add($key, false); }
@endphp
@if($cards !== [])
<nav class="hc-pj-cards" aria-label="{{ __('project_page.modules') }}">
    <ul>
        @foreach($cards as $i => $card)
            <li @class(['is-big' => $card['big']]) style="--i: {{ $i }}">
                @if($card['kind'] === 'link')
                    <a class="hc-pj-card g-{{ $card['group'] }} @if($card['alert']) is-alert @endif" href="{{ $card['url'] }}" data-module="{{ $card['key'] }}">
                @else
                    <button type="button" class="hc-pj-card g-{{ $card['group'] }}" id="pj-tab-{{ $card['key'] }}" data-tab="{{ $card['key'] }}" aria-controls="pj-panel-{{ $card['key'] }}"
                        aria-pressed="{{ $card['key'] === 'overview' ? 'true' : 'false' }}" :aria-pressed="tab === '{{ $card['key'] }}'" @click="open('{{ $card['key'] }}')">
                @endif
                    <span class="hc-pj-card-icon"><x-hc.icon :name="$card['icon']" :size="20"/></span>
                    <span class="hc-pj-card-text">
                        <strong>{{ $card['label'] }}
                            @if($card['alert'])<span class="hc-pj-tile-flag" title="{{ __('project_page.needs_attention') }}"><x-hc.icon name="warning" :size="15"/><span class="sr-only">{{ __('project_page.needs_attention') }}</span></span>@endif
                            @if($card['key'] === 'attachments')<span class="hc-pj-count num" x-data="{ total: {{ $page['files']['visible'] }} }" @attachments-changed.window="total = $event.detail.visible" x-text="total">{{ $page['files']['visible'] }}</span>@endif
                        </strong>
                        @foreach($card['lines'] as $line)<small>{{ $line }}</small>@endforeach
                        @if($card['percent'] !== null)<span class="hc-progress" aria-hidden="true"><span style="width: {{ $card['percent'] }}%"></span></span>@endif
                    </span>
                @if($card['kind'] === 'link')</a>@else</button>@endif
            </li>
        @endforeach
    </ul>
</nav>
@endif
