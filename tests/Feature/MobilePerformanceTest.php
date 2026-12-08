<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesHeroFixtures;
use Tests\TestCase;

/**
 * Mobile speed (PageSpeed Insights scored the live landing page 67 on mobile). What was slow, and what now keeps it from
 * coming back:
 *   - the hero clip (0.6 MB) started downloading beside the stylesheets and the poster, so on a phone connection it delayed
 *     the first paint; on a phone it now starts after the page has loaded (a computer still starts it straight away);
 *   - the hero's poster image was preloaded without a priority, so it queued behind other downloads;
 *   - the map library loaded with the page for one small map near the foot of it; the map library (now MapLibre, about
 *     1 MB) is fetched only when the map is about to scroll into view;
 *   - the slideshow dots were 9 px buttons (too small to tap); they are 24 px;
 *   - the map caption was too faint to read;
 *   - the server sent stylesheets and scripts uncompressed and with no cache lifetime (deploy/speed-up-static-files.sh).
 */
class MobilePerformanceTest extends TestCase
{
    use RefreshDatabase;
    use UsesHeroFixtures;

    private function home(): string
    {
        // The map section is only drawn when there is a province with something accredited in it.
        $region = Region::create(['name' => 'Davao City']);
        Destination::create([
            'slug' => 'eden-nature-park', 'name' => 'Eden Nature Park', 'location' => 'Davao City',
            'region_id' => $region->id, 'type' => 'Nature & Leisure', 'is_accredited' => true,
            'rating' => 4.5, 'review_count' => 10, 'price_tier' => 'Mid-range',
            'latitude' => 7.0206, 'longitude' => 125.4103, 'distance_km' => 12,
        ]);

        return $this->get('/')->assertOk()->getContent();
    }

    public function test_the_landing_page_does_not_load_the_map_library_up_front(): void
    {
        $html = $this->home();

        // Neither map library is a <script> or <link> of the page: MapLibre is fetched by DvoMap when the map is about to
        // be seen, and Leaflet is not used any more.
        $this->assertDoesNotMatchRegularExpression('/<(?:script|link)[^>]*(?:leaflet|maplibre-gl)[^>]*>/i', $html);
        $this->assertStringContainsString('js/dvo-map.js', $html);
        $this->assertStringContainsString('IntersectionObserver', $html);
    }

    public function test_the_map_still_has_its_container_and_a_no_script_fallback(): void
    {
        $html = $this->home();

        $this->assertStringContainsString('id="region-map"', $html);
        $this->assertStringContainsString('The interactive map needs JavaScript', $html);
    }

    public function test_the_hero_photograph_is_preloaded_at_high_priority(): void
    {
        $this->putHeroPhoto();

        $this->assertMatchesRegularExpression('/<link rel="preload" as="image" href="[^"]*mt-apo-kapatagan-hero\.jpg" fetchpriority="high">/', $this->home());
    }

    public function test_the_hero_poster_is_preloaded_at_high_priority_when_footage_is_the_hero(): void
    {
        $this->putHeroFile('hero.mp4');
        $this->putHeroFile('hero-poster.jpg');

        $this->assertMatchesRegularExpression('/<link rel="preload" as="image" href="[^"]*hero-poster\.jpg" fetchpriority="high">/', $this->home());
    }

    public function test_the_hero_clip_waits_for_the_load_event_on_a_phone_only(): void
    {
        $this->putHeroFile('hero.mp4');
        $html = $this->home();

        // Everything that touches the network is inside begin(); a phone waits for 'load', a computer runs it at once.
        $this->assertStringContainsString('var begin = function', $html);
        $this->assertStringContainsString("window.matchMedia('(max-width: 767px)').matches && document.readyState !== 'complete'", $html);
        // ...and on a phone it starts on the first touch/scroll/key, or 8 s after load, so the clip's first frame is not
        // the "largest paint" (it was 2.8 s against 1.3 s for the poster).
        $this->assertStringContainsString('wait = setTimeout(go, 8000)', $html);
        $this->assertStringContainsString("var kick = ['touchstart', 'pointerdown', 'scroll', 'keydown'];", $html);
        $this->assertStringNotContainsString("window.addEventListener('load', begin, { once: true });", $html);
        // The clip's network calls exist once, inside begin(), not a second time outside it.
        $this->assertSame(1, substr_count($html, 'video.load();'));
        $this->assertSame(1, substr_count($html, 'var giveUp'));
    }

    public function test_the_slideshow_dots_are_real_touch_targets(): void
    {
        $css = file_get_contents(public_path('css/mood-cards.css'));

        $this->assertMatchesRegularExpression('/\.moods__dot\s*\{[^}]*width:\s*24px;\s*height:\s*24px/s', $css);
        $this->assertStringContainsString('.moods__dot::before', $css);
    }

