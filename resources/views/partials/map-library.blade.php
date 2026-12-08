{{--
    The site's one map library (public/js/dvo-map.js). Small on its own; it fetches MapLibre GL JS (about 1 MB) only when
    a map is actually drawn. Include it on any page that shows a map; @once keeps it to a single copy per page.
--}}
@once
    <script>
        window.DvoMapConfig = {!! Illuminate\Support\Js::from([
            'css' => asset('vendor/maplibre/maplibre-gl.css'),
            'js' => asset('vendor/maplibre/maplibre-gl.js'),
            'tilejson' => config('maps.itinerary_vector_tilejson'),
            'glyphs' => asset('vendor/maplibre/fonts').'/{fontstack}/{range}.pbf',
        ]) !!};
    </script>
    <script src="{{ asset('js/dvo-map.js') }}?v={{ filemtime(public_path('js/dvo-map.js')) }}"></script>
@endonce
