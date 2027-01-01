{{-- The staff guide (owner, 1 January 2027): short, everything visible at once, a small drawing beside each point (components/guide/pic). $screens = StaffGuide::screens(). --}}
@php($try = __('guide.try'))
<div class="gd">
    <header class="gd-head">
        <h1>{{ __('guide.title') }}</h1>
        <p>{{ __('guide.lead') }}</p>
    </header>

    <section class="gd-tasks">
        @foreach(__('guide.tasks') as $key => [$title, $old, $now])
            <article class="gd-task" data-guide-task="{{ $key }}">
                <h2>{{ $title }}</h2>
                @foreach(['old' => $old, 'new' => $now] as $side => $steps)
                    <div class="gd-side is-{{ $side }}">
                        <x-guide.pic :name="$key.'-'.$side"/>
                        <div>
                            <strong>{{ __($side === 'old' ? 'guide.old' : 'guide.now') }}</strong>
                            <ol>@foreach($steps as $step)<li>{{ $step }}</li>@endforeach</ol>
                        </div>
                    </div>
                @endforeach
            </article>
        @endforeach
    </section>

    <section>
        <h2 class="gd-h">{{ __('guide.new_title') }}</h2>
        <p class="gd-sub">{{ __('guide.new_lead') }}</p>
        <ul class="gd-cards">
            @foreach(__('guide.new') as $key => [$title, $text])
                <li><x-guide.pic :name="$key"/><div><h3>{{ $title }}</h3><p>{{ $text }}</p></div></li>
            @endforeach
        </ul>
    </section>

    <section>
        <h2 class="gd-h">{{ __('guide.wider_title') }}</h2>
        <p class="gd-sub">{{ __('guide.wider_lead') }}</p>
        <ul class="gd-cards">
            @foreach(__('guide.wider') as $key => [$title, $was, $now])
                <li><x-guide.pic :name="$key"/><div><h3>{{ $title }}</h3><p class="gd-was"><span class="sr-only">{{ __('guide.old') }}: </span>{{ $was }}</p><p><span class="sr-only">{{ __('guide.now') }}: </span>{{ $now }}</p></div></li>
            @endforeach
        </ul>
        <p class="gd-both"><strong>{{ __('guide.both') }}</strong>@foreach(__('guide.both_list') as $item)<span>{{ $item }}</span>@endforeach</p>
    </section>

    <section x-data="{
            q: @js($try['start']), words: @js($try['words']), rows: @js($try['rows']), picked: [], did: false,
            fold(s) { return s.toLowerCase().replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي') },
            get conditions() {
                const q = this.fold(this.q), out = [];
                this.words.forEach((w, i) => { const hit = w.values.filter(v => q.includes(this.fold(v[1]))).map(v => v[0]); if (hit.length) out.push({ name: w.name, at: i === 0 ? 4 : 3, hit }) });
                return out;
            },
            get shown() {
                const c = this.conditions, q = this.fold(this.q.trim());
                return this.rows.filter(r => c.length ? c.every(x => x.hit.includes(r[x.at])) : !q || this.fold(r.slice(0, 5).join(' ')).includes(q));
            },
            get heard() { return this.conditions.map(c => c.name + ': ' + c.hit.join(@js($try['or']))).join(@js($try['and'])) },
            ask(text) { this.q = text; this.fresh() },
            fresh() { this.did = false; this.picked = this.picked.filter(id => this.shown.some(r => r[0] === id)) },
         }">
        <h2 class="gd-h">{{ __('guide.try_title') }}</h2>
        <p class="gd-sub">{{ __('guide.try_lead') }}</p>
        <div class="gd-try">
            <div class="gd-try-top">
                <input class="gd-field" type="search" id="guide-try" x-model="q" @input="fresh()" aria-label="{{ $try['label'] }}" placeholder="{{ $try['label'] }}" autocomplete="off">
                <div class="gd-chips">@foreach($try['examples'] as $example)<button type="button" @click="ask(@js($example))">{{ $example }}</button>@endforeach</div>
                <p class="gd-heard" aria-live="polite"><span x-show="heard">{{ $try['got'] }} <strong x-text="heard"></strong></span><span x-show="! heard && q.trim()" x-cloak>{{ $try['plain'] }}</span><span x-show="! q.trim()" x-cloak>{{ $try['empty'] }}</span></p>
            </div>
            <div class="gd-bar" :class="{ 'is-on': picked.length }" aria-live="polite">
                <span x-show="! picked.length && shown.length">{{ $try['results'] }} <span x-text="shown.length"></span>{{ $try['and'] }}{{ $try['pick'] }}</span>
                <span x-show="! shown.length" x-cloak>{{ $try['none'] }}</span>
                <strong x-show="picked.length" x-cloak>{{ $try['picked'] }} <span x-text="picked.length"></span></strong>
                <button type="button" x-show="picked.length" x-cloak @click="did = true">{{ $try['excel'] }}</button>
                <button type="button" x-show="picked.length" x-cloak @click="did = true">{{ $try['report'] }}</button>
                <button type="button" x-show="picked.length" x-cloak @click="picked = []; did = false">{{ $try['clear'] }}</button>
                <span x-show="did && picked.length" x-cloak>{{ $try['did'] }}</span>
            </div>
            <template x-for="r in shown" :key="r[0]">
                <label class="gd-row"><input type="checkbox" :value="r[0]" x-model="picked" @change="did = false"><span><span x-text="r[1]"></span><small><bdi x-text="r[0]"></bdi> · <span x-text="r[2]"></span> · <span x-text="r[3]"></span></small></span><em :class="'is-' + r[5]" x-text="r[4]"></em></label>
            </template>
        </div>
    </section>

    @if($screens)
    <section x-data="{ w: '', screens: @js(array_map(fn ($s) => mb_strtolower($s['old'].' '.$s['label'].' '.$s['words']), $screens)),
            fold(s) { return s.toLowerCase().trim().replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي') },
            has(i) { return this.fold(this.screens[i]).includes(this.fold(this.w)) } }">
        <h2 class="gd-h">{{ __('guide.where_title') }}</h2>
        <p class="gd-sub">{{ __('guide.where_lead') }}</p>
        <input class="gd-field" type="search" id="guide-where" x-model="w" aria-label="{{ __('guide.where_label') }}" placeholder="{{ __('guide.where_hint') }}" autocomplete="off">
        <ul class="gd-where">
            @foreach($screens as $i => $screen)
                <li x-show="has({{ $i }})"><a href="{{ $screen['url'] }}"><x-hc.icon :name="$screen['icon']" :size="22"/><span><bdi>{{ $screen['old'] }}</bdi><strong>{{ $screen['label'] }}</strong></span></a></li>
            @endforeach
        </ul>
        <p class="gd-sub" x-show="! screens.some((s, i) => has(i))" x-cloak>{{ __('guide.where_none') }}</p>
    </section>
    @endif

    <section>
        <h2 class="gd-h">{{ __('guide.places_title') }}</h2>
        <ul class="gd-cards is-four">
            @foreach(__('guide.places') as $key => [$title, $text])
                <li><x-guide.pic :name="$key"/><div><h3>{{ $title }}</h3><p>{{ $text }}</p></div></li>
            @endforeach
        </ul>
    </section>
</div>
