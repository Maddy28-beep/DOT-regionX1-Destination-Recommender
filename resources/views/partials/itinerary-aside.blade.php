{{--
    The column beside the day-by-day plan: the selected day on a map, and -- for a plan that was built around the
    traveller's choices -- the tour operators near their start and what the plan was built around.

    The map follows the selected day (public/js/itinerary-days.js redraws it from data-days). It is drawn only from
    places we hold coordinates for, numbered in the order they are visited, and left out when there is nothing to plot.

    $itinerary, $preference, $routeStops (see Itinerary::routeStops()), $dayMeta (day => stops, km),
    $operators (TourOperatorSuggester::near(), empty unless the traveller chose a pick-up)
--}}
@php
    $dayMaps = [];
    foreach ($routeStops as $day => $dayStops) {
        // Presentation metadata follows the same consecutive-place grouping as routeStops().
        $scheduled = [];
        foreach ($itinerary->items->where('day_number', $day)->sortBy('sort_order') as $row) {
            $place = $row->listing();
            if (! $place || ($scheduled && end($scheduled)['label'] === $place->displayName())) continue;
            $photo = $place->coverPhoto();
            $scheduled[] = [
                'label' => $place->displayName(),
                'time' => filled($row->starts_at) ? \Illuminate\Support\Carbon::parse($row->starts_at)->format('g:i A') : null,
                'photo' => $photo && ! str_ends_with(strtolower($photo->path), '.svg') ? $photo->cardUrl() : null,
                'photoNote' => $photo ? implode(' · ', array_filter([$photo->isIllustration() ? 'Illustration' : $photo->scopeLabel(), $photo->creditLine()])) : null,
                'photoScope' => $photo ? ($photo->isIllustration() ? 'Illustration' : $photo->scopeLabel()) : null,
            ];
        }
        $plottable = collect($dayStops)->map(fn ($s, $index) => $s + [
            'time' => $scheduled[$index]['time'] ?? null,
            'photo' => $scheduled[$index]['photo'] ?? null,
            'photoNote' => $scheduled[$index]['photoNote'] ?? null,
            'photoScope' => $scheduled[$index]['photoScope'] ?? null,
        ])->filter(fn ($s) => $s['lat'] !== null && $s['lng'] !== null)->values();
        $dayMaps[$day] = [
            'stops' => $plottable->map(fn ($s) => \Illuminate\Support\Arr::only($s, ['lat', 'lng', 'label', 'time', 'photo', 'photoNote', 'photoScope']))->all(),
            'unmapped' => count($dayStops) - $plottable->count(),
            'count' => $dayMeta[$day]['stops'] ?? 0,
            'km' => $dayMeta[$day]['km'] ?? 0,
            // Day 1's link starts from the traveller's chosen start point, when they gave one; later days from last night's stay.
            'start' => $itinerary->routeStart((int) $day),
            'gmaps' => \App\Models\Itinerary::googleMapsUrl(
                ((int) $day === 1 && ! $itinerary->package)
                    ? \App\Models\Itinerary::withStartPoint($dayStops, $preference?->origin(), $preference?->startLabel())
                    : (($dayStart = $itinerary->routeStart((int) $day))
                        ? \App\Models\Itinerary::withStartPoint($dayStops, $dayStart, $dayStart['label'])
                        : $dayStops)
            ),
        ];
    }
    $hasMap = collect($dayMaps)->contains(fn ($d) => $d['stops'] !== []);
    $firstDay = array_key_first($dayMaps);

    // Where the traveller starts: the first journey of the first day leaves from here.
    $origin = $itinerary->package ? null : [
        'lat' => $preference?->origin_lat !== null ? (float) $preference->origin_lat : \App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT,
        'lng' => $preference?->origin_lng !== null ? (float) $preference->origin_lng : \App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG,
        'label' => $preference?->startLabel() ?? 'Davao City centre',
    ];
    $fmtKm = fn ($km) => rtrim(rtrim(number_format((float) $km, 1), '0'), '.');
@endphp

