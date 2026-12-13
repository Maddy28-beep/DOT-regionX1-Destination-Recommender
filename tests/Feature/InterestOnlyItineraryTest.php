<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\ContentBased\InterestCoverage;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A trip holds only places of the interests the traveller picked: someone who asked for the beach is never sent to a
 * nature park, a farm or a museum to fill the days.
 */
class InterestOnlyItineraryTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<int, string>  $tags */
    private function place(string $name, string $type, float $lat, float $lng, array $tags = []): Destination
    {
        $place = Destination::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => $type,
            'is_accredited' => true, 'rating' => 4.5, 'review_count' => 5, 'price_tier' => 'Free',
            'latitude' => $lat, 'longitude' => $lng, 'hours' => '6:00 AM–7:00 PM',
        ]);
        foreach ($tags as $tag) {
            $place->tags()->create(['kind' => 'category', 'value' => $tag]);
        }

        return $place;
    }

    /** @param  array<int, string>  $interests */
    private function preference(array $interests, string $distance = 'near', int $days = 2): TouristPreference
    {
        $preference = TouristPreference::create([
            'travel_days' => $days, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => $distance, 'transport_pref' => 'personal_car',
            'origin_lat' => 7.0646, 'origin_lng' => 125.6080, 'origin_label' => 'Davao City Hall',
        ]);
        foreach ($interests as $interest) {
            $preference->activities()->create(['activity' => $interest]);
        }

        return $preference;
    }

    /** @return array<int, string> */
    private function types(Itinerary $trip): array
    {
        return $trip->items->where('kind', 'activity')->whereNotNull('destination_id')
            ->map(fn ($item) => $item->destination->type)->unique()->sort()->values()->all();
    }

    private function catalogue(): void
    {
        // One beach in the close range; everything else in it is something the traveller did not ask for.
        $this->place('City Beach', 'Beach & Leisure', 7.070, 125.620);
        $this->place('City Waterfall', 'Nature & Adventure', 7.066, 125.610);
        $this->place('City Garden', 'Nature & Leisure', 7.067, 125.611);
        $this->place('City Trail', 'Adventure & Hiking', 7.068, 125.612);
        $this->place('City Museum', 'Cultural Heritage', 7.069, 125.613);
        $this->place('City Farm', 'Farm Tourism', 7.065, 125.609);
        // More beaches, a little farther than the close range.
        $this->place('North Beach', 'Beach & Leisure', 7.120, 125.660);
        $this->place('South Beach', 'Beach & Surfing', 7.010, 125.560);
        $this->place('East Beach', 'Beach & Leisure', 7.125, 125.665);
    }

    public function test_a_beach_trip_holds_only_beaches(): void
    {
        $this->catalogue();

        foreach (['near', 'moderate', 'far'] as $distance) {
            $trip = app(ItineraryGenerationService::class)->generate($this->preference(['Beach & Island'], $distance));
            $types = $this->types($trip);

            $this->assertNotEmpty($types, $distance);
            $this->assertSame([], array_values(array_diff($types, ['Beach & Leisure', 'Beach & Surfing'])), $distance);
        }
    }

    public function test_a_range_with_too_few_beaches_widens_to_more_beaches_instead_of_filling_with_other_places(): void
    {
        $this->catalogue();

        $trip = app(ItineraryGenerationService::class)->generate($this->preference(['Beach & Island']));

        $this->assertTrue($trip->range_widened);
        $this->assertSame('moderate', $trip->range_tier_used);
        $this->assertGreaterThan(1, $trip->items->where('kind', 'activity')->whereNotNull('destination_id')->count());
    }

    public function test_the_days_stay_free_when_no_other_beach_exists(): void
    {
        $this->place('City Beach', 'Beach & Leisure', 7.070, 125.620);
        $this->place('City Waterfall', 'Nature & Adventure', 7.066, 125.610);
        $this->place('City Museum', 'Cultural Heritage', 7.069, 125.613);

        $trip = app(ItineraryGenerationService::class)->generate($this->preference(['Beach & Island'], 'near', 3));

        $this->assertSame(['City Beach'], $trip->items->where('kind', 'activity')->whereNotNull('destination_id')
            ->map(fn ($item) => $item->destination->name)->unique()->values()->all());
    }

    public function test_two_interests_allow_both_and_nothing_else(): void
    {
        $this->catalogue();

        $ranked = app(ContentBasedRecommendationService::class)->rank($this->preference(['Beach & Island', 'Cultural Heritage'], 'far'));
        $types = $ranked->map(fn ($row) => $row['destination']->type)->unique()->sort()->values()->all();

        $this->assertSame(['Beach & Leisure', 'Beach & Surfing', 'Cultural Heritage'], $types);
    }

    public function test_no_interest_picked_leaves_the_whole_catalogue(): void
    {
        $this->catalogue();

        $this->assertCount(9, app(ContentBasedRecommendationService::class)->rank($this->preference([], 'far')));
    }

    public function test_a_mangrove_walk_with_a_seaside_tag_is_not_a_beach(): void
    {
        $mangrove = $this->place('Mangrove Walk', 'Nature & Leisure', 7.07, 125.62, ['Nature', 'Turtle Sanctuary']);
        $viewpoint = $this->place('Headland Viewpoint', 'Nature & Leisure', 7.07, 125.62, ['Nature', 'Beach']);
        $beach = $this->place('Untagged Beach', 'Beach & Leisure', 7.07, 125.62);

        $this->assertFalse(InterestCoverage::covers($mangrove, 'Beach & Island'));
        $this->assertFalse(InterestCoverage::covers($viewpoint, 'Beach & Island'));
        $this->assertTrue(InterestCoverage::covers($mangrove, 'Nature & Adventure'));
        $this->assertTrue(InterestCoverage::covers($beach, 'Beach & Island'));
    }

    public function test_a_given_list_of_places_is_scored_as_it_is(): void
    {
        // The similar-place swaps hand in their own list and only want it labelled.
        $this->catalogue();

        $this->assertCount(9, app(ContentBasedRecommendationService::class)->rank($this->preference(['Beach & Island'], 'far'), Destination::with('tags')->get()));
    }

    public function test_a_widened_range_reaches_only_as_far_as_the_trip_needs(): void
    {
        // Nothing in the close range. Twenty beaches to the north from about 7 km out, each a little farther than the last.
        foreach (range(1, 20) as $i) {
            $this->place('Beach '.$i, 'Beach & Leisure', 7.13 + $i * 0.015, 125.6080);
        }

        $service = app(ContentBasedRecommendationService::class);
        $names = $service->rank($this->preference(['Beach & Island'], 'near', 1))->map(fn ($row) => $row['destination']->name)->sort()->values()->all();

        $this->assertTrue($service->lastRangeWidened);
        $this->assertEqualsCanonicalizing(array_map(fn ($i) => 'Beach '.$i, range(1, 6)), $names);
    }
}
