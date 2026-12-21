<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Found in QA (December 2026): a traveller landing in Tagum at 9 PM was sent two and a half hours to a stay of the asked
 * price band, arriving after midnight, while stays of a lower band stood next to where the trip starts. The first and last
 * nights may now use a stay near the start, never a dearer one than allowed, and the plan says when it is below the band.
 */
class FirstNightNearTheStartTest extends TestCase
{
    use RefreshDatabase;

    private const TAGUM = ['lat' => 7.4409, 'lng' => 125.8128, 'region' => null];

    private function stay(string $name, float $lat, float $lng, float $nightly): Accommodation
    {
        return Accommodation::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => 'Hotel', 'is_accredited' => true,
            'rating' => 0, 'review_count' => 0, 'price_tier' => null, 'price_per_night' => $nightly, 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    private function preference(string $budget, string $distance = 'moderate'): TouristPreference
    {
        return TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Solo', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time visitor',
            'budget' => $budget, 'accommodation_pref' => 'Any', 'distance_pref' => $distance,
        ]);
    }

    private function nearTheStart($offered, $open, TouristPreference $preference): array
    {
        $service = app(ItineraryGenerationService::class);
        $origin = new \ReflectionProperty(ItineraryGenerationService::class, 'tripOrigin');
        $origin->setAccessible(true);
        $origin->setValue($service, self::TAGUM);
        $m = new \ReflectionMethod(ItineraryGenerationService::class, 'withStaysNearTheStart');
        $m->setAccessible(true);

        return $m->invoke($service, collect($offered), collect($open), $preference)->pluck('name')->sort()->values()->all();
    }

    public function test_a_stay_near_the_start_is_also_offered_when_the_asked_band_is_far_away(): void
    {
        $far = $this->stay('Grand Hotel in Davao', 7.07, 125.61, 8000);
        $near = $this->stay('Hotel in Tagum', 7.445, 125.815, 2800);

        $this->assertSame(['Grand Hotel in Davao', 'Hotel in Tagum'], $this->nearTheStart([$far], [$far, $near], $this->preference('Premium')));
    }

    public function test_nothing_is_added_when_an_offered_stay_is_already_near_the_start(): void
    {
        $here = $this->stay('Grand Hotel in Tagum', 7.442, 125.811, 8000);
        $near = $this->stay('Hotel in Tagum', 7.445, 125.815, 2800);

        $this->assertSame(['Grand Hotel in Tagum'], $this->nearTheStart([$here], [$here, $near], $this->preference('Premium')));
    }

    public function test_a_near_stay_dearer_than_allowed_is_never_added(): void
    {
        $far = $this->stay('Budget Inn in Davao', 7.07, 125.61, 1500);
        $dear = $this->stay('Grand Hotel in Tagum', 7.445, 125.815, 8000);

        $this->assertSame(['Budget Inn in Davao'], $this->nearTheStart([$far], [$far, $dear], $this->preference('Budget-Friendly')));
    }

    public function test_a_remote_trip_keeps_its_own_planner(): void
    {
        $far = $this->stay('Grand Hotel in Davao', 7.07, 125.61, 8000);
        $near = $this->stay('Hotel in Tagum', 7.445, 125.815, 2800);

        $this->assertSame(['Grand Hotel in Davao'], $this->nearTheStart([$far], [$far, $near], $this->preference('Premium', 'far')));
    }
}
