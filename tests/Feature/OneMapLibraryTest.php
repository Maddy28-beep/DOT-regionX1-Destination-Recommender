<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Every map on the site uses one library, MapLibre GL JS, through public/js/dvo-map.js: the itinerary, the destination
 * explorer, the listing maps, the map on a listing page, the region locator and the establishment's position picker.
 * Leaflet was used for all but the itinerary until December 2026; two libraries meant two looks and two sets of fixes.
 */
class OneMapLibraryTest extends TestCase
{
    private const MAP_VIEWS = [
        'resources/views/destinations/map-explorer.blade.php',
        'resources/views/partials/listing-results-map.blade.php',
        'resources/views/partials/map-embed.blade.php',
        'resources/views/partials/region-map.blade.php',
        'resources/views/partials/location-picker.blade.php',
        'resources/views/layouts/establishment.blade.php',
        'resources/views/plan/itinerary.blade.php',
    ];

    public function test_no_view_script_or_stylesheet_uses_leaflet(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root.'/resources/views/*.blade.php') ?: [],
            glob($root.'/resources/views/*/*.blade.php') ?: [],
            glob($root.'/resources/views/*/*/*.blade.php') ?: [],
            glob($root.'/public/js/*.js') ?: [],
            glob($root.'/public/css/*.css') ?: [],
        );
        $this->assertNotEmpty($files);

        foreach (array_unique($files) as $file) {
            $source = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/vendor\/leaflet|\bL\.(?:map|marker|tileLayer|circleMarker)\(/', $source, basename($file).' still uses Leaflet');
        }
    }

    public function test_every_map_view_loads_the_shared_map_library(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (self::MAP_VIEWS as $view) {
            $this->assertStringContainsString("@include('partials.map-library')", (string) file_get_contents($root.'/'.$view), $view);
        }
    }

    public function test_the_shared_library_loads_maplibre_lazily_with_the_configured_tiles(): void
    {
        $html = view('partials.map-library')->render();

        $this->assertStringContainsString('window.DvoMapConfig', $html);
        $this->assertStringContainsString('maplibre-gl.js', $html);
        $this->assertStringContainsString((string) parse_url(config('maps.itinerary_vector_tilejson'), PHP_URL_HOST), $html);
        // The loader is a page script; MapLibre itself is not a <script> tag, so it costs nothing until a map is drawn.
        $this->assertDoesNotMatchRegularExpression('/<script\b[^>]*maplibre-gl\.js/i', $html);

        $loader = (string) file_get_contents(dirname(__DIR__, 2).'/public/js/dvo-map.js');
        $this->assertStringContainsString('scrollZoom: false', $loader);
        $this->assertStringContainsString("setAttribute('tabindex', '0')", $loader);
    }
}
