<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\ContentBased\FoodRestrictionMatch;
use App\Support\FoodRestrictions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Food Restrictions are 5 of the 100 Preference Match points, as a binary match (matched / selected). Where they cannot be judged (None, or
 * nothing known about food near the place) the category is left out and nothing is scored as zero. The score only ranks destinations: it
 * never decides a meal.
 */
class FoodRestrictionPreferenceMatchTest extends TestCase
{
    use RefreshDatabase;

    private function region(): Region
    {
        return Region::firstOrCreate(['name' => 'Davao City']);
    }

    private function place(string $name, float $lat, float $lng): Destination
    {
        return Destination::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City', 'region_id' => $this->region()->id,
            'type' => 'Nature & Leisure', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range',
            'latitude' => $lat, 'longitude' => $lng, 'distance_km' => 5,
        ]);
    }

    private function restaurant(string $name, float $lat, float $lng): Restaurant
    {
        return Restaurant::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City', 'region_id' => $this->region()->id,
            'cuisine_type' => 'Cafe', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => $lat, 'longitude' => $lng,
            'opening_hours' => '6:00 AM–10:00 PM',
        ]);
    }

    private function record(Restaurant $restaurant, string $attribute, string $support = 'supported', string $origin = 'verified'): void
    {
        RestaurantFoodPreference::create([
            'restaurant_id' => $restaurant->id, 'preference' => $attribute, 'support' => $support, 'data_origin' => $origin,
            'status' => ['verified' => 'confirmed', 'declared' => 'declared'][$origin],
            'source_url' => 'https://example.test/evidence', 'source_name' => 'Official page', 'evidence' => 'Listed.', 'checked_on' => '2026-10-01',
            'certifier' => 'Test Certifier', 'certificate_reference' => 'C-1', 'coverage' => 'Whole restaurant', 'valid_from' => '2026-01-01', 'expires_on' => '2027-12-31',
        ]);
    }

    private function match(array $ticked, ?string $note = null): FoodRestrictionMatch
    {
        return new FoodRestrictionMatch(FoodRestrictions::combine($ticked, $note));
    }

    public function test_the_match_is_matched_over_selected_for_the_best_nearby_restaurant(): void
    {
        $park = $this->place('Park', 7.07, 125.60);
        $cafe = $this->restaurant('Halal Cafe', 7.071, 125.601);
        $this->record($cafe, 'halal_certified');

        $this->assertSame(1.0, $this->match(['halal'])->forDestination($park));
        $this->assertSame(0.5, $this->match(['halal', 'vegan'])->forDestination($park), 'halal matched, vegan not: 1 of 2');
        $this->assertSame(0.5, $this->match(['halal'], 'allergic to peanuts')->forDestination($park));
    }

    public function test_none_or_no_selection_does_not_apply_and_cannot_penalise(): void
    {
        $park = $this->place('Park', 7.07, 125.60);
        $this->record($this->restaurant('Cafe', 7.071, 125.601), 'halal_certified');

        $this->assertNull($this->match(['none'])->forDestination($park));
        $this->assertNull($this->match([])->forDestination($park));
        $this->assertFalse($this->match(['none'])->applies());
    }

    public function test_a_place_with_no_dietary_information_near_it_is_left_out_not_scored_zero(): void
    {
        $far = $this->place('Far Park', 7.40, 125.90);
        $this->record($this->restaurant('Cafe', 7.071, 125.601), 'halal_certified');
        $unknownOnly = $this->place('Quiet Park', 7.20, 125.60);
        $this->restaurant('Plain Diner', 7.2005, 125.6005);

        $this->assertNull($this->match(['halal'])->forDestination($far), 'the only informed restaurant is out of reach');
        $this->assertNull($this->match(['halal'])->forDestination($unknownOnly), 'a restaurant with nothing on file says nothing');
    }

    public function test_a_declared_record_is_not_a_match_by_default_and_a_ruled_out_restaurant_is_not_counted(): void
    {
        $park = $this->place('Park', 7.07, 125.60);
        $this->record($this->restaurant('Declared Cafe', 7.071, 125.601), 'halal_certified', 'supported', 'declared');
        $this->assertSame(0.0, $this->match(['halal'])->forDestination($park));

        $park2 = $this->place('Park Two', 7.30, 125.60);
        $this->record($this->restaurant('Pork House', 7.301, 125.601), 'halal_certified', 'not_supported');
        $this->assertNull($this->match(['halal'])->forDestination($park2), 'a restaurant a record rules out is never counted');
    }

    public function test_contribution_is_the_match_times_five_and_the_weights_stay_at_one_hundred(): void
    {
        $weights = (new \ReflectionClass(ContentBasedRecommendationService::class))->getReflectionConstant('PM_WEIGHTS')->getValue();

        $this->assertSame(100, array_sum($weights));
        $this->assertSame(5, $weights['food_restrictions']);
        $this->assertSame(2.5, 0.5 * $weights['food_restrictions']);
    }

    private function pm(array $food, array $answers = []): array
    {
        $preference = new TouristPreference($answers + [
            'travel_days' => 2, 'travel_type' => 'Family', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'near', 'food_restrictions' => $food,
        ]);
        $preference->setRelation('activities', collect());
        $preference->setRelation('amenities', collect());

        return app(ContentBasedRecommendationService::class)->rank($preference)->mapWithKeys(fn ($r) => [$r['destination']->name => $r['pm']])->all();
    }

    public function test_the_category_moves_the_preference_match_and_the_unjudged_place_keeps_the_same_scale(): void
    {
        $near = $this->place('Near Park', 7.07, 125.60);
        $this->place('Elsewhere Park', 7.40, 125.90);
        $this->record($this->restaurant('Halal Cafe', 7.071, 125.601), 'halal_certified');

        $none = $this->pm(['none']);
        $halal = $this->pm(['halal']);
        $both = $this->pm(['halal', 'vegan']);

        $this->assertEqualsWithDelta($none['Elsewhere Park'], $halal['Elsewhere Park'], 1e-9, 'not applicable: identical to None');
        $this->assertGreaterThan($none['Near Park'] - 1e-9, $halal['Near Park'], 'a full match never scores below the same place with None... when the rest scores below it');
        $this->assertGreaterThan($both['Near Park'], $halal['Near Park'], '1 of 1 matched scores higher than 1 of 2');
        $this->assertLessThanOrEqual(5.0, $halal['Near Park']);
    }

    public function test_a_high_score_never_puts_an_unconfirmed_restaurant_in_a_meal(): void
    {
        // The score ranks destinations; whether a restaurant may be a meal stop is a separate yes/no (FoodRestrictions::fit()['full']).
        $cafe = $this->restaurant('Unconfirmed Cafe', 7.071, 125.601);
        $this->record($cafe, 'halal_certified', 'supported', 'declared');
        $fit = FoodRestrictions::fit($cafe, FoodRestrictions::combine(['halal'], null), \App\Support\DietaryInformation::statesFor([$cafe->id])[$cafe->id]);

        $this->assertFalse($fit['full']);
        $this->assertSame(0.0, $fit['fit']);
    }
}
