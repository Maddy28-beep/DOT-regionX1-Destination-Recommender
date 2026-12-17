<?php

namespace Tests\Feature;

use App\Models\{Accommodation, Destination, Itinerary, Region, TouristPreference};
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DailyAnchorAlternativesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['travel.road_distances' => false]); // the made-up positions below are spaced for the straight-line estimate
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function exercise(array $candidates, array $blocked): array
    {
        Carbon::setTestNow('2026-12-10');
        $region = Region::firstOrCreate(['name' => 'Davao Oriental']);
        $hotel = Accommodation::create(['name' => 'CONTROL ONLY Mati hotel', 'slug' => 'control-mati-hotel', 'location' => 'Mati City', 'type' => 'Hotel',
            'is_accredited' => true, 'region_id' => $region->id, 'latitude' => 6.95, 'longitude' => 126.21]);
        $pref = TouristPreference::create(['travel_days' => 2, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'distance_pref' => 'moderate', 'accommodation_pref' => 'Hotel', 'start_date' => '2026-12-12']);
        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2, 'generated_at' => now()]);
        $place = fn ($name, $lat, $lng) => Destination::create(['name' => $name, 'slug' => str($name)->slug(), 'location' => 'Region XI', 'type' => 'Nature & Leisure',
            'is_accredited' => true, 'region_id' => $region->id, 'price_tier' => 'Mid-range', 'latitude' => $lat, 'longitude' => $lng, 'hours' => '8:00 AM–6:00 PM']);
        $base = ['row' => ['destination' => $place('CONTROL ONLY initial Davao stop', 7.07, 125.61), 'pm' => 4.5], 'distance_km' => 0];
        $pool = collect($candidates)->map(fn ($row) => ['destination' => $place(...$row), 'pm' => 4.5]);
        $attempts = [];
        $build = function (array $sequence) use ($trip, $hotel, $blocked, &$attempts) {
            $trip->items()->create(['day_number' => 1, 'sort_order' => 0, 'slot' => 'Morning', 'kind' => 'activity', 'title' => 'Original stop', 'destination_id' => $sequence[0]['row']['destination']->id]);
            $trip->items()->create(['day_number' => 2, 'sort_order' => 0, 'slot' => 'Morning', 'kind' => 'baseline', 'title' => 'Start at hotel', 'accommodation_id' => $hotel->id, 'starts_at' => '08:00']);
            $placed = false;
            foreach (array_slice($sequence, 1) as $entry) {
                $name = $entry['row']['destination']->name;
                $attempts[] = $name;
                if (!in_array($name, $blocked, true)) {
                    $trip->items()->create(['day_number' => 2, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'activity', 'title' => $name, 'destination_id' => $entry['row']['destination']->id, 'starts_at' => '09:00', 'ends_at' => '11:00']);
                    $placed = true;
                }
            }
            if (!$placed) $trip->items()->create(['day_number' => 2, 'sort_order' => 2, 'slot' => 'Afternoon', 'kind' => 'free', 'title' => 'Free time', 'starts_at' => '08:00', 'ends_at' => '17:00']);
        };
        $built = [$base];$build($built);$stays = [1 => ['listing' => $hotel]];$notices = [];
        $method = new \ReflectionMethod(ItineraryGenerationService::class, 'fillOpenSlots');
        $result = $method->invokeArgs(app(ItineraryGenerationService::class), [$trip, $build, $built, $pool, [1 => ['Morning'], 2 => ['Morning']],
            ['lat' => 7.07, 'lng' => 125.61], $pref, &$stays, &$notices]);
        Carbon::setTestNow();

        return [$result, $attempts, $trip];
    }

    public function test_hotel_anchor_filters_original_city_candidates_before_the_attempt_limit(): void
    {
        $pool = [];
        foreach (range(1, 12) as $i) $pool[] = ['CONTROL ONLY distant original '.$i, 7.07 + $i / 10000, 125.61];
        $pool[] = ['CONTROL ONLY near Mati hotel', 6.952, 126.21];
        [$result, $attempts, $trip] = $this->exercise($pool, []);
        $this->assertCount(2, $result);
        $this->assertSame(['CONTROL ONLY near Mati hotel'], $attempts);
        $this->assertSame(1, $trip->items()->where('day_number', 2)->where('kind', 'activity')->count());
    }

    public function test_failed_candidates_are_not_retried_and_a_later_feasible_alternative_is_found_within_budget(): void
    {
        $pool = [];$blocked = [];
        foreach (range(1, 6) as $i) {$blocked[] = $name = 'CONTROL ONLY blocked '.$i;$pool[] = [$name, 6.95 + $i / 10000, 126.21];}
        $pool[] = ['CONTROL ONLY seventh feasible', 6.952, 126.21];
        [$result, $attempts] = $this->exercise($pool, $blocked);
        $this->assertCount(2, $result);
        $this->assertContains('CONTROL ONLY seventh feasible', $attempts);
        $this->assertSame($attempts, array_values(array_unique($attempts)), 'No failed candidate consumes both passes.');
        $this->assertLessThanOrEqual(14, count($attempts));
    }
}
