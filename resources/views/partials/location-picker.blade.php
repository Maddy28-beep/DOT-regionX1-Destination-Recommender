{{--
    Lets an establishment place itself on the map.

    Included with: $listing (anything carrying latitude/longitude).

    Why a picker rather than geocoding the address we already hold: the
    addresses in this catalogue are barangay/purok level, which is finer than
    any geocoder resolves. Tried against the real data it matched stray words
    -- returning an elementary school for one listing, a street in the wrong
    province for another -- and its confidence score gave no way to separate
    those from a good hit. The business is the only party that actually knows
    where it is, and placing itself takes one click.

    MapLibre GL JS + OpenStreetMap vector tiles through public/js/dvo-map.js, the
    same base map as every other map on the site, so it still needs no API key.
--}}

@include('partials.map-library')

@php
    $bounds = \App\Http\Controllers\Establishment\EstablishmentDashboardController::REGION_BOUNDS;
    $fallback = \App\Http\Controllers\Establishment\EstablishmentDashboardController::MAP_DEFAULT;

    $lat = old('latitude', $listing->latitude);
    $lng = old('longitude', $listing->longitude);
    $hasPoint = $lat !== null && $lng !== null && $lat !== '' && $lng !== '';
@endphp

<div class="field">
    <label>Where you are on the map</label>

    <div class="privacy-note">
        <x-icon name="map-pin" />
        <p>
            Click the map, or drag the pin, to mark your entrance. This is what lets ExploreDVO
            work out travel times to you and place you on a traveller&rsquo;s day plan.
            @unless ($hasPoint)
                <strong>You have not set this yet</strong>, so we can only estimate your position
                from your city.
            @endunless
        </p>
    </div>

    @error('latitude') <div class="alert alert-error">{{ $message }}</div> @enderror
    @error('longitude') <div class="alert alert-error">{{ $message }}</div> @enderror

    {{--
        .listing-map (public listing pages, map-embed.blade.php) already
        carries isolation:isolate specifically because the map's own controls
        and popups use their own z-index stack, which -- without a
        contained stacking context -- can paint over the site header
        (z-index 50) while scrolling past the map. This picker never got
        that same containment, so it had the identical failure mode; reusing
        the class rather than duplicating the rule under a new name.
    --}}
    <div id="location-picker" class="listing-map" style="height:320px; border-radius:var(--radius-sm); margin-top:10px;"></div>

    <input type="hidden" name="latitude" id="picker-lat" value="{{ $hasPoint ? $lat : '' }}">
    <input type="hidden" name="longitude" id="picker-lng" value="{{ $hasPoint ? $lng : '' }}">

    <div class="origin-control" style="margin-top:10px;">
        <button type="button" class="btn btn-outline btn-sm" id="picker-locate">Use my current location</button>
        <button type="button" class="btn btn-outline btn-sm" id="picker-clear" @unless ($hasPoint) hidden @endunless>Clear the pin</button>
        <span class="origin-status" id="picker-status" role="status">
            {{ $hasPoint ? 'Pinned at '.number_format((float) $lat, 5).', '.number_format((float) $lng, 5) : 'No pin set.' }}
        </span>
    </div>
</div>

<script>
    (function () {
        var el = document.getElementById('location-picker');
        if (!el || !window.DvoMap) return;

        var latInput = document.getElementById('picker-lat');
        var lngInput = document.getElementById('picker-lng');
        var status = document.getElementById('picker-status');
        var clearBtn = document.getElementById('picker-clear');
        var locateBtn = document.getElementById('picker-locate');

        var bounds = @json($bounds);
        var start = @json($hasPoint ? ['lat' => (float) $lat, 'lng' => (float) $lng] : $fallback);
        var placed = @json($hasPoint);

        // Scrolling the page with the pointer over the map scrolls the page (DvoMap turns scroll-zoom off): otherwise a
        // couple of wheel ticks could fling the view out to a whole different country.
        DvoMap.create(el, { center: [start.lat, start.lng], zoom: placed ? 16 : 11, maxZoom: 19 }).then(function (map) {
            var marker = null;

            function inRegion(lat, lng) {
                return lat >= bounds.lat[0] && lat <= bounds.lat[1]
                    && lng >= bounds.lng[0] && lng <= bounds.lng[1];
            }

            function place(lat, lng, announce) {
                if (!inRegion(lat, lng)) {
                    // Refused here as well as server-side, so the mistake is
                    // visible while the map is still in front of them.
                    status.textContent = 'That point is outside the Davao Region — pick a spot inside it.';
                    if (marker) {
                        // A pin dragged out of the region goes back to the last accepted point.
                        marker.setLngLat([Number(lngInput.value), Number(latInput.value)]);
                    }
                    return;
                }

                latInput.value = lat.toFixed(6);
                lngInput.value = lng.toFixed(6);

                if (marker) {
                    marker.setLngLat([lng, lat]);
                } else {
                    marker = DvoMap.pin(map, lat, lng, { draggable: true, title: 'Your position' });
                    marker.on('dragend', function () {
                        var p = marker.getLngLat();
                        place(p.lat, p.lng);
                    });
                }

                clearBtn.hidden = false;
                status.textContent = announce || ('Pinned at ' + lat.toFixed(5) + ', ' + lng.toFixed(5) + '. Save to keep it.');
            }

            if (placed) {
                place(start.lat, start.lng, 'Pinned at ' + start.lat.toFixed(5) + ', ' + start.lng.toFixed(5) + '.');
            }

            map.on('click', function (e) { place(e.lngLat.lat, e.lngLat.lng); });

            clearBtn.addEventListener('click', function () {
                latInput.value = '';
                lngInput.value = '';
                if (marker) { marker.remove(); marker = null; }
                clearBtn.hidden = true;
                status.textContent = 'No pin set. Save to clear it.';
            });

            if (!navigator.geolocation) {
                locateBtn.disabled = true;
            } else {
                locateBtn.addEventListener('click', function () {
                    locateBtn.disabled = true;
                    status.textContent = 'Finding you…';
                    navigator.geolocation.getCurrentPosition(
                        function (pos) {
                            locateBtn.disabled = false;
                            map.jumpTo({ center: [pos.coords.longitude, pos.coords.latitude], zoom: 17 });
                            place(pos.coords.latitude, pos.coords.longitude);
                        },
                        function () {
                            locateBtn.disabled = false;
                            status.textContent = 'Could not get your location — click the map instead.';
                        },
                        { timeout: 8000, maximumAge: 300000 }
                    );
                });
            }

            // The picker can be laid out inside a modal that is still opening; measure again once it has settled.
            setTimeout(function () { map.resize(); }, 200);
        }).catch(function () {
            status.textContent = 'The map could not load. Please try again later.';
        });
    })();
</script>
