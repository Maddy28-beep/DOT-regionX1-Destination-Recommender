<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\Destination;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use App\Support\PlanFitNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The traveller chose a close range, but the places inside it only open in the afternoon: the plan must not start with
 * hours of free time. The closest places that are open take the morning, and the page says they are beyond the chosen distance.
 */
class MorningGapFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const CENTRE = [7.0731, 125.6128];

    private ?Region $region = null;

    private function place(string $slug, float $lat, float $lng, ?string $hours): Destination
    {
        $this->region ??= Region::create(['name' => 'Davao City']);
        $region = $this->region;

        return Destination::create([
            'slug' => $slug, 'name' => ucfirst($slug), 'location' => 'Davao', 'region_id' => $region->id, 'type' => 'Nature & Adventure',
            'is_accredited' => true, 'rating' => 4, 'review_count' => 0, 'price_tier' => 'Mid-range', 'operating_status' => 'open',
            'latitude' => $lat, 'longitude' => $lng, 'hours' => $hours,
        ]);
    }

    private function trip(string $distance = 'near'): TouristPreference
    {
        $preference = TouristPreference::create([
            'travel_days' => 1, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => $distance,
            'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'arrival_time' => '08:00:00', 'transport_pref' => 'personal_car',
            'variation' => 0, 'duration_days' => 1, 'origin_label' => 'Davao City centre', 'origin_lat' => self::CENTRE[0], 'origin_lng' => self::CENTRE[1],
            'place_of_origin' => 'Manila',
        ]);
        $preference->activities()->create(['activity' => 'Nature & Adventure']);

        return $preference->fresh();
    }

    /** Two places 3-5 km away that open at 1 PM, two further places (15-20 km) that are open all day. */
    private function seedAfternoonOnlyNearbyAndOpenFarther(): void
    {
        $this->place('near-a', 7.09, 125.63, '1:00 PM - 6:00 PM');
        $this->place('near-b', 7.10, 125.64, '1:00 PM - 6:00 PM');
        $this->place('far-open-a', 7.20, 125.60, '8:00 AM-5:00 PM');
        $this->place('far-open-b', 7.22, 125.62, '8:00 AM-5:00 PM');
    }

    public function test_a_close_range_with_only_afternoon_places_still_gets_a_morning_stop(): void
    {
        $this->seedAfternoonOnlyNearbyAndOpenFarther();

        $itinerary = app(ItineraryGenerationService::class)->generate($this->trip());
        $rows = $itinerary->items()->orderBy('sort_order')->get();

        $this->assertTrue($itinerary->range_widened, 'the range widens because the places inside it are shut in the morning');
        $this->assertNotNull($rows->firstWhere('kind', 'activity'));
        $this->assertTrue($rows->firstWhere('kind', 'activity')->destination->hours === '8:00 AM-5:00 PM', 'the first stop is one that is open in the morning');
        $this->assertNull($rows->firstWhere('title', 'Free time before the outing'), 'no hours of free time before the first stop');
    }

    public function test_the_range_is_not_widened_when_enough_places_are_open_in_the_morning(): void
    {
        $this->place('near-a', 7.09, 125.63, '8:00 AM-5:00 PM');
        $this->place('near-b', 7.085, 125.62, null);   // within 5 km by road, not only on the map
        $this->place('far-open', 7.20, 125.60, '8:00 AM-5:00 PM');

        $itinerary = app(ItineraryGenerationService::class)->generate($this->trip());

        $this->assertFalse($itinerary->range_widened);
        $this->assertNull(PlanFitNotices::beyondDistance($itinerary, $this->trip()));
    }

    public function test_the_notice_names_the_stops_beyond_the_chosen_distance(): void
    {
        $this->seedAfternoonOnlyNearbyAndOpenFarther();
        $preference = $this->trip();

        $itinerary = app(ItineraryGenerationService::class)->generate($preference);
        $beyond = PlanFitNotices::beyondDistance($itinerary, $preference);

        $this->assertNotNull($beyond);
        $this->assertSame((int) ContentBasedRecommendationService::radiusKm('near', 'personal_car'), $beyond['radius_km']);
        $this->assertGreaterThan($beyond['radius_km'], $beyond['nearest_km']);
        $this->assertContains('Far-open-a', array_column($beyond['stops'], 'name'));
    }

    public function test_the_interest_notice_names_an_interest_no_stop_covers(): void
    {
        $this->place('only-nature', 7.09, 125.63, null);
        $preference = $this->trip();
        $preference->activities()->create(['activity' => 'Wildlife']);

        $itinerary = app(ItineraryGenerationService::class)->generate($preference->fresh());
        $fit = PlanFitNotices::interestFit($itinerary, $preference->fresh());

        $this->assertNotNull($fit);
        $this->assertSame(['Wildlife'], $fit['missing']);
    }

    public function test_a_closed_place_is_never_brought_in_to_fill_the_morning(): void
    {
        $this->place('near-a', 7.09, 125.63, '1:00 PM - 6:00 PM');
        $closed = $this->place('far-closed', 7.20, 125.60, '8:00 AM-5:00 PM');
        $closed->update(['operating_status' => 'closed']);

        $itinerary = app(ItineraryGenerationService::class)->generate($this->trip());

        $this->assertNull($itinerary->items()->where('destination_id', $closed->id)->first());
    }

    public function test_the_itinerary_page_tags_each_stop_beyond_the_distance_without_a_banner(): void
    {
        $this->seedAfternoonOnlyNearbyAndOpenFarther();
        $preference = $this->trip();
        $itinerary = app(ItineraryGenerationService::class)->generate($preference);

        $response = $this->withSession([TripPlannerController::ITINERARY_KEY => $itinerary->id, TripPlannerController::PREFERENCE_KEY => $preference->id])
            ->get(route('plan.itinerary'));

        $response->assertOk();
        $response->assertDontSee('id="beyond-distance-notice"', false); // the banner was removed; the per-stop tag stays
        $response->assertSee('Beyond your distance');
    }

    public function test_the_itinerary_page_has_no_distance_banner_when_every_stop_is_inside_the_range(): void
    {
        $this->place('near-a', 7.09, 125.63, '8:00 AM-5:00 PM');
        $this->place('near-b', 7.085, 125.62, null);   // within 5 km by road, not only on the map
        $preference = $this->trip();
        $itinerary = app(ItineraryGenerationService::class)->generate($preference);

        $response = $this->withSession([TripPlannerController::ITINERARY_KEY => $itinerary->id, TripPlannerController::PREFERENCE_KEY => $preference->id])
            ->get(route('plan.itinerary'));

        $response->assertOk();
        $response->assertDontSee('id="beyond-distance-notice"', false);
        $response->assertDontSee('Beyond your distance');
    }
}
