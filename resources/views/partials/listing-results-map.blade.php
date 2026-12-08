@props(['listings', 'id' => 'results-map'])

{{--
    Multi-marker map for a listing grid (Destinations, and any other index
    page that adopts it later) -- MapLibre GL JS + OpenStreetMap vector tiles
    through public/js/dvo-map.js, the same base map every other map on the
    site uses. This one plots individual listings on the current page
    rather than one circle per region.

    Only listings with real coordinates get a marker. A listing without one
    is silently absent from the map rather than guessed onto it -- the same
    "unknown means cannot judge, not nearby" rule the recommender itself
    follows -- but is still counted for the caller so the empty-state note
    below can say so honestly instead of the map just looking sparse for no
    stated reason.
--}}

@php
    $mappable = $listings->filter(fn ($listing) => $listing->latitude !== null && $listing->longitude !== null)->values();
    $unmappedCount = $listings->count() - $mappable->count();
@endphp

@include('partials.map-library')

<div id="{{ $id }}" class="results-map" role="region" aria-label="Map of the listings shown on this page"></div>

@if ($unmappedCount > 0)
    <p class="results-map__note">
        {{ $unmappedCount }} of {{ $listings->count() }} listing{{ $listings->count() === 1 ? '' : 's' }} on this page
        {{ $unmappedCount === 1 ? "isn't" : "aren't" }} shown here &mdash; we don't hold coordinates for
        {{ $unmappedCount === 1 ? 'it' : 'them' }} yet. Switch to Grid View to see the full list.
    </p>
@endif

<script>
    (function () {
        var points = {!! Illuminate\Support\Js::from($mappable->map(fn ($listing) => [
            'lat' => (float) $listing->latitude,
            'lng' => (float) $listing->longitude,
            'name' => app(\App\Support\SampleData::class)->labelledName($listing),
            'meta' => $listing->posterMeta(),
            'url' => $listing->posterUrl(),
        ])) !!};

        function init() {
            var el = document.getElementById({{ Illuminate\Support\Js::from($id) }});
            if (!el || !window.DvoMap || el.dataset.mapInit) return;
            el.dataset.mapInit = '1';

            DvoMap.create(el, { center: [7.1, 125.8], zoom: 8 }).then(function (map) {
                var bounds = [];
                points.forEach(function (p) {
                    var pop = DvoMap.el('div', 'region-pop');
                    pop.appendChild(DvoMap.el('strong', null, p.name));
                    pop.appendChild(DvoMap.el('div', 'region-pop__total', p.meta));
                    var link = DvoMap.el('a', 'region-pop__link', 'View details');
                    link.href = p.url;
                    pop.appendChild(link);
                    DvoMap.pin(map, p.lat, p.lng, { title: p.name, popup: pop });
                    bounds.push([p.lat, p.lng]);
                });

                function fitToBounds() { DvoMap.fit(map, bounds, { padding: 36, maxZoom: 14 }); }
                window.addEventListener('resize', function () { map.resize(); });

                /*
                 * The container starts hidden (Map View isn't the default panel), so a fit made now would measure a
                 * 0x0 box. Fit the first time the panel is actually visible.
                 */
                new IntersectionObserver(function (entries, observer) {
                    if (entries[0].isIntersecting) { observer.disconnect(); fitToBounds(); }
                }, { threshold: 0.01 }).observe(el);
            }).catch(function () { el.dataset.mapInit = ''; });
        }

        // MapLibre is fetched only when the map panel is first shown.
        function watch() {
            var el = document.getElementById({{ Illuminate\Support\Js::from($id) }});
            if (!el) return;
            new IntersectionObserver(function (entries, observer) {
                if (entries[0].isIntersecting) { observer.disconnect(); init(); }
            }, { threshold: 0.01 }).observe(el);
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', watch);
        } else {
            watch();
        }
    })();
</script>
