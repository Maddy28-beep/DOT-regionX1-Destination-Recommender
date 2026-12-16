<?php

namespace Tests\Feature;

use App\Models\{Destination, Itinerary, Region, Restaurant, TouristPreference};
use App\Services\Recommendation\{FallbackMealPlanner, RestaurantMealGuard};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MealSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Region $region;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Asia/Manila'));
        $this->region = Region::create(['name' => 'Davao City']);
    }

    /** A day with one lunch to fill at 7.074, 125.615 and a fixed visit at $next. */
    private function lunch(array $food, string $next = '13:00', ?string $note = null): array
    {
        $p = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'start_date' => '2026-12-13', 'arrival_time' => '07:00', 'origin_lat' => 7.074, 'origin_lng' => 125.615, 'distance_pref' => 'moderate',
            'transport_pref' => 'personal_car', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'food_restrictions' => $food, 'food_restrictions_note' => $note]);
        $trip = Itinerary::create(['preference_id' => $p->id, 'total_days' => 1, 'generated_at' => now()]);
        $place = ['location' => 'Davao City', 'region_id' => $this->region->id, 'is_accredited' => true, 'latitude' => 7.074, 'longitude' => 125.615, 'type' => 'Nature & Adventure'];
        $a = Destination::firstOrCreate(['slug' => 'park-a'], ['name' => 'Park A'] + $place);
        $b = Destination::firstOrCreate(['slug' => 'park-b'], ['name' => 'Park B'] + $place);
        $row = fn ($n, $kind, $title, $from, $to, $more = []) => $trip->items()->create(['day_number' => 1, 'slot' => 'Morning', 'sort_order' => $n, 'kind' => $kind, 'title' => $title, 'starts_at' => $from, 'ends_at' => $to] + $more);
        $row(0, 'activity', 'Explore', '09:00', '12:00', ['destination_id' => $a->id]);
        $meal = $row(1, 'meal', 'Lunch break (your choice)', '12:00', '13:00');
        $after = $row(2, 'activity', 'Explore', $next, '16:00', ['destination_id' => $b->id]);

        return compact('p', 'trip', 'meal', 'after');
    }

    private function restaurant(string $name, float $lngOffset, array $diets = [], array $more = []): Restaurant
    {
        $r = Restaurant::create($more + ['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'location' => 'Davao City', 'region_id' => $this->region->id, 'is_accredited' => true,
            'latitude' => 7.074, 'longitude' => 125.615 + $lngOffset, 'opening_hours' => '7:00 AM-9:00 PM', 'cuisine_type' => 'Filipino']);
        foreach ($diets as $diet => $support) {
            $r->foodPreferences()->create(['preference' => $diet, 'status' => $support === 'supported' ? 'confirmed' : 'not_supported', 'support' => $support, 'data_origin' => 'verified',
                'source_name' => 'Fixture', 'source_url' => 'https://fixture.example/menu', 'checked_on' => today('Asia/Manila'), 'evidence' => 'Fixture menu reviewed']);
        }

        return $r;
    }

    public function test_a_vegan_is_sent_to_vegetarian_dishes_before_the_nearest_restaurant_and_neither_counts_as_a_match(): void
    {
        $near = $this->restaurant('Nearest Eatery', 0.001);
        $vegetarian = $this->restaurant('Greens Corner', 0.01, ['vegetarian' => 'supported']);
        extract($this->lunch(['vegan']));

        app(FallbackMealPlanner::class)->recover($trip, $p);
        $meal->refresh();

        $this->assertNull($meal->restaurant_id);
        $this->assertSame('Lunch — Greens Corner (ask first)', $meal->title);
        $this->assertSame($vegetarian->id, $meal->suggestedPlace()->id);
        $this->assertStringContainsString('ask for a vegan one', $meal->note);
        $this->assertSame(1, \App\Support\PlanFitNotices::foodRestrictions($trip, $p)['ask_first_meals']);
        $this->assertSame(0, \App\Support\PlanFitNotices::foodRestrictions($trip, $p)['matched_meals']);

        $vegetarian->delete();
        extract($this->lunch(['vegan']));
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($near->id, $meal->fresh()->suggestedPlace()->id);
        $this->assertStringContainsString('No vegan dishes listed', $meal->fresh()->note);
    }

    #[DataProvider('riskyAnswers')]
    public function test_an_allergy_halal_or_avoid_answer_never_gets_an_unconfirmed_restaurant(array $food, ?string $note): void
    {
        $this->restaurant('Nearest Eatery', 0.001, ['vegetarian' => 'supported']);
        extract($this->lunch($food, '13:00', $note));

        app(FallbackMealPlanner::class)->recover($trip, $p);

        $this->assertNull($meal->fresh()->suggestedPlace());
        $this->assertNull($meal->fresh()->restaurant_id);
        $this->assertStringContainsString('your choice', $meal->fresh()->title);
    }

    public static function riskyAnswers(): array
    {
        return ['halal' => [['halal'], null], 'allergy' => [[], 'Allergic to peanuts'], 'vegan with an allergy' => [['vegan'], 'Allergic to peanuts'],
            'vegan and halal' => [['vegan', 'halal'], null], 'no pork' => [[], 'No pork'], 'gluten free' => [[], 'Gluten free']];
    }

    public function test_a_place_that_cannot_serve_the_diet_or_is_closed_is_never_named(): void
    {
        $this->restaurant('Says No', 0.001, ['vegan' => 'not_supported']);
        $this->restaurant('Corner Place', 0.001, [], ['cuisine_type' => 'Steakhouse']);
        $this->restaurant('Manok ni Juan Chicken Inasal', 0.001, [], ['cuisine_type' => null]);
        $this->restaurant('Night Cafe', 0.001, [], ['opening_hours' => '6:00 PM-11:00 PM']);
        extract($this->lunch(['vegan']));

        app(FallbackMealPlanner::class)->recover($trip, $p);

        $this->assertSame('Lunch break (your choice)', $meal->fresh()->title);
    }

    public function test_a_farther_match_is_used_only_when_free_time_allows_it(): void
    {
        $far = $this->restaurant('Far Vegan', -0.06, ['vegan' => 'supported']);   // about 7 km: too far for an hour's lunch
        $this->restaurant('Nearest Eatery', 0.001);

        extract($this->lunch(['vegan']));
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNull($meal->fresh()->restaurant_id);
        $this->assertSame('13:00:00', Carbon::parse($after->fresh()->starts_at)->format('H:i:s'));

        extract($this->lunch(['vegan'], '13:30'));
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame($far->id, $meal->fresh()->restaurant_id);
        $this->assertSame('13:30:00', Carbon::parse($meal->fresh()->ends_at)->format('H:i:s'));
        $this->assertSame('13:30:00', Carbon::parse($after->fresh()->starts_at)->format('H:i:s'));
    }

    public function test_a_named_place_is_taken_back_when_it_is_no_longer_allowed(): void
    {
        $r = $this->restaurant('Nearest Eatery', 0.001);
        extract($this->lunch(['vegan']));
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNotNull($meal->fresh()->suggestedPlace());

        $p->update(['food_restrictions_note' => 'Allergic to peanuts']);
        app(RestaurantMealGuard::class)->validate($trip->fresh());

        $this->assertNull($meal->fresh()->suggestedPlace());
        $this->assertSame('Lunch break (your choice)', $meal->fresh()->title);
        $this->assertStringNotContainsString($r->name, $meal->fresh()->title.$meal->fresh()->note);
    }

    public function test_a_stop_on_the_way_counts_only_the_travel_it_adds(): void
    {
        $r = $this->restaurant('Halfway Vegan', -0.06, ['vegan' => 'supported']);
        $r->load('region');
        $a = ['lat' => 7.074, 'lng' => 125.615, 'region' => 'Davao City'];
        $b = ['lat' => 7.074, 'lng' => 125.495, 'region' => 'Davao City'];
        $travel = app(\App\Services\Recommendation\MealTravelFeasibility::class);

        $this->assertFalse($travel->assess($a, $r, 'personal_car', 60)['feasible']);   // there and back
        $between = $travel->assess($a + ['from' => $a, 'to' => $b], $r, 'personal_car', 60);
        $this->assertTrue($between['feasible']);
        $this->assertTrue($between['on_the_way']);
        $this->assertLessThanOrEqual(15, $between['max_minutes']);
        // Going the other way is no shortcut: the return trip stays the measure.
        $this->assertFalse($travel->assess($a + ['from' => $a, 'to' => ['lng' => 125.655] + $b], $r, 'personal_car', 60)['feasible']);
    }

    public function test_the_restaurant_of_the_place_you_are_at_comes_before_a_drive_to_an_unknown_one(): void
    {
        $this->restaurant('Nearest Eatery', 0.001);
        extract($this->lunch(['vegan']));
        $park = Destination::firstWhere('slug', 'park-a');
        $park->tags()->create(['kind' => 'amenity', 'value' => 'Restaurant']);

        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertSame('Lunch — Park A (ask first)', $meal->fresh()->title);
        $this->assertTrue($meal->fresh()->suggestedPlace()->is($park));
        $this->assertNull($meal->fresh()->destination_id);

        $park->tags()->delete();
        app(RestaurantMealGuard::class)->validate($trip->fresh());
        $this->assertNull($meal->fresh()->suggestedPlace());

        extract($this->lunch(['halal']));
        $park->tags()->create(['kind' => 'amenity', 'value' => 'Restaurant']);
        app(FallbackMealPlanner::class)->recover($trip, $p);
        $this->assertNull($meal->fresh()->suggestedPlace());
    }

    public function test_only_a_real_record_rules_a_place_out_not_a_made_up_one(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        $r = $this->restaurant('Nearest Eatery', 0.001);
        $states = fn (string $origin) => [$r->id => ['vegan' => ['support' => 'not_supported', 'origin' => $origin]]];
        $step = fn (string $origin) => app(\App\Services\Recommendation\MealSuggestion::class)->step($r, ['requirements' => ['vegan'], 'unresolved' => []], Carbon::parse('2026-12-13'), $states($origin));

        $this->assertNull($step('verified'));
        $this->assertNull($step('declared'));
        $this->assertSame('nearest', $step('demonstration'));
    }

    public function test_dinner_at_the_hotel_is_named_when_the_hotel_has_a_restaurant(): void
    {
        extract($this->lunch(['vegan']));
        $hotel = \App\Models\Accommodation::create(['name' => 'Bay Hotel', 'slug' => 'bay-hotel', 'location' => 'Davao City', 'region_id' => $this->region->id, 'is_accredited' => true, 'latitude' => 7.1, 'longitude' => 125.6, 'type' => 'Hotel']);
        \Illuminate\Support\Facades\DB::table('listing_amenities')->insert(['listing_kind' => 'accommodation', 'listing_id' => $hotel->id, 'amenity' => 'restaurant']);
        $row = fn ($n, $kind, $title, $from, $more = []) => $trip->items()->create(['day_number' => 1, 'slot' => 'Evening', 'sort_order' => $n, 'kind' => $kind, 'title' => $title, 'starts_at' => $from] + $more);
        $row(3, 'travel', 'Travel to hotel', '16:00', ['travel_min_minutes' => 10, 'travel_max_minutes' => 20]);
        $dinner = $row(4, 'meal', 'Dinner break (your choice)', '18:30', ['ends_at' => '19:30']);
        $row(5, 'overnight', 'Overnight stay', '20:00', ['accommodation_id' => $hotel->id]);

        app(FallbackMealPlanner::class)->recover($trip, $p);

        $this->assertSame('Dinner — Bay Hotel (ask first)', $dinner->fresh()->title);
        $this->assertNull($meal->fresh()->suggestedPlace());
    }
}