    public function test_the_map_caption_is_dark_enough_to_read(): void
    {
        $css = file_get_contents(public_path('css/app.css'));

        $this->assertMatchesRegularExpression('/\.about-map:has\(\.region-map\) \.about-map__caption \{ font-size: \.85rem; color: #8a2f0f; \}/', $css);
        $this->assertStringNotContainsString('.about-map__caption { font-size: .85rem; opacity: .85; }', $css);
    }

    public function test_the_server_script_compresses_and_caches_and_is_safe_to_run(): void
    {
        $path = base_path('deploy/speed-up-static-files.sh');
        $script = file_get_contents($path);

        // It only looks unless told to apply, tests nginx before reloading, and puts the original back on failure.
        $this->assertStringContainsString('--apply', $script);
        $this->assertStringContainsString('nginx -t', $script);
        $this->assertStringContainsString('cp -a "/root/nginx-site-before-speed-$STAMP" "$SITE"', $script);
        $this->assertStringContainsString('Look only: nothing was changed', $script);

        // What it turns on.
        $this->assertStringContainsString('gzip_types text/plain text/css text/javascript application/javascript', $script);
        $this->assertStringContainsString('expires 1y;', $script);
        $this->assertStringContainsString('try_files $uri /index.php?$query_string;', $script);

        // Unix line endings, or it fails on the server.
        $this->assertStringNotContainsString("\r", $script);
        $this->assertStringStartsWith('#!/usr/bin/env bash', $script);
    }

    public function test_the_google_fonts_stylesheet_does_not_block_the_first_paint(): void
    {
        $html = $this->home();

        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="https://fonts\.googleapis\.com/css2\?[^"]*" media="print" onload="this\.media=\'all\'">#', $html);
        $this->assertMatchesRegularExpression('#<noscript><link rel="stylesheet" href="https://fonts\.googleapis\.com/css2\?[^"]*"></noscript>#', $html);
    }

    public function test_the_landing_logos_are_sent_at_the_size_they_are_shown(): void
    {
        $html = $this->home();

        // The header carries the Davao and DOT marks; the Love the Philippines mark is no longer on the landing page.
        foreach (['davao', 'dot'] as $logo) {
            $this->assertStringContainsString("images/tourism-logos/{$logo}.webp", $html);
            $this->assertStringNotContainsString("images/tourism-logos/{$logo}.png", $html);
            $this->assertLessThan(15 * 1024, filesize(public_path("images/tourism-logos/{$logo}.webp")));
        }
    }

    public function test_the_chat_and_survey_pictures_are_sent_at_the_size_they_are_shown(): void
    {
        $html = $this->home();

        // 512 px and 374 px originals were shown at 28 to 48 px; the small copies are about 6 KB each.
        $this->assertStringNotContainsString('images/davo.webp', $html);
        $this->assertStringNotContainsString('images/davo-wave-green.webp', $html);
        $this->assertStringContainsString('images/davo-128.webp', $html);
        foreach (['davo-128', 'davo-wave-green-128', 'davo-survey-v2-160'] as $name) {
            $this->assertLessThan(10 * 1024, filesize(public_path("images/{$name}.webp")));
        }
        // The wave pose is hidden until Davo waves, so it is not fetched with the page.
        $this->assertMatchesRegularExpression('/chatbot-wave-pose[^>]*loading="lazy"/', $html);
    }

    public function test_the_landing_page_links_the_minified_stylesheets(): void
    {
        $html = $this->home();

        foreach (\App\Console\Commands\MinifyStyles::FILES as $file) {
            $min = preg_replace('/\.css$/', '.min.css', $file);
            $this->assertStringContainsString($min.'?v=', $html, "{$file} should be linked as its minified copy");
        }
    }

    public function test_the_minified_stylesheets_are_current_and_smaller(): void
    {
        foreach (\App\Console\Commands\MinifyStyles::FILES as $file) {
            $min = preg_replace('/\.css$/', '.min.css', $file);

            $this->assertSame(sha1_file(public_path($file)), \App\Support\StyleAsset::fingerprintOf($min),
                "{$min} is out of date: run php artisan styles:minify and commit it");
            $this->assertLessThan(filesize(public_path($file)) * 0.8, filesize(public_path($min)));
        }
    }

    public function test_a_stylesheet_edited_after_minifying_is_served_as_it_is(): void
    {
        $dir = public_path('css');
        $probe = $dir.'/zz-probe.css';
        $probeMin = $dir.'/zz-probe.min.css';
        file_put_contents($probe, "a { color: red; }
");
        file_put_contents($probeMin, \App\Support\StyleAsset::HEADER.sha1_file($probe)."*/
a{color:red}
");

        try {
            $this->assertSame('css/zz-probe.min.css', \App\Support\StyleAsset::choose('css/zz-probe.css'));

            file_put_contents($probe, "a { color: blue; }
");
            $this->assertSame('css/zz-probe.css', \App\Support\StyleAsset::choose('css/zz-probe.css'));
        } finally {
            @unlink($probe);
            @unlink($probeMin);
        }
    }
}
