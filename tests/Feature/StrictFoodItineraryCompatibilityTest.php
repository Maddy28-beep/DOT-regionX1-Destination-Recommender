<?php

namespace Tests\Feature;

use App\Models\{Destination, Itinerary, Region, Restaurant, TouristPreference};
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use App\Services\Recommendation\RestaurantMealGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StrictFoodItineraryCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = ['lat' => 7.074, 'lng' => 125.615, 'label' => 'Local control origin', 'region' => 'Davao City'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['features.trip_location_v2' => false, 'food_restrictions.demo_mode' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function venue(string $origin = 'verified', array $attrs = []): Restaurant
    {
        $r = Restaurant::create($attrs + ['name' => 'CONTROL ONLY dining [SAMPLE]', 'slug' => uniqid('control-'), 'location' => 'Davao City', 'is_accredited' => true,
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'opening_hours' => '06:00-23:00',
            'latitude' => self::ORIGIN['lat'], 'longitude' => self::ORIGIN['lng']]);
        $r->foodPreferences()->create(['preference' => 'combined_meal', 'status' => 'confirmed', 'support' => 'supported', 'data_origin' => $origin,
            'source_name' => 'CONTROL ONLY review', 'source_url' => 'https://fixture.example/meal', 'checked_on' => '2026-12-10',
            'evidence' => json_encode(['version' => 1, 'statement' => 'CONTROL ONLY meal', 'meal_options' => [[
                'name' => 'CONTROL ONLY papaya accommodation', 'supports' => ['vegan', 'allergy_papaya'], 'contains' => ['rice'],
                'ingredients_reviewed' => true, 'preparation_notes' => 'CONTROL ONLY reviewed preparation',
                'allergens_accommodated' => ['papaya'], 'cross_contact_notes' => 'CONTROL ONLY reviewed cross-contact',
            ]]])]);

        return $r;
    }

    private function plan(): Itinerary
    {
        $p = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Family', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate', 'start_date' => '2026-12-12', 'arrival_time' => '12:00',
            'origin_lat' => self::ORIGIN['lat'], 'origin_lng' => self::ORIGIN['lng'], 'food_restrictions' => ['vegan'], 'food_restrictions_note' => 'Allergic to papaya']);
        $d = Destination::create(['name' => 'CONTROL ONLY park', 'slug' => uniqid('park-'), 'location' => 'Davao City', 'type' => 'Nature & Adventure', 'is_accredited' => true,
            'latitude' => self::ORIGIN['lat'], 'longitude' => self::ORIGIN['lng'], 'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id]);
        $trip = Itinerary::create(['preference_id' => $p->id, 'total_days' => 1, 'generated_at' => now()]);
        app(ItineraryScheduleBuilder::class)->build($trip, [['row' => ['destination' => $d->load('region','tags'), 'drs' => 4], 'distance_km' => 0]], $p, [1 => ['Afternoon']], self::ORIGIN, null);

        return $trip;
    }

    private function lunch(Itinerary $trip)
    {
        return $trip->items()->where('kind','meal')->where('title','like','Lunch%')->firstOrFail();
    }

    public function test_real_new_schema_combined_meal_is_scheduled_without_relaxing_custom_allergy(): void
    {
        $r = $this->venue();
        $meal = $this->lunch($this->plan());
        $this->assertSame($r->id, $meal->restaurant_id);
        $this->assertStringContainsString('papaya', $meal->note);
        $this->assertLessThanOrEqual(30, $meal->travel_max_minutes);
    }

    public function test_synthetic_evidence_is_labelled_and_cached_meal_is_removed_when_off(): void
    {
        $r = $this->venue('demonstration');
        $trip = $this->plan();
        $this->assertSame($r->id, $this->lunch($trip)->restaurant_id);
        $this->assertStringContainsString('Demonstration data', $this->lunch($trip)->note);
        config(['food_restrictions.demo_mode' => false]);
        app(RestaurantMealGuard::class)->validate($trip);
        $this->assertNull($this->lunch($trip)->restaurant_id);
    }

    public function test_overlay_flags_cannot_replace_the_meal_evidence_contract(): void
    {
        $r = $this->venue('demonstration');
        $r->foodPreferences()->delete();
        $this->assertNull($this->lunch($this->plan())->restaurant_id);
    }

    public function test_kept_plan_clears_dedicated_food_columns_and_reconfirmation_prevents_silent_unrestricted_meals(): void
    {
        $this->venue();
        $trip = $this->plan();
        $this->assertNotNull($this->lunch($trip)->restaurant_id);
        app(\App\Services\Itineraries\ItineraryKeep::class)->issue($trip);
        $p = TouristPreference::findOrFail($trip->preference_id);
        $this->assertNull($p->food_restrictions);
        $this->assertNull($p->food_restrictions_note);
        $context = app(\App\Services\Recommendation\FoodRestrictionContext::class)->forPreference($p);
        $this->assertNotEmpty($context['unresolved']);
        $this->assertNull($this->lunch($trip)->restaurant_id);
        $this->assertFalse(\App\Support\HealthNeeds::stated($p, null), 'A reconfirmation marker is not a mobility or access need.');
    }

    public function test_explicit_historical_synthetic_note_is_marked_without_reclassifying_an_ambiguous_real_plan(): void
    {
        config(['food_restrictions.demo_mode' => false]);
        $old = $this->plan();$real = $this->plan();
        $this->lunch($old)->update(['note' => 'Meets vegan (synthetic data).']);
        $migration = require database_path('migrations/2026_12_14_110000_mark_explicit_synthetic_meal_itineraries.php');
        $migration->up();
        $this->assertTrue((bool) Itinerary::withoutGlobalScopes()->findOrFail($old->id)->is_demonstration);
        $this->assertFalse((bool) Itinerary::withoutGlobalScopes()->findOrFail($real->id)->is_demonstration);
        $this->assertSame(2, Itinerary::withoutGlobalScopes()->count());
    }

    public function test_a_legacy_consented_health_allergy_is_not_ignored_when_the_food_selection_says_none(): void
    {
        $this->venue();
        $trip = $this->plan();
        $p = TouristPreference::findOrFail($trip->preference_id);
        $p->update(['food_restrictions' => ['none'], 'food_restrictions_note' => null]);
        $p->healthProfile()->create(['consent' => true, 'other_text' => 'Allergic to peanuts']);
        $context = app(\App\Services\Recommendation\FoodRestrictionContext::class)->forPreference($p);
        $this->assertContains('allergy_peanut', $context['requirements']);
        app(RestaurantMealGuard::class)->validate($trip);
        $this->assertNull($this->lunch($trip)->restaurant_id);
    }

    public function test_a_far_away_venue_cannot_force_a_meal_assignment(): void
    {
        $this->venue('verified', ['latitude' => self::ORIGIN['lat'] + 0.12]);
        $this->assertNull($this->lunch($this->plan())->restaurant_id);
    }

    public function test_a_confirmed_venue_without_hours_on_record_is_used_and_says_to_call_first(): void
    {
        $venue = $this->venue('verified', ['opening_hours' => null]);
        $lunch = $this->lunch($this->plan());
        $this->assertSame($venue->id, $lunch->restaurant_id);
        $this->assertStringContainsString('Opening hours are not on record, so call before you go.', (string) $lunch->note);
    }

    public function test_a_venue_known_to_be_closed_is_still_never_used(): void
    {
        $this->venue('verified', ['opening_hours' => '5:00 PM-10:00 PM']);
        $this->assertNull($this->lunch($this->plan())->restaurant_id);
    }
}
