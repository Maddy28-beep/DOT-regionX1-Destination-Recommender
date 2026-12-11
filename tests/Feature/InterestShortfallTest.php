<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\ItineraryItem;
use App\Models\PreferenceActivity;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Support\StopReasons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A Close Proximity trip that starts in the city centre may find only one beach within 5 km, so the planner fills the
 * other days with the best nearby places (churches, museums). The page says so, and each such stop says it was added to
 * fill the days, instead of calling it one of the best matches.
 */
class InterestShortfallTest extends TestCase
{
    use RefreshDatabase;

    // Davao City Hall: the starting point of the trip.
    private const LAT = 7.0646;

    private const LNG = 125.6080;

    private function place(string $name, string $type, float $lat, float $lng): Destination
    {
        return Destination::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => $type,
            'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => null,
            'latitude' => $lat, 'longitude' => $lng, 'hours' => '6:00 AM–7:00 PM',
        ]);
    }

    private function trip(string $distance, array $stops, array $interests = ['Beach & Island']): array
    {
        $pref = TouristPreference::create([
            'travel_days' => 2, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => $distance, 'transport_pref' => 'rental_car',
            'origin_lat' => self::LAT, 'origin_lng' => self::LNG, 'origin_label' => 'Davao City Hall',
        ]);
        foreach ($interests as $interest) {
            PreferenceActivity::create(['preference_id' => $pref->id, 'activity' => $interest]);
        }

        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2, 'generated_at' => now(), 'range_tier_used' => $distance]);
        foreach (array_values($stops) as $i => $stop) {
            ItineraryItem::create([
                'itinerary_id' => $trip->id, 'day_number' => $i + 1, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'activity',
                'title' => $stop->name, 'starts_at' => '09:00:00', 'ends_at' => '11:30:00', 'destination_id' => $stop->id,
            ]);
        }

        return [$trip, $pref];
    }

    private function page(Itinerary $trip, TouristPreference $pref): string
    {
        return $this->withSession([TripPlannerController::ITINERARY_KEY => $trip->id, TripPlannerController::PREFERENCE_KEY => $pref->id])
            ->get(route('plan.itinerary'))->assertOk()->getContent();
    }

    public function test_a_near_trip_with_one_beach_in_range_says_why_the_other_days_use_nearby_places(): void
    {
        $beach = $this->place('City Beach', 'Beach & Leisure', 7.07, 125.62);         // about 1 km away
        $church = $this->place('San Pedro Cathedral', 'Cultural Heritage', 7.065, 125.61);
        $this->place('Far Island Beach', 'Beach & Leisure', 7.05, 125.75);           // about 15 km away: out of range

        [$trip, $pref] = $this->trip('near', [$beach, $church]);
        $html = html_entity_decode($this->page($trip, $pref), ENT_QUOTES);

        $this->assertStringContainsString('data-interest-shortfall', $html);
        $this->assertStringContainsString('Only 1 place matching Beach & Island is within 5 km of your starting point.', $html);
        $this->assertStringContainsString('Your other days use the best nearby places instead.', $html);
        $this->assertStringContainsString('Choose Commutable to include more beaches', $html);
        $this->assertStringContainsString('Added to fill your days; it does not match Beach & Island.', $html);
        $this->assertStringContainsString('Chosen because it matches your interest in Beach & Island.', $html);
    }

    public function test_no_notice_when_every_stop_matches_an_interest(): void
    {
        $a = $this->place('City Beach', 'Beach & Leisure', 7.07, 125.62);
        $b = $this->place('Second Beach', 'Beach & Leisure', 7.06, 125.61);

        [$trip, $pref] = $this->trip('near', [$a, $b]);

        $this->assertStringNotContainsString('data-interest-shortfall', $this->page($trip, $pref));
    }

    public function test_no_notice_on_a_remote_trip_which_has_no_range(): void
    {
        $beach = $this->place('City Beach', 'Beach & Leisure', 7.07, 125.62);
        $church = $this->place('San Pedro Cathedral', 'Cultural Heritage', 7.065, 125.61);

        [$trip, $pref] = $this->trip('far', [$beach, $church]);

        $this->assertStringNotContainsString('data-interest-shortfall', $this->page($trip, $pref));
    }

    public function test_none_in_range_and_a_commutable_trip_suggests_remote(): void
    {
        $church = $this->place('San Pedro Cathedral', 'Cultural Heritage', 7.065, 125.61);
        $museum = $this->place('Museo Dabawenyo', 'Cultural Heritage', 7.07, 125.611);
        $this->place('Distant Beach', 'Beach & Leisure', 6.2, 126.2);                  // over 100 km away

        [$trip, $pref] = $this->trip('moderate', [$church, $museum]);
        $html = html_entity_decode($this->page($trip, $pref), ENT_QUOTES);

        $this->assertStringContainsString('No place matching Beach & Island is within 50 km of your starting point.', $html);
        $this->assertStringContainsString('Choose Remote to include more beaches', $html);
    }

    public function test_two_interests_are_named_with_or(): void
    {
        $church = $this->place('San Pedro Cathedral', 'Cultural Heritage', 7.065, 125.61);
        $pref = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'near']);
        PreferenceActivity::create(['preference_id' => $pref->id, 'activity' => 'Beach & Island']);
        PreferenceActivity::create(['preference_id' => $pref->id, 'activity' => 'Wildlife']);

        $reason = StopReasons::for($church, $pref->fresh());

        $this->assertSame('Added to fill your days; it does not match Beach & Island or Wildlife.', $reason['sentence']);
        $this->assertSame(['One of the best-scoring places nearby'], $reason['facts']);
    }
}
