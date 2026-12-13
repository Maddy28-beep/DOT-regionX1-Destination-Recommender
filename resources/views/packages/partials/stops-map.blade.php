{{-- Every mapped stop of the package, numbered in the order they are visited. $package, $mapStops: list of [lat, lng, label, day] --}}
@if (count($mapStops) > 0)
    @include('partials.map-library')
    <div class="side-card pkg-map">
        <h3 class="mt-0">Where you go</h3>
        <div class="pkg-map__canvas" data-package-map='@json($mapStops)' role="region" aria-label="Map of the stops in this package"></div>
        <ol class="pkg-map__list">
            @foreach ($mapStops as $stop)
                <li><span>{{ $stop['label'] }}</span>@if (($package->duration_days ?? 1) > 1) <small>Day {{ $stop['day'] }}</small>@endif</li>
            @endforeach
        </ol>
    </div>
@endif
