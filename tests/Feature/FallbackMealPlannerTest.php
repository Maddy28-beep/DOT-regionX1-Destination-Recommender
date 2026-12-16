<?php

namespace Tests\Feature;

use App\Models\{Destination, Itinerary, Region, Restaurant, TouristPreference};
use App\Services\Recommendation\FallbackMealPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FallbackMealPlannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Asia/Manila'));
        config(['food_restrictions.demo_mode' => true]);
    }

    private function scenario(bool $slack = true, bool $synthetic = false): array
    {
        $region = Region::create(['name' => 'Davao City']);
        $p = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure',
            'visitor_type' => 'First-time Visitor', 'start_date' => '2026-12-13', 'arrival_time' => '07:00',
            'origin_lat' => 7.074, 'origin_lng' => 125.615, 'distance_pref' => 'moderate', 'transport_pref' => 'personal_car',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'food_restrictions' => ['vegan'], 'food_restrictions_note' => 'Allergic to papaya']);
        $trip = Itinerary::create(['preference_id' => $p->id, 'total_days' => 1, 'generated_at' => now()]);
        $r = Restaurant::create(['name' => 'CONTROL ONLY breakfast', 'slug' => 'control-breakfast', 'location' => 'Davao City',
            'region_id' => $region->id, 'is_accredited' => true, 'is_demonstration' => $synthetic,
            'latitude' => 7.074, 'longitude' => 125.615, 'opening_hours' => '7:30 AM-9:00 PM', 'price_tier' => 'Mid-range']);
        $r->foodPreferences()->create(['preference' => 'combined_meal', 'status' => 'confirmed', 'support' => 'supported',
            'data_origin' => $synthetic ? 'demonstration' : 'verified', 'source_name' => 'CONTROL ONLY source',
            'source_url' => 'https://fixture.example/menu', 'checked_on' => today('Asia/Manila'),
            'evidence' => json_encode(['version' => 1, 'statement' => 'CONTROL ONLY reviewed recipe', 'meal_options' => [[
                'name' => 'CONTROL ONLY rice meal', 'supports' => ['vegan', 'allergy_papaya'], 'contains' => ['rice'],
                'ingredients_reviewed' => true, 'preparation_notes' => 'CONTROL ONLY reviewed preparation',
                'allergens_accommodated' => ['papaya'], 'cross_contact_notes' => 'CONTROL ONLY reviewed handling',
            ]]])]);
        $park = Destination::create(['name' => 'CONTROL ONLY park', 'slug' => 'control-park', 'location' => 'Davao City',
            'region_id' => $region->id, 'is_accredited' => true, 'latitude' => 7.074, 'longitude' => 125.615, 'type' => 'Nature & Adventure']);
        $trip->items()->create(['day_number' => 1, 'slot' => 'Morning', 'sort_order' => 0, 'kind' => 'baseline', 'title' => 'Start', 'starts_at' => '07:00']);
        $breakfast = $trip->items()->create(['day_number' => 1, 'slot' => 'Morning', 'sort_order' => 1, 'kind' => 'meal', 'title' => 'Breakfast break (your choice)', 'starts_at' => '07:00', 'ends_at' => '08:00']);
        $travel = $trip->items()->create(['day_number' => 1, 'slot' => 'Morning', 'sort_order' => 2, 'kind' => 'travel', 'title' => 'Travel to park', 'starts_at' => '08:00', 'travel_max_minutes' => 30, 'travel_min_minutes' => 15]);
        $activity = $trip->items()->create(['day_number' => 1, 'slot' => 'Morning', 'sort_order' => 3, 'kind' => 'activity', 'title' => 'Explore park',
            'starts_at' => $slack ? '09:00' : '08:30', 'ends_at' => '11:30', 'destination_id' => $park->id]);
        return compact('p', 'trip', 'r', 'breakfast', 'travel', 'activity');
    }

    public function test_breakfast_uses_real_slack_for_a_later_opening_without_moving_the_activity(): void
    {
        extract($this->scenario());
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($r->id, $breakfast->fresh()->restaurant_id);
        $this->assertSame('07:30:00', $breakfast->fresh()->starts_at);
        $this->assertSame('08:30:00', $travel->fresh()->starts_at);
        $this->assertSame('09:00:00', Carbon::parse($activity->fresh()->starts_at)->format('H:i:s'));
        $this->assertTrue($breakfast->fresh()->meal_match['fallback_recovered']);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame('08:30:00', $travel->fresh()->starts_at, 'Recovery is idempotent.');
    }

    public function test_a_longer_meal_takes_its_time_from_the_free_time_and_leaves_the_journey_after_it_alone(): void
    {
        extract($this->scenario());
        $add = fn (int $order, string $kind, string $title, string $from, ?string $to) => $trip->items()->create(['day_number' => 1, 'slot' => 'Afternoon',
            'sort_order' => $order, 'kind' => $kind, 'title' => $title, 'starts_at' => $from, 'ends_at' => $to, 'travel_max_minutes' => $kind === 'travel' ? 15 : null]);
        $add(10, 'meal', 'Lunch break (your choice)', '12:00', '13:00');
        $free = $add(11, 'free', 'Free time until 2:45 PM', '13:00', '14:45');
        $home = $add(12, 'travel', 'Travel home', '14:45', null);
        $items = $trip->items()->orderBy('sort_order')->get()->values();
        $index = $items->search(fn ($row) => str_starts_with((string) $row->title, 'Lunch'));
        $move = new \ReflectionMethod(FallbackMealPlanner::class, 'moveFollowingTravel');

        $move->invoke(app(FallbackMealPlanner::class), $items, $index, 30);
        $this->assertSame('13:30:00', Carbon::parse($free->fresh()->starts_at)->format('H:i:s'));
        $this->assertSame('14:45:00', Carbon::parse($home->fresh()->starts_at)->format('H:i:s'));

        $move->invoke(app(FallbackMealPlanner::class), $trip->items()->orderBy('sort_order')->get()->values(), $index, 90);
        $this->assertNull($free->fresh(), 'used up');
        $this->assertSame('15:00:00', Carbon::parse($home->fresh()->starts_at)->format('H:i:s'), 'only the minutes the free time could not take in');
    }

    /** The scenario's day with breakfast already at the only restaurant near, then dinner and the night at the same place. */
    private function dayWithDinner(): array
    {
        $day = $this->scenario();
        app(FallbackMealPlanner::class)->recover($day['trip'], $day['p']);
        $day['dinner'] = $day['trip']->items()->create(['day_number' => 1, 'slot' => 'Evening', 'sort_order' => 4, 'kind' => 'meal',
            'title' => 'Dinner break (your choice)', 'starts_at' => '18:30', 'ends_at' => '19:30']);
        $day['trip']->items()->create(['day_number' => 1, 'slot' => 'Evening', 'sort_order' => 5, 'kind' => 'overnight', 'title' => 'Overnight stay', 'starts_at' => '20:00']);

        return $day;
    }

    public function test_dinner_is_left_open_with_the_reason_rather_than_repeating_breakfast(): void
    {
        extract($this->dayWithDinner());
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($r->id, $breakfast->fresh()->restaurant_id);
        $this->assertNull($dinner->fresh()->restaurant_id);
        $this->assertStringContainsString('You already eat at CONTROL ONLY breakfast this day', $dinner->fresh()->note);
    }

    public function test_dinner_takes_longer_to_reach_another_restaurant_rather_than_repeating_breakfast(): void
    {
        extract($this->dayWithDinner());
        $farther = $r->replicate()->fill(['name' => 'CONTROL ONLY dinner', 'slug' => 'control-dinner', 'latitude' => 7.129]); // about 6 km
        $farther->save();
        $farther->foodPreferences()->save($r->foodPreferences()->first()->replicate());
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $meal = $dinner->fresh();
        $this->assertSame($farther->id, $meal->restaurant_id);
        $this->assertGreaterThan(30, $meal->travel_max_minutes);
        $this->assertLessThanOrEqual(60, $meal->travel_max_minutes);
        $this->assertSame('20:00:00', Carbon::parse($meal->ends_at)->format('H:i:s'), '90 minutes, so there is still time to eat');
    }

    public function test_a_dinner_repeating_an_earlier_day_moves_to_a_new_place_only_when_one_is_in_reach(): void
    {
        extract($this->dayWithDinner());
        $trip->items()->where('day_number', 1)->whereKeyNot($breakfast->id)->update(['day_number' => 2]);
        $dinner->update(['title' => 'Dinner — '.$r->name, 'restaurant_id' => $r->id, 'note' => $breakfast->fresh()->note,
            'travel_min_minutes' => 0, 'travel_max_minutes' => 0, 'distance_km' => 0]);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($r->id, $dinner->fresh()->restaurant_id, 'nothing new in reach: the dinner is left as it was');

        $farther = $r->replicate()->fill(['name' => 'CONTROL ONLY dinner', 'slug' => 'control-dinner', 'latitude' => 7.129]);
        $farther->save();
        $farther->foodPreferences()->save($r->foodPreferences()->first()->replicate());
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($farther->id, $dinner->fresh()->restaurant_id);
        $this->assertSame($r->id, $breakfast->fresh()->restaurant_id);
    }

    public function test_opening_hours_are_not_relaxed_when_the_fixed_visit_leaves_no_slack(): void
    {
        extract($this->scenario(false));
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNull($breakfast->fresh()->restaurant_id);
        $this->assertSame('08:30:00', Carbon::parse($activity->fresh()->starts_at)->format('H:i:s'));
        $this->assertStringContainsString('opening hours', $breakfast->fresh()->meal_match['fallback_reason']);
    }

    public function test_an_unaccommodated_allergy_never_becomes_a_match_from_schedule_slack(): void
    {
        extract($this->scenario());
        $p->update(['food_restrictions_note' => 'Allergic to peanuts']);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNull($breakfast->fresh()->restaurant_id);
        $this->assertStringContainsString('evidence', $breakfast->fresh()->meal_match['fallback_reason']);
    }

    public function test_synthetic_evidence_is_excluded_off_and_explicitly_labelled_on(): void
    {
        extract($this->scenario(true, true));
        config(['food_restrictions.demo_mode' => false]);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNull($breakfast->fresh()->restaurant_id);
        config(['food_restrictions.demo_mode' => true]);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($r->id, $breakfast->fresh()->restaurant_id);
        $this->assertStringContainsString('Demonstration data only', $breakfast->fresh()->note);
    }

    public function test_an_unclear_or_reconfirmation_required_answer_is_not_repaired(): void
    {
        extract($this->scenario());
        app(\App\Services\Recommendation\FoodRestrictionContext::class)->clearForKeptPlan($p);
        app(FallbackMealPlanner::class)->recover($trip, $p->fresh());
        $this->assertNull($breakfast->fresh()->restaurant_id);
    }

    public function test_food_coverage_requires_a_realistic_journey_and_one_documented_combined_meal(): void
    {
        extract($this->scenario());
        $coverage = app(\App\Services\Recommendation\MealCoverage::class);
        $coverage->prepare($p);
        $park = $activity->destination;
        $day = Carbon::parse('2026-12-13', 'Asia/Manila');
        $this->assertTrue($coverage->lunchNear($park, $day));
        $this->assertTrue($coverage->overnightMealsNear($park, $day));
        $far = $park->replicate();$far->latitude = 7.35;$far->longitude = 125.7;
        $this->assertFalse($coverage->lunchNear($far, $day), 'A compatible meal twenty kilometres away is not coverage.');
        $p->update(['food_restrictions_note' => 'Allergic to peanuts']);$coverage->prepare($p);
        $this->assertFalse($coverage->lunchNear($park, $day), 'Separate or missing allergy evidence is not coverage.');
    }

    public function test_a_fresh_coverage_context_cannot_reuse_synthetic_evidence_after_mode_is_disabled(): void
    {
        extract($this->scenario(true, true));
        $coverage = app(\App\Services\Recommendation\MealCoverage::class);$coverage->prepare($p);
        $day = Carbon::parse('2026-12-13', 'Asia/Manila');
        $this->assertTrue($coverage->lunchNear($activity->destination, $day));
        config(['food_restrictions.demo_mode' => false]);$coverage->prepare($p);
        $this->assertFalse($coverage->lunchNear($activity->destination, $day));
    }
}
