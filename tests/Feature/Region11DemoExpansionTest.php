<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\DestinationEmbedding;
use App\Models\Region;
use App\Models\Restaurant;
use App\Support\DemoDietaryDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Region XI demonstration expansion: its records exist only in demonstration mode, the loader refuses anything that fails a
 * check, loading twice changes nothing, the rollback removes only the expansion, and nothing real is touched along the way.
 */
class Region11DemoExpansionTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        foreach (range(1, 7) as $id) {
            Region::query()->forceCreate(['id' => $id, 'name' => 'Region '.$id]);
        }
        Destination::create(['slug' => 'real-falls', 'name' => 'Real Falls', 'location' => 'Davao City', 'region_id' => 1, 'type' => 'Nature & Adventure',
            'is_accredited' => true, 'rating' => 4.5, 'review_count' => 10, 'price_tier' => 'Budget-Friendly', 'latitude' => 7.1, 'longitude' => 125.5]);
        Restaurant::create(['slug' => 'real-kusina', 'name' => 'Real Kusina', 'location' => 'Davao City', 'region_id' => 1, 'cuisine_type' => 'Filipino',
            'is_accredited' => true, 'rating' => 4, 'review_count' => 3, 'price_tier' => 'Budget-Friendly', 'opening_hours' => '7:00 AM-9:00 PM',
            'latitude' => 7.07, 'longitude' => 125.61]);
        $this->file = tempnam(sys_get_temp_dir(), 'r11');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function validation(bool $passed = true): array
    {
        return ['numeric' => true, 'inside_region_xi' => $passed, 'municipality_matches' => true, 'province_matches' => true, 'on_land' => true,
            'on_road_or_trail' => true, 'connected_to_region_network' => true, 'route_found' => true, 'realistic_detour' => true, 'passed' => $passed];
    }

    private function destination(int $n, array $over = []): array
    {
        $slug = "sample-falls-$n-r11demo";

        return array_merge([
            'slug' => $slug, 'name' => "Sample Falls $n [SAMPLE]", 'type' => 'Nature & Adventure', 'location' => 'Barangay Uno, Mati City, Davao Oriental',
            'region_id' => 6, 'area' => 'Davao Oriental', 'province' => 'Davao Oriental', 'municipality' => 'Mati City', 'barangay' => 'Uno',
            'description' => "Sample Falls $n is a waterfall in Barangay Uno, Mati City, known for a deep green pool and a shaded forest trail. Visitors come for swimming and a short walk. Entrance fees run about PHP 20-50 per person. Demonstration record: a fictional place, not a real establishment.",
            'itinerary_role' => 'sightseeing', 'price_tier' => 'Budget-Friendly', 'entry_fee_min' => 20, 'entry_fee_max' => 50, 'visit_duration' => '2 hours',
            'best_time' => 'Morning', 'hours' => '7:00 AM-5:00 PM; Closed Mondays', 'latitude' => 6.95 + $n / 1000, 'longitude' => 126.2,
            'category_tags' => ['Nature'], 'amenity_tags' => ['Parking Area', 'Restroom'], 'scene' => 'waterfall',
            'photos' => array_map(fn ($i) => "listings/region11-demo/$slug/$i.webp", [0, 1, 2]), 'validation' => $this->validation(),
        ], $over);
    }

    private function restaurant(int $n, array $over = []): array
    {
        $slug = "sample-kusina-$n-r11demo";

        return array_merge([
            'slug' => $slug, 'name' => "Sample Kusina $n [SAMPLE]", 'cuisine_type' => 'Halal Filipino', 'location' => 'Barangay Uno, Mati City, Davao Oriental',
            'region_id' => 6, 'area' => 'Davao Oriental', 'province' => 'Davao Oriental', 'municipality' => 'Mati City', 'barangay' => 'Uno',
            'description' => "Sample Kusina $n is a halal filipino restaurant in Barangay Uno, Mati City. Menu highlights: pastil, beef rendang and tiyula itum. Expect about PHP 150-250 per person. Demonstration record: a fictional restaurant, not a real establishment.",
            'price_tier' => 'Budget-Friendly', 'cost_per_person' => [150, 250], 'opening_hours' => '6:00 AM-9:00 PM', 'latitude' => 6.96 + $n / 1000,
            'longitude' => 126.21, 'amenities' => ['parking', 'restroom'], 'scene' => 'restaurant',
            'photos' => array_map(fn ($i) => "listings/region11-demo/$slug/$i.webp", [0, 1, 2]), 'validation' => $this->validation(),
        ], $over);
    }

    private function write(array $destinations, array $restaurants, bool $photos = true): void
    {
        file_put_contents($this->file, json_encode(['destinations' => $destinations, 'restaurants' => $restaurants]));
        if ($photos) {
            foreach (array_merge($destinations, $restaurants) as $r) {
                foreach ($r['photos'] as $p) {
                    Storage::disk('public')->put($p, 'picture '.$p);
                }
            }
        }
    }

    private function load(array $options): int
    {
        return $this->artisan('demo:region11-expansion', ['--data' => $this->file] + $options)->run();
    }

    public function test_demonstration_records_exist_only_in_demonstration_mode(): void
    {
        $this->write([$this->destination(1)], [$this->restaurant(1)]);
        $this->load(['--apply' => true]);

        config(['food_restrictions.demo_mode' => false]);
        $this->assertSame(['real-falls'], Destination::pluck('slug')->all());
        $this->assertSame(['real-kusina'], Restaurant::pluck('slug')->all());
        $this->get('/destinations/sample-falls-1-r11demo')->assertNotFound();

        config(['food_restrictions.demo_mode' => true]);
        $this->assertSame(2, Destination::count());
        $this->assertSame(2, Restaurant::count());
        $demo = Destination::where('slug', 'sample-falls-1-r11demo')->first();
        $this->assertTrue($demo->is_demonstration);
        $this->assertSame(3, $demo->photos()->count());
        $this->assertSame('sample', app(\App\Support\SampleData::class)->status($demo), 'labelled Sample Data everywhere');
    }

    public function test_a_record_failing_any_check_stops_the_whole_load(): void
    {
        $this->write([$this->destination(1), $this->destination(2, ['validation' => $this->validation(false)]), $this->destination(3, ['hours' => 'By arrangement'])],
            [$this->restaurant(1, ['name' => 'Real Kusina'])]);

        $this->assertSame(1, $this->load(['--apply' => true]));
        $this->assertSame(0, Destination::withoutGlobalScopes()->where('is_demonstration', true)->count(), 'nothing was written');
    }

    public function test_missing_pictures_stop_the_load(): void
    {
        $this->write([$this->destination(1)], [], photos: false);

        $this->assertSame(1, $this->load(['--apply' => true]));
        $this->assertSame(0, Destination::withoutGlobalScopes()->where('is_demonstration', true)->count());
    }

    public function test_loading_twice_changes_nothing_and_the_rollback_removes_only_the_expansion(): void
    {
        $this->write([$this->destination(1), $this->destination(2)], [$this->restaurant(1)]);
        $this->load(['--apply' => true]);
        $this->load(['--apply' => true]);

        $this->assertSame(3, Destination::withoutGlobalScopes()->count());
        $this->assertSame(6, \App\Models\ListingPhoto::withoutGlobalScopes()->where('listing_kind', 'destination')->count());
        $this->assertSame(3, \App\Models\AccreditationRecord::query()->where('is_placeholder', true)->count());

        $this->artisan('demo:region11-expansion', ['--rollback' => true])->run();
        $this->assertSame(3, Destination::withoutGlobalScopes()->count(), 'a dry run removes nothing');

        $this->artisan('demo:region11-expansion', ['--rollback' => true, '--apply' => true, '--files' => true])->run();
        $this->assertSame(['real-falls'], Destination::withoutGlobalScopes()->pluck('slug')->all());
        $this->assertSame(['real-kusina'], Restaurant::withoutGlobalScopes()->pluck('slug')->all());
        $this->assertSame(0, \App\Models\ListingPhoto::withoutGlobalScopes()->count());
        $this->assertSame(0, \App\Models\AccreditationRecord::query()->count());
        Storage::disk('public')->assertMissing('listings/region11-demo/sample-falls-1-r11demo/0.webp');
    }

    public function test_rebuilding_embeddings_outside_demonstration_mode_keeps_the_demonstration_vectors(): void
    {
        $this->write([$this->destination(1)], []);
        $this->load(['--apply' => true]);
        $demo = Destination::withoutGlobalScopes()->where('slug', 'sample-falls-1-r11demo')->first();
        DestinationEmbedding::create(['destination_id' => $demo->id, 'model' => 'm', 'dimensions' => 2, 'text_hash' => 'h', 'vector' => [0.1, 0.2]]);

        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['embeddings' => [[0.3, 0.4]]])]);
        config(['services.embeddings.url' => 'http://embeddings.test', 'food_restrictions.demo_mode' => false]);
        app(\App\Services\Embeddings\DestinationEmbeddingService::class)->build();

        $this->assertTrue(DestinationEmbedding::where('destination_id', $demo->id)->exists());
    }

    public function test_demonstration_restaurants_get_dietary_profiles_without_changing_the_real_ones(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        DemoDietaryDataset::flush();
        $before = DemoDietaryDataset::all();

        $this->write([], [$this->restaurant(1), $this->restaurant(2, ['cuisine_type' => 'Vegan']), $this->restaurant(3, ['cuisine_type' => 'Lechon & Roasts']),
            $this->restaurant(4, ['cuisine_type' => 'Korean'])]);
        $this->load(['--apply' => true]);
        DemoDietaryDataset::flush();
        $after = DemoDietaryDataset::all();

        $real = Restaurant::withoutGlobalScopes()->where('slug', 'real-kusina')->value('id');
        $this->assertSame($before[$real], $after[$real], 'a real restaurant keeps its profile');
        $halal = Restaurant::withoutGlobalScopes()->where('slug', 'sample-kusina-1-r11demo')->value('id');
        $vegan = Restaurant::withoutGlobalScopes()->where('slug', 'sample-kusina-2-r11demo')->value('id');
        $this->assertSame('supported', $after[$halal]['states']['halal_certified']['support'], 'a halal cuisine is always dealt a halal profile');
        $this->assertSame('halal_vegan_veg', $after[$halal]['profile'], 'the first in an area offers halal and vegan together');
        $this->assertSame('supported', $after[$vegan]['states']['vegan']['support']);
        foreach (['sample-kusina-3-r11demo', 'sample-kusina-4-r11demo'] as $slug) {
            $states = $after[Restaurant::withoutGlobalScopes()->where('slug', $slug)->value('id')]['states'];
            foreach (['halal_certified', 'pork_free'] as $claim) {
                $this->assertNotSame('supported', $states[$claim]['support'] ?? null, "a pork menu ($slug) never claims $claim");
            }
        }
        $this->assertSame(\App\Models\RestaurantFoodPreference::DEMONSTRATION, $after[$vegan]['states']['vegan']['origin'], 'and it is marked demonstration data');
    }

    public function test_planning_in_demonstration_mode_gets_room_for_the_larger_catalogue(): void
    {
        $limit = fn (string $current) => \App\Services\Recommendation\Itinerary\ItineraryGenerationService::demonstrationMemoryLimit($current);

        $this->assertSame('256M', $limit('128M'), "a small server's default is raised");
        $this->assertSame('256M', $limit('134217728'));
        $this->assertNull($limit('256M'));
        $this->assertNull($limit('1G'), 'a higher limit is never lowered');
        $this->assertNull($limit('-1'), 'nor is an unlimited one');

        $before = ini_get('memory_limit');
        config(['food_restrictions.demo_mode' => false]);
        (new \ReflectionMethod(\App\Services\Recommendation\Itinerary\ItineraryGenerationService::class, 'roomForDemonstrationCatalogue'))->invoke(null);
        $this->assertSame($before, ini_get('memory_limit'), 'ordinary visitors keep the server limit');
    }
}
