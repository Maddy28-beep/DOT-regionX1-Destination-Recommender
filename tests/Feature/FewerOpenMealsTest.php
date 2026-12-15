<?php

namespace Tests\Feature;

use App\Console\Commands\DemoHotelDining;
use App\Http\Controllers\TripPlannerController;
use App\Models\{Accommodation, AccreditationRecord, Itinerary, Region, Restaurant, RestaurantFoodPreference, TouristPreference};
use App\Services\Recommendation\{FallbackMealPlanner, RestaurantFoodEligibility};
use App\Support\DemoDietaryDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Fewer meals left as "(your choice)": sample restaurants beside hotels with none in reach, and the hotel's own restaurant. */
class FewerOpenMealsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-16 12:00:00', 'Asia/Manila'));
        foreach (['Davao City', 'Davao del Norte', 'Davao del Sur', 'Davao de Oro', 'Davao Occidental', 'Davao Oriental', 'Island Garden City of Samal'] as $name) {
            Region::firstOrCreate(['name' => $name]);
        }
    }

    private function entries(): array
    {
        return json_decode(file_get_contents(base_path(DemoHotelDining::FILE)), true)['restaurants'];
    }

    private function demonstration(bool $on): void
    {
        config(['food_restrictions.demo_mode' => $on, 'food_restrictions.synthetic_dietary' => $on]);
        DemoDietaryDataset::flush();
    }

    public function test_the_shipped_sample_restaurants_are_unique_and_labelled_as_fictional(): void
    {
        $entries = $this->entries();
        $this->assertCount(122, $entries);
        $this->assertCount(122, array_unique(array_column($entries, 'slug')));
        $this->assertCount(122, array_unique(array_column($entries, 'name')));
        foreach ($entries as $entry) {
            $this->assertStringEndsWith(' [SAMPLE]', $entry['name']);
            $this->assertStringEndsWith(Restaurant::LAST_RESORT_SUFFIX, $entry['slug']);
            $this->assertStringContainsString('fictional restaurant, not a real establishment', $entry['description']);
            $this->assertTrue($entry['latitude'] > 5.2 && $entry['latitude'] < 8.2 && $entry['longitude'] > 125.0 && $entry['longitude'] < 126.7);
        }
    }

    public function test_the_command_adds_them_for_demonstration_mode_only_and_removes_exactly_them(): void
    {
        $this->artisan('demo:hotel-dining', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $real = Restaurant::create(['name' => 'Real Place', 'slug' => 'real-place', 'location' => 'Davao City', 'region_id' => 1, 'is_accredited' => true,
            'cuisine_type' => 'Filipino', 'latitude' => 7.07, 'longitude' => 125.6]);
        $ids = fn () => Restaurant::withoutGlobalScopes()->where('slug', 'like', '%'.Restaurant::LAST_RESORT_SUFFIX)->pluck('id');

        $this->artisan('demo:hotel-dining')->assertSuccessful();
        $this->assertCount(0, $ids());

        $this->artisan('demo:hotel-dining', ['--apply' => true])->assertSuccessful();
        $this->artisan('demo:hotel-dining', ['--apply' => true])->assertSuccessful();
        $this->assertCount(122, $ids());
        $this->assertSame(0, RestaurantFoodPreference::whereIn('restaurant_id', $ids())->where('data_origin', '!=', 'demonstration')->count());
        $this->assertSame(0, AccreditationRecord::where('listing_kind', 'restaurant')->whereIn('listing_id', $ids())->where('is_placeholder', false)->count());

        $this->demonstration(false);
        $this->assertSame([$real->id], Restaurant::publiclyVisible()->pluck('id')->all());

        $this->demonstration(true);
        $this->assertSame(123, Restaurant::publiclyVisible()->count());
        $sample = Restaurant::withoutGlobalScopes()->with('foodPreferences')->find($ids()->first());
        foreach (['halal_certified', 'vegan', 'vegetarian'] as $diet) {
            $proof = app(RestaurantFoodEligibility::class)->assess($sample, ['requirements' => [$diet], 'unresolved' => []], today('Asia/Manila'));
            $this->assertTrue($proof['eligible'], $diet);
            $this->assertTrue($proof['synthetic'], $diet);
        }

        $this->artisan('demo:hotel-dining', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertCount(0, $ids());
        $this->assertSame(1, Restaurant::withoutGlobalScopes()->count());
        $this->assertSame(0, RestaurantFoodPreference::count());
    }

    /** Dinner to fill at a hotel, with the night's stay after it. */
    private function dinnerAt(Accommodation $hotel, array $food = ['none']): array
    {
        $p = TouristPreference::create(['travel_days' => 2, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'start_date' => '2026-12-18', 'arrival_time' => '07:00', 'origin_lat' => 7.074, 'origin_lng' => 125.615, 'distance_pref' => 'moderate',
            'transport_pref' => 'personal_car', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'food_restrictions' => $food]);
        $trip = Itinerary::create(['preference_id' => $p->id, 'total_days' => 2, 'generated_at' => now()]);
        $row = fn ($n, $kind, $title, $from, $to, $more = []) => $trip->items()->create(['day_number' => 1, 'slot' => 'Evening', 'sort_order' => $n, 'kind' => $kind, 'title' => $title, 'starts_at' => $from, 'ends_at' => $to] + $more);
        $meal = $row(0, 'meal', 'Dinner break (your choice)', '18:30', '19:30');
        $row(1, 'overnight', 'Overnight stay', '20:00', null, ['accommodation_id' => $hotel->id]);
        app(FallbackMealPlanner::class)->recover($trip, $p);

        return [$trip, $meal->fresh()];
    }

    private function place(string $class, string $name, string $slug, float $offset = 0): object
    {
        return $class::create(['name' => $name, 'slug' => $slug, 'location' => 'Davao City', 'region_id' => Region::where('name', 'Davao City')->value('id'), 'is_accredited' => true,
            'latitude' => 7.074, 'longitude' => 125.615 + $offset] + ($class === Restaurant::class ? ['cuisine_type' => 'Filipino', 'opening_hours' => '7:00 AM-9:00 PM'] : ['type' => 'Hotel']));
    }

    public function test_a_hotel_with_its_own_restaurant_fills_a_meal_nothing_else_fits(): void
    {
        [$trip, $meal] = $this->dinnerAt($this->place(Accommodation::class, 'Honey Hotel and Restaurant', 'honey'));

        $this->assertSame('Dinner — Honey Hotel and Restaurant (own restaurant)', $meal->title);
        $this->assertStringContainsString('Has its own restaurant, no extra travel', $meal->note);
        $this->assertStringNotContainsString('dishes', $meal->note);
        $this->assertNull($meal->restaurant_id);
        $this->withSession([TripPlannerController::ITINERARY_KEY => $trip->id, TripPlannerController::PREFERENCE_KEY => $trip->preference_id])->get(route('plan.itinerary'))->assertOk()->assertSee('Honey Hotel and Restaurant')->assertDontSee('Not confirmed for your food restriction');
    }

    public function test_a_hotel_without_a_restaurant_claims_none(): void
    {
        [, $meal] = $this->dinnerAt($this->place(Accommodation::class, 'Plain Inn', 'plain'));

        $this->assertSame('Dinner break (your choice)', $meal->title);
    }

    public function test_a_halal_guest_is_never_sent_to_an_unconfirmed_hotel_restaurant(): void
    {
        [, $meal] = $this->dinnerAt($this->place(Accommodation::class, 'Honey Hotel and Restaurant', 'honey'), ['halal']);

        $this->assertStringNotContainsString('Honey', $meal->title);
    }

    public function test_a_sample_restaurant_beside_the_hotel_never_takes_a_meal_from_another_restaurant(): void
    {
        $hotel = $this->place(Accommodation::class, 'Plain Inn', 'plain');
        $sample = $this->place(Restaurant::class, 'Beside The Inn', 'beside'.Restaurant::LAST_RESORT_SUFFIX, 0.0005);
        $other = $this->place(Restaurant::class, 'Town Grill', 'town-grill', 0.015);

        $this->assertSame($other->id, $this->dinnerAt($hotel)[1]->restaurant_id);
        $other->delete();
        $this->assertSame($sample->id, $this->dinnerAt($hotel)[1]->restaurant_id);
    }
}
