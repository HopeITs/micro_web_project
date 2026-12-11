<x-layouts.hc :title="__('map.title')">
    <x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/>
    <div class="hc-page-head"><div><h1>{{ __('map.title') }}</h1></div></div>
    @if($points === null)
        <x-hc.alert type="warning">{{ __('map.unavailable') }}</x-hc.alert>
    @else
        <link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}">
        <form id="map-search" role="search" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-block-end:8px">
            <input class="hc-input" id="map-text" type="search" dir="auto" style="flex:1 1 240px" placeholder="{{ __('map.search_hint') }}" aria-label="{{ __('map.search') }}" autocomplete="off">
            @foreach(['city', 'state', 'donor', 'category'] as $key)
                <select class="hc-input" data-map-filter="{{ $key }}" style="flex:1 1 150px" aria-label="{{ __('map.'.$key) }}">
                    <option value="">{{ __('map.'.$key) }}</option>
                    @foreach(collect($points)->pluck($key)->filter()->unique()->sort()->values() as $value)<option>{{ $value }}</option>@endforeach
                </select>
            @endforeach
            <label style="display:inline-flex;gap:6px;align-items:center"><input type="checkbox" id="map-video"> {{ __('map.video') }}</label>
            <x-hc.button type="submit" size="sm" icon="search">{{ __('map.show') }}</x-hc.button>
            <x-hc.button type="reset" size="sm" variant="ghost">{{ __('map.clear') }}</x-hc.button>
        </form>
        <p class="muted" style="margin-block:0 8px"><span data-map-count data-text="{{ __('map.count') }}">{{ str_replace(':count', number_format(count($points)), __('map.count')) }}</span>
            <span id="map-none" class="hc-error" hidden>{{ __('map.none') }}</span></p>
        <div id="map" dir="ltr" style="block-size:70vh;border:1px solid var(--line);border-radius:var(--radius);z-index:0"></div>
        <script>
        (() => {
            const points = @js($points);
            const start = () => {
                const map = L.map('map', { preferCanvas: true }).setView([34.8, 37.5], 7);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
                const layer = L.layerGroup().addTo(map);
                const line = (box, text) => text && box.append(document.createElement('br'), text);
                const link = (href, text, outside) => Object.assign(document.createElement('a'), { href, textContent: text }, outside ? { target: '_blank', rel: 'noopener noreferrer' } : {});
                const markers = points.map((p) => {
                    const box = document.createElement('div');
                    box.dir = 'auto';
                    box.append(link(p.url, p.number));
                    [p.name, p.owner, p.state, p.donor].forEach((text) => line(box, text));
                    if (p.web) line(box, link(p.web, @js(__('map.on_website')), true));
                    return [p, L.circleMarker([p.lat, p.lng], { radius: 6, color: '#be1f24', weight: 2, fillOpacity: .6 }).bindPopup(box)];
                });
                const form = document.getElementById('map-search');
                const count = document.querySelector('[data-map-count]');
                const fold = (text) => String(text).toLowerCase().replace(/[أإآ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه');
                const apply = () => {
                    const typed = document.getElementById('map-text').value.trim();
                    const code = typed.toUpperCase().replace(/\s+/g, '').replace(/^([A-Z]+)-?(\d+)$/, '$1-$2');
                    const isNumber = /^(\d+|[A-Z]+-\d+)$/.test(code);
                    const wanted = [...form.querySelectorAll('[data-map-filter]')].filter((s) => s.value !== '');
                    const video = document.getElementById('map-video').checked;
                    const shown = markers.filter(([p]) => wanted.every((s) => p[s.dataset.mapFilter] === s.value) && (!video || p.video)
                        && (typed === '' || (isNumber ? p.number === code || p.number.split('-')[1] === code : fold(p.name + ' ' + p.owner).includes(fold(typed)))));
                    layer.clearLayers();
                    shown.forEach(([, m]) => layer.addLayer(m));
                    count.textContent = count.dataset.text.replace(':count', shown.length.toLocaleString('en-US'));
                    document.getElementById('map-none').hidden = shown.length > 0;
                    return shown;
                };
                const fit = (shown) => shown.length && map.fitBounds(L.latLngBounds(shown.map(([, m]) => m.getLatLng())), { maxZoom: 16 });
                form.addEventListener('change', () => fit(apply()));
                form.addEventListener('submit', (event) => {
                    event.preventDefault();
                    const shown = apply();
                    fit(shown);
                    if (shown.length === 1) shown[0][1].openPopup();
                });
                form.addEventListener('reset', () => setTimeout(() => { apply(); map.setView([34.8, 37.5], 7); }));
                apply();
            };
            if (window.L) return start();
            document.head.append(Object.assign(document.createElement('script'), { src: @js(asset('vendor/leaflet/leaflet.js')), onload: start }));
        })();
        </script>
    @endif
</x-layouts.hc>
