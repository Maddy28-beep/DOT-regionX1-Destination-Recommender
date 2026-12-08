@props(['regions'])

{{--
    Interactive locator for the About-the-Region section.

    MapLibre GL JS + OpenStreetMap vector tiles through public/js/dvo-map.js --
    no API key, no billing account, and the same base map as every other map on
    the site.

    It replaces a hand-drawn SVG. The illustration was accurate enough as
    decoration but could not be checked against anything, and a published map
    was the alternative -- which brings a licensing question and, in the case of
    the one we looked at, a province still labelled Compostela Valley seven
    years after it became Davao de Oro. This reads its region names and counts
    straight from the database, so it cannot fall out of step with the
    catalogue it describes.

    The <noscript> block keeps the section meaningful without JavaScript: the
    region pills beside it already link everywhere the pins do.
--}}
@if (!empty($regions))
    {{-- The map library (MapLibre, about 1 MB) is NOT loaded with the page. This one small map sits far down the landing
         page, and on a phone those bytes would delay everything above it. The script at the foot of this file asks
         DvoMap to fetch it only when the map is about to scroll into view. --}}
    @include('partials.map-library')

    <div id="region-map" class="region-map" role="region"
         aria-label="Map of the Davao Region showing accredited listings in each province"></div>

    <noscript>
        <p class="region-map__fallback">
            The interactive map needs JavaScript. The region links above go to the same places.
        </p>
    </noscript>

    <script>
        (function () {
            var regions = {!! Illuminate\Support\Js::from($regions) !!};

            function init() {
                var el = document.getElementById('region-map');
                if (!el || !window.DvoMap) return;

                DvoMap.create(el, { center: [7.1, 125.8], zoom: 8 }).then(function (map) {
                    var bounds = [];
                    regions.forEach(function (r) {
                        /*
                         * A circle sized by how much is accredited there, not a pin.
                         * Davao City holds 244 listings against Davao Occidental's 1;
                         * identical markers would flatten a 200-fold difference that is
                         * the single most useful thing this map can show. Square-rooted
                         * so the area rather than the radius tracks the count.
                         */
                        var radius = 8 + Math.sqrt(r.total) * 1.6;
                        var count = r.total + ' accredited listing' + (r.total === 1 ? '' : 's');
                        var dot = document.createElement('button');
                        dot.type = 'button';
                        dot.className = 'region-dot';
                        dot.style.width = dot.style.height = (radius * 2) + 'px';
                        dot.title = r.name;
                        dot.setAttribute('aria-label', r.name + ', ' + count);

                        var pop = DvoMap.el('div', 'region-pop');
                        pop.appendChild(DvoMap.el('strong', null, r.name));
                        pop.appendChild(DvoMap.el('div', 'region-pop__total', count));
                        r.links.forEach(function (l) {
                            var link = DvoMap.el('a', 'region-pop__link', l.label + ' ');
                            link.href = l.url;
                            link.appendChild(DvoMap.el('span', null, String(l.count)));
                            pop.appendChild(link);
                        });
                        if (r.approximate) {
                            // Say so rather than imply the pin is surveyed. This region has no listing with
                            // coordinates, so it sits on its provincial capital.
                            pop.appendChild(DvoMap.el('div', 'region-pop__note',
                                'Pin shows the provincial capital — we do not hold coordinates for this area yet.'));
                        }

                        new maplibregl.Marker({ element: dot, anchor: 'center' })
                            .setLngLat([r.lng, r.lat])
                            .setPopup(DvoMap.popup(pop, radius))
                            .addTo(map);
                        bounds.push([r.lat, r.lng]);
                    });

                    /*
                     * Fit on the next frame: this map sits inside a <figure> that has not always been laid out when
                     * the script runs, and a fit against a 0x0 box lands on a street corner instead of the region.
                     * maxZoom is a floor under that whole class of bug: the map never lands closer than provincial scale.
                     */
                    requestAnimationFrame(function () { DvoMap.fit(map, bounds, { padding: 36, maxZoom: 9, singleZoom: 9 }); });
                    window.addEventListener('resize', function () { map.resize(); });
                }).catch(function () { /* no map; the province links beside it still work */ });
            }

            function watch() {
                var el = document.getElementById('region-map');
                if (!el) return;
                var start = function () { init(); };

                if ('IntersectionObserver' in window) {
                    new IntersectionObserver(function (entries, observer) {
                        if (entries.some(function (e) { return e.isIntersecting; })) {
                            observer.disconnect();
                            start();
                        }
                    }, { rootMargin: '600px 0px' }).observe(el);
                } else {
                    window.addEventListener('load', function () { setTimeout(start, 1500); });
                }
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', watch);
            } else {
                watch();
            }
        })();
    </script>
@endif
