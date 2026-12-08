@if ($latitude && $longitude)
    @include('partials.map-library')
    @php
        $mapId = 'map-'.\Illuminate\Support\Str::random(8);
    @endphp
    <div id="{{ $mapId }}" class="listing-map"></div>
    <script>
        (function () {
            var lat = {{ (float) $latitude }}, lng = {{ (float) $longitude }};
            var name = {{ Illuminate\Support\Js::from($name) }};
            function initMap() {
                var element = document.getElementById({{ Illuminate\Support\Js::from($mapId) }});
                if (!element || !window.DvoMap) return;
                DvoMap.create(element, {center: [lat, lng], zoom: 14}).then(function (map) {
                    DvoMap.pin(map, lat, lng, {title: name, popup: DvoMap.el('strong', null, name)});
                }).catch(function () { /* no map; the address and directions link beside it still work */ });
            }
            // Drawn when the map is about to scroll into view, so MapLibre is not fetched for a page read only at the top.
            function watch() {
                var element = document.getElementById({{ Illuminate\Support\Js::from($mapId) }});
                if (!element) return;
                if (!('IntersectionObserver' in window)) { initMap(); return; }
                new IntersectionObserver(function (entries, observer) {
                    if (entries.some(function (e) { return e.isIntersecting; })) { observer.disconnect(); initMap(); }
                }, {rootMargin: '400px 0px'}).observe(element);
            }
            if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', watch); } else { watch(); }
        })();
    </script>
@endif
