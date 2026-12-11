<x-layouts.hc :title="__('map.title')">
    <x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/>
    <div class="hc-page-head"><div><h1>{{ __('map.title') }}</h1></div></div>
    @if($points === null)
        <x-hc.alert type="warning">{{ __('map.unavailable') }}</x-hc.alert>
    @else
        <link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}">
        <form id="map-search" role="search" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-block-end:12px">
            <input class="hc-input ltr" id="map-number" type="search" dir="ltr" style="max-width:260px" placeholder="DAM-1041" aria-label="{{ __('map.search') }}" autocomplete="off">
            <x-hc.button type="submit" size="sm" icon="search">{{ __('map.search') }}</x-hc.button>
            <span class="muted" data-map-count>{{ __('map.count', ['count' => number_format(count($points))]) }}</span>
            <span id="map-none" class="hc-error" hidden>{{ __('map.none') }}</span>
        </form>
        <div id="map" dir="ltr" style="block-size:70vh;border:1px solid var(--line);border-radius:var(--radius);z-index:0"></div>
        <script>
        (() => {
            const points = @js($points);
            const start = () => {
                const map = L.map('map', { preferCanvas: true }).setView([34.8, 37.5], 7);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
                const markers = points.map((p) => {
                    const box = document.createElement('div');
                    box.dir = 'auto';
                    const link = Object.assign(document.createElement('a'), { href: p.url, textContent: p.number });
                    box.append(link, document.createElement('br'), p.name, document.createElement('br'), p.state);
                    return [p.number, L.circleMarker([p.lat, p.lng], { radius: 6, color: '#be1f24', weight: 2, fillOpacity: .6 }).bindPopup(box).addTo(map)];
                });
                document.getElementById('map-search').addEventListener('submit', (event) => {
                    event.preventDefault();
                    const asked = document.getElementById('map-number').value.trim().toUpperCase().replace(/\s+/g, '');
                    const found = asked === '' ? [] : markers.filter(([number]) => /^\d+$/.test(asked) ? number.split('-')[1] === asked : number === asked.replace(/^([A-Z]+)-?(\d+)$/, '$1-$2'));
                    document.getElementById('map-none').hidden = found.length > 0;
                    if (found.length) {
                        map.fitBounds(L.latLngBounds(found.map(([, m]) => m.getLatLng())), { maxZoom: 16 });
                        found[0][1].openPopup();
                    }
                });
            };
            if (window.L) return start();
            document.head.append(Object.assign(document.createElement('script'), { src: @js(asset('vendor/leaflet/leaflet.js')), onload: start }));
        })();
        </script>
    @endif
</x-layouts.hc>
