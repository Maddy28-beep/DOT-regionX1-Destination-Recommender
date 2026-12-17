<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\ItineraryItem;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use App\Support\Geo\SamalCrossing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A journey between Samal and the mainland goes through the Sasa and Babak wharves, and is not made when the island has something to offer. */
class SamalCrossingTest extends TestCase
{
    use RefreshDatabase;

    private const CAMUDMUD = [7.1951079, 125.7130768];

    private const TIBUNGCO = [7.189003, 125.647915];

    public function test_the_distance_across_the_water_goes_through_the_wharves(): void
    {
        $km = SamalCrossing::km(...self::CAMUDMUD, ...self::TIBUNGCO);

        $this->assertEqualsWithDelta(19.0, $km * SamalCrossing::ROAD_FACTOR, 1.5);   // about 7 km as the crow flies, 19 km by road and ferry
        $this->assertEqualsWithDelta($km, SamalCrossing::km(...self::TIBUNGCO, ...self::CAMUDMUD), 0.001);
        $this->assertLessThan(3.0, SamalCrossing::km(...self::CAMUDMUD, ...[7.18, 125.72]));
    }

    public function test_the_side_comes_from_the_position_not_the_province_on_file(): void
    {
        foreach ([[7.1916967, 125.773347], [7.0641222, 125.7351654], [7.0879099, 125.6783511], [7.1351763, 125.6910073], [6.9496144, 125.6691807]] as [$lat, $lng]) {
            $this->assertSame(SamalCrossing::REGION, SamalCrossing::region($lat, $lng, 'Davao del Norte'));
        }
        foreach ([self::TIBUNGCO, [7.0646, 125.608], [7.1225, 125.6578], [7.131731, 125.663388], [7.2353, 125.6427]] as [$lat, $lng]) {
            $this->assertSame('Davao City', SamalCrossing::region($lat, $lng, 'Davao City'));
        }
        $this->assertSame('Davao City', SamalCrossing::region(null, null, 'Davao City'));
    }

    public function test_a_start_on_samal_stays_on_the_island_for_places_the_map_shows_as_near(): void
    {
        $samal = Region::create(['name' => SamalCrossing::REGION]);
        $city = Region::create(['name' => 'Davao City']);
        $place = fn (string $name, array $at, Region $region, float $rating) => Destination::create(['slug' => str($name)->slug(), 'name' => $name, 'location' => $region->name,
            'region_id' => $region->id, 'type' => 'Beach & Leisure', 'is_accredited' => true, 'rating' => $rating, 'review_count' => 10, 'price_tier' => 'Budget-Friendly',
            'hours' => '6:00 AM-6:00 PM', 'latitude' => $at[0], 'longitude' => $at[1]]);
        foreach (range(1, 6) as $i) {
            $place("Island Beach $i", [7.17 - $i * 0.015, 125.72], $samal, 4.0);
            $place("City Beach $i", [7.19 - $i * 0.004, 125.648], $city, 4.0);
        }
        Accommodation::create(['slug' => 'island-inn', 'name' => 'Island Inn', 'location' => 'Samal', 'region_id' => $samal->id, 'type' => 'Hotel', 'is_accredited' => true,
            'rating' => 4, 'review_count' => 1, 'price_tier' => 'Budget-Friendly', 'price_per_night' => 1200, 'latitude' => 7.19, 'longitude' => 125.713]);
        $preference = TouristPreference::create(['travel_days' => 3, 'travel_type' => 'Family', 'budget' => 'Budget-Friendly', 'accommodation_pref' => 'Hotel', 'distance_pref' => 'moderate',
            'transport_pref' => 'tour_operator', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'start_date' => now()->addDays(10)->toDateString(), 'arrival_time' => '08:00',
            'origin_lat' => 7.19, 'origin_lng' => 125.713, 'origin_label' => 'Camudmud']);
        $preference->activities()->create(['activity' => 'Beach & Island']);

        $items = app(ItineraryGenerationService::class)->generate($preference->fresh())->items()->with('destination')->get();

        $names = $items->pluck('destination.name')->filter()->values();
        $this->assertNotEmpty($names);
        $this->assertSame([], $names->filter(fn ($n) => str_starts_with($n, 'City'))->values()->all());
        $this->assertSame([], $items->where('note', ItineraryScheduleBuilder::FERRY_NOTE)->all());
    }

    public function test_the_plan_says_a_journey_has_the_ferry(): void
    {
        $leg = ['kind' => 'travel', 'distance_km' => 20.7, 'travel_min_minutes' => 75, 'travel_max_minutes' => 90];

        $this->assertSame('75–90 min · 20.7 km · with the Sasa–Babak ferry', (new ItineraryItem($leg + ['note' => ItineraryScheduleBuilder::FERRY_NOTE]))->travelBrief());
        $this->assertSame('75–90 min · 20.7 km', (new ItineraryItem($leg))->travelBrief());
    }

    public function test_choosing_places_counts_the_half_hour_of_the_crossing_and_travel_distance_does_not(): void
    {
        $babak = [7.1277, 125.6939];
        $sasa = [7.1574, 125.6350];
        $kaputian = [6.9937, 125.7315];
        $this->assertEqualsWithDelta(11.5, SamalCrossing::kmWithWait(...$babak, ...$sasa) - SamalCrossing::km(...$babak, ...$sasa), 0.001);
        $this->assertSame(SamalCrossing::km(...$babak, ...$kaputian), SamalCrossing::kmWithWait(...$babak, ...$kaputian));
    }
}
