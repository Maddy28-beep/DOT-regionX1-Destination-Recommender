{{--
    Turn-by-turn route guidance (Req. 2.2.1.6 / Sec. 2.2.3.1.5). Takes an ordered list of stops
    and supplies the single MapLibre view with the existing OSRM geometry and directions.
    This partial renders no second map. It checks the response before publishing geometry
    or instructions, while keeping the request, ordered stops and timeout unchanged.

    $stops: ordered array of ['lat' => float, 'lng' => float, 'label' => string], at least 2 entries.
--}}
@if (($stops ?? null) && count($stops) >= 2)
    @once
        <script src="{{ asset('js/itinerary-route-quality.js') }}?v={{ filemtime(public_path('js/itinerary-route-quality.js')) }}"></script>
    @endonce
    @php
        $routeId = $mapId ?? ('route-'.\Illuminate\Support\Str::random(8));
    @endphp
    <div class="route-map-block">
        <div id="{{ $routeId }}-summary" class="route-summary sub" style="margin-top:8px;">Calculating route&hellip;</div>
        <ol id="{{ $routeId }}-steps" class="route-steps"></ol>
        <script type="application/json" id="{{ $routeId }}-result" data-route-result>null</script>
    </div>
    <style>
        .route-steps { margin: 10px 0 0; padding-left: 20px; font-size: .82rem; }
        .route-steps li { padding: 4px 0; border-bottom: 1px dashed var(--border); }
        .route-steps li:last-child { border-bottom: none; }
        .route-steps .step-dist { color: var(--muted); font-size: .76rem; }
    </style>
    <script>
        (function () {
            var stops = {!! Illuminate\Support\Js::from(collect($stops)->map(fn($s) => ['lat' => (float) $s['lat'], 'lng' => (float) $s['lng'], 'label' => $s['label']])->all()) !!};

            function initRoute() {
                var coords = stops.map(function (s) { return s.lng + ',' + s.lat; }).join(';');
                var summaryEl = document.getElementById('{{ $routeId }}-summary');
                var stepsEl = document.getElementById('{{ $routeId }}-steps');
                function unavailable(message, reason) {
                    summaryEl.textContent=message;
                    stepsEl.replaceChildren();
                    document.getElementById('{{ $routeId }}-result').textContent=JSON.stringify({status:'unavailable',message:message,reason:reason,steps:[]});
                    document.dispatchEvent(new CustomEvent('itinerary-route-ready',{detail:{id:'{{ $routeId }}'}}));
                }

                // The public routing server can be slow or never answer. Give up after 12 seconds so the
                // panel shows the normal "not available" message instead of "Calculating route..." forever.
                var controller = window.AbortController ? new AbortController() : null;
                var routeTimer = controller ? setTimeout(function () { controller.abort(); }, 12000) : null;

                fetch('https://router.project-osrm.org/route/v1/driving/' + coords + '?overview=full&geometries=geojson&steps=true',
                    controller ? { signal: controller.signal } : undefined)
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (routeTimer) clearTimeout(routeTimer);
                        if (data.code !== 'Ok' || !data.routes || !data.routes.length) {
                            unavailable('Driving directions are not available for this route right now. Open Google Maps to check the route.','no-route');
                            return;
                        }
                        var route = data.routes[0];
                        var quality=window.ExploreDvoRouteQuality.check(route,stops,data.waypoints);
                        if (!quality.ok) { unavailable(quality.message,quality.reason); return; }

                        var km = (route.distance / 1000).toFixed(1);
                        var mins = Math.round(route.duration / 60);
                        summaryEl.textContent = 'Approx. ' + km + ' km · ' + mins + ' min driving time (via OpenStreetMap routing)';

                        var stepNum = 1;
                        var routeSteps = [];
                        route.legs.forEach(function (leg) {
                            leg.steps.forEach(function (step) {
                                var instruction = describeStep(step);
                                if (!instruction) return;
                                var li = document.createElement('li');
                                var distText = step.distance >= 1000
                                    ? (step.distance / 1000).toFixed(1) + ' km'
                                    : Math.round(step.distance) + ' m';
                                li.dataset.routeStep = String(routeSteps.length);
                                routeSteps.push({instruction:instruction,distance:distText,location:step.maneuver.location,geometry:step.geometry});
                                // Text only: road names come from OpenStreetMap, which anyone can edit, so they are never parsed as HTML.
                                li.appendChild(document.createTextNode(instruction + ' '));
                                var dist = document.createElement('span');
                                dist.className = 'step-dist';
                                dist.textContent = '(' + distText + ')';
                                li.appendChild(dist);
                                stepsEl.appendChild(li);
                                stepNum++;
                            });
                        });
                        // Share this same result with the itinerary overview; never calculate a second route.
                        var resultEl = document.getElementById('{{ $routeId }}-result');
                        resultEl.textContent = JSON.stringify({geometry:route.geometry,steps:routeSteps});
                        document.dispatchEvent(new CustomEvent('itinerary-route-ready', {detail:{id:'{{ $routeId }}'}}));
                    })
                    .catch(function () {
                        if (routeTimer) clearTimeout(routeTimer);
                        unavailable('Driving directions are not available right now. Open Google Maps to check the route.','service-unavailable');
                    });
            }

            function describeStep(step) {
                var type = step.maneuver.type;
                var name = step.name || 'the road';
                var modifier = step.maneuver.modifier;
                switch (type) {
                    case 'depart': return 'Head out toward ' + name;
                    case 'arrive': return 'Arrive at your destination';
                    case 'turn': return 'Turn ' + (modifier || '') + ' onto ' + name;
                    case 'new name': return 'Continue onto ' + name;
                    case 'merge': return 'Merge onto ' + name;
                    case 'roundabout': case 'rotary': return 'At the roundabout, continue onto ' + name;
                    case 'fork': return 'Keep ' + (modifier || '') + ' onto ' + name;
                    case 'continue': return 'Continue ' + (modifier || '') + ' onto ' + name;
                    default: return 'Continue onto ' + name;
                }
            }

            initRoute();
        })();
    </script>
@endif
