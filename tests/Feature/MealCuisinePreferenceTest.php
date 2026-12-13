<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A cuisine the traveller asks for only chooses between restaurants that are about as close. The nearest open
 * restaurant is still the answer when nothing serving that cuisine is within a kilometre of it, and with no
 * answer the planner behaves exactly as it did before the question existed.
 */
class MealCuisinePreferenceTest extends TestCase
{
    use RefreshDatabase;

    private const MAA = ['lat' => 7.0489, 'lng' => 125.5736, 'label' => 'Ma-a, Talomo, Davao City'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function restaurant(string $name, string $cuisine, float $lat, float $lng): Restaurant
    {
        $region = Region::firstOrCreate(['name' => 'Davao City']);

        return Restaurant::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City', 'region_id' => $region->id,
            'cuisine_type' => $cuisine, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
            'latitude' => $lat, 'longitude' => $lng, 'opening_hours' => '6:00 AM–10:00 PM',
        ]);
    }

    /** The lunch row of a noon-start trip planned with the given cuisine. */
    private function lunch(?string $cuisine)
    {
        return $this->meals($cuisine, 1)->first(fn ($row) => str_starts_with((string) $row->title, 'Lunch'));
    }

    /** All the meal rows of a trip of the given length, in order. */
    private function meals(?string $cuisine, int $days)
    {
        $region = Region::firstOrCreate(['name' => 'Davao City']);
        $places = [];
        foreach (range(1, $days) as $n) {
            $places[] = Destination::create([
                'slug' => 'a-park-'.$n.'-'.uniqid(), 'name' => 'A Park '.$n, 'location' => 'Davao City', 'region_id' => $region->id, 'type' => 'Nature & Adventure',
                'is_accredited' => true, 'rating' => 4.5, 'review_count' => 10, 'price_tier' => 'Mid-range', 'latitude' => 7.0666 + $n / 1000, 'longitude' => 125.5900,
            ]);
        }
        $preference = TouristPreference::create([
            'travel_days' => $days, 'travel_type' => 'Family', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'far',
            'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City',
            'start_date' => '2026-10-28', 'arrival_time' => '12:00', 'food_cuisine' => $cuisine,
        ]);
        $itinerary = Itinerary::create(['preference_id' => $preference->id, 'total_days' => $days, 'generated_at' => now()]);

        app(ItineraryScheduleBuilder::class)->build(
            $itinerary,
            array_map(fn ($p) => ['row' => ['destination' => $p->load('region', 'tags'), 'drs' => 4.0], 'distance_km' => 1.0], $places),
            $preference, array_fill_keys(range(1, $days), ['Afternoon']), self::MAA, null,
        );

        return $itinerary->items()->where('kind', 'meal')->orderBy('day_number')->orderBy('sort_order')->get();
    }

    public function test_a_restaurant_is_not_repeated_while_another_is_about_as_close(): void
    {
        $a = $this->restaurant('Dencia Corner', 'Filipino', 7.0500, 125.5740);
        $b = $this->restaurant('Oboza Kitchen', 'Filipino', 7.0510, 125.5740);   // ~0.1 km further
        $c = $this->restaurant('Far Away Grill', 'Filipino', 7.1500, 125.5740);  // ~11 km: never about as close

        $ids = $this->meals(null, 2)->pluck('restaurant_id')->filter()->values();

        $this->assertGreaterThanOrEqual(2, $ids->count(), 'the two days each have a meal out');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], [$ids[0], $ids[1]], 'The first two meals use the two comparable nearby restaurants in either order.');
        $this->assertNotContains($c->id, $ids->all());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->meals(null, 2)->pluck('restaurant_id')->filter()->unique()->values()->all(), 'A fresh trip may rotate the order while preserving nearby variety.');
    }

    public function test_a_new_restaurant_a_little_farther_is_chosen_rather_than_repeating_the_lone_nearby_one(): void
    {
        $a = $this->restaurant('Only Nearby', 'Filipino', 7.0500, 125.5740);
        $b = $this->restaurant('Far Away Grill', 'Filipino', 7.1500, 125.5740); // about 11 km: past 10 km, inside the 15 km widened reach

        // Since 10 Dec 2026 a restaurant is not repeated while a new one is within the widened reach.
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->meals(null, 2)->pluck('restaurant_id')->filter()->unique()->values()->all());
    }

    public function test_the_lone_nearby_restaurant_is_used_again_when_nothing_new_is_in_the_widened_reach(): void
    {
        $a = $this->restaurant('Only Nearby', 'Filipino', 7.0500, 125.5740);
        $this->restaurant('Very Far Grill', 'Filipino', 7.2500, 125.5740); // about 22 km

        $this->assertSame([$a->id], $this->meals(null, 2)->pluck('restaurant_id')->filter()->unique()->values()->all());
    }

    public function test_without_a_cuisine_a_comparable_nearby_restaurant_is_chosen(): void
    {
        $cafe = $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $sakura = $this->restaurant('Sakura House', 'Japanese', 7.0540, 125.5740);

        $meal = $this->lunch(null);

        $this->assertContains($meal->restaurant_id, [$cafe->id, $sakura->id]);
        $this->assertNull($meal->note);
    }

    public function test_a_restaurant_serving_the_cuisine_wins_when_it_is_about_as_close(): void
    {
        $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $sakura = $this->restaurant('Sakura House', 'Japanese', 7.0540, 125.5740); // ~0.45 km further out

        $meal = $this->lunch('Japanese');

        $this->assertSame($sakura->id, $meal->restaurant_id);
        $this->assertSame('Serves Japanese, as you asked.', $meal->note);
    }

    public function test_a_cuisine_never_pulls_the_meal_far_from_the_nearest_restaurant(): void
    {
        $cafe = $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $this->restaurant('Far Sakura', 'Japanese', 7.0800, 125.5740); // ~3.3 km further out

        $meal = $this->lunch('Japanese');

        $this->assertSame($cafe->id, $meal->restaurant_id);
        $this->assertNull($meal->note);
    }

    public function test_a_stored_cuisine_that_carries_the_chip_word_counts(): void
    {
        $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $grill = $this->restaurant('Bay Grill', 'Filipino Seafood', 7.0540, 125.5740);

        $this->assertSame($grill->id, $this->lunch('Seafood')->restaurant_id);
    }

    public function test_the_form_saves_an_offered_cuisine_and_drops_one_that_is_not(): void
    {
        foreach (['Filipino', 'Filipino', 'Filipino', 'Cafe'] as $i => $cuisine) {
            $this->restaurant('R'.$i, $cuisine, 7.05 + $i / 1000, 125.57);
        }
        $payload = fn (array $o = []) => $o + [
            'travel_days' => 2, 'travel_type' => 'Family', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Hotel', 'distance_pref' => 'moderate', 'activities' => ['Nature'],
            'amenities' => ['Parking Area'], 'place_of_origin' => 'Cebu City',
        ];

        $this->post('/plan', $payload(['food_cuisine' => 'Filipino']))->assertRedirect();
        $this->assertSame('Filipino', TouristPreference::latest('id')->first()->food_cuisine);

        $this->post('/plan', $payload(['food_cuisine' => 'Klingon']))->assertRedirect();
        $this->assertNull(TouristPreference::latest('id')->first()->food_cuisine);

        $this->post('/plan', $payload())->assertRedirect();
        $this->assertNull(TouristPreference::latest('id')->first()->food_cuisine);
    }
}