<aside class="itin-side" aria-label="Map and trip details">
    @if ($hasMap)
        <section class="itin-side__card itin-daymap" aria-labelledby="itinDayMapTitle">
            <header class="itin-daymap__head">
                <div class="itin-daymap__heading">
                <h2 id="itinDayMapTitle">Day {{ $firstDay }} on the map</h2>
                <span id="itinDayMapMeta">{{ $dayMaps[$firstDay]['count'] }} {{ \Illuminate\Support\Str::plural('stop', $dayMaps[$firstDay]['count']) }}@if ($dayMaps[$firstDay]['km'] > 0) &middot; {{ $fmtKm($dayMaps[$firstDay]['km']) }} km @endif</span>
                </div>
            <div class="itin-map-switch" hidden data-map-enhanced role="group" aria-label="Route view">
                <button type="button" data-map-view="map" aria-pressed="true" aria-controls="itinMapCanvas"><x-icon name="map" /> Map</button>
                <button type="button" data-map-view="stops" aria-pressed="false" aria-controls="itinMapStops"><x-icon name="route" /> Stops</button>
            </div>
            </header>
            <div id="itinMapCanvas" class="itin-map-canvas">
            <div class="itin-map-controls" hidden data-map-enhanced>
                <button type="button" id="itinMapFit"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5"/></svg> Fit route</button>
                <button type="button" id="itinMapExpand" aria-expanded="false" aria-label="Expand map" title="Expand map"><svg class="itin-expand-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg><svg class="itin-close-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            </div>
            <div class="itin-daymap__map" id="itinDayMap" role="region" aria-label="Map of the selected day's stops"
                 data-days='@json($dayMaps)'
                 data-origin='@json($origin)'
                 data-maplibre-css="{{ asset('vendor/maplibre/maplibre-gl.css') }}"
                 data-maplibre-js="{{ asset('vendor/maplibre/maplibre-gl.js') }}"
                 data-vector-tilejson="{{ config('maps.itinerary_vector_tilejson') }}"
                 data-map-glyphs="{{ asset('vendor/maplibre/fonts') }}/{fontstack}/{range}.pbf"></div>
            <section id="itinMapDirections" class="itin-map-directions" aria-labelledby="itinMapDirectionsTitle" hidden>
                <div class="itin-map-directions__head">
                    <h3 id="itinMapDirectionsTitle">Route details</h3>
                    <button type="button" id="itinDirectionsToggle" aria-expanded="true" aria-controls="itinMapDirectionsContent">Collapse</button>
                    <button type="button" id="itinDirectionsClose" aria-label="Close directions">×</button>
                </div>
                <div id="itinMapDirectionsContent"></div>
                <div id="itinMapDirectionsAction"></div>
                <small class="itin-directions-credit">Map © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a></small>
            </section>
            </div>
            <ol class="itin-map-stops" id="itinMapStops" aria-label="Stops on the selected day" hidden></ol>
            <div class="itin-map-selection" hidden data-map-enhanced>
                <div class="itin-map-selection__place">
                    <img id="itinMapPhoto" alt="" width="52" height="52" aria-describedby="itinMapPhotoNote" hidden>
                    <div class="itin-map-selection__copy"><strong id="itinMapStopName"></strong><p id="itinMapStopTime"></p><small id="itinMapPhotoScope" hidden></small></div>
                    <span id="itinMapPosition" class="itin-map-position"></span>
                </div>
                <p class="sr-only" id="itinMapPhotoNote" hidden></p>
                <div class="itin-map-stepper" role="group" aria-label="Select a stop">
                    <button type="button" id="itinMapPrevious" aria-label="Previous stop">← Previous</button>
                    <button type="button" id="itinMapNext">Next stop →</button>
                </div>
                <p class="sr-only" id="itinMapAnnouncement" role="status" aria-live="polite"></p>
            </div>
            <div class="itin-daymap__buttons">
                <a class="btn btn-primary" id="itinDayGmaps" href="{{ $dayMaps[$firstDay]['gmaps'] }}" target="_blank" rel="noopener noreferrer"><x-icon name="external-link" /> Open in Google Maps<span class="sr-only"> (opens in a new tab)</span></a>
                <button type="button" class="btn btn-outline" id="itinDayDirections" aria-expanded="false" aria-controls="itinMapDirections" hidden><x-icon name="route" /> Directions</button>
            </div>
            <p class="itin-map-note" id="itinMapRouteNote">Dotted lines connect planned stops, not road directions. Travel times are estimates.</p>
            <p class="itin-map-note" id="itinMapStatus" role="status" hidden></p>
            <p class="itin-map-note" id="itinMapUnmapped" hidden></p>
        </section>
    @elseif (collect($dayMaps)->contains(fn ($d) => filled($d['gmaps'])))
        <section class="itin-side__card" aria-label="Day route">
            <h2>Open your route</h2>
            <p class="itin-map-note">Coordinates are not confirmed. Google Maps can look up the places by name.</p>
            <a class="btn btn-primary" id="itinDayGmaps" data-google-routes='@json(collect($dayMaps)->map(fn ($d) => $d['gmaps']))' href="{{ $dayMaps[$firstDay]['gmaps'] }}" target="_blank" rel="noopener noreferrer"><x-icon name="external-link" /> Open in Google Maps<span class="sr-only"> (opens in a new tab)</span></a>
        </section>
    @endif

    @if ($itinerary->package)
        @include('partials.itinerary-package-operators', ['operators' => $operators ?? collect()])
    @else
        @include('partials.itinerary-planned-around', ['preference' => $preference, 'operators' => $operators ?? collect()])
    @endif
</aside>
