<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Services\Recommendation\RestaurantFoodEligibility;
use App\Support\DemoDietaryDataset;
use App\Support\DietaryInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A real business is never shown with made-up dietary answers (a fast-food chain listed as halal-certified), even in demonstration mode. */
class NoInventedDietOnRealRestaurantsTest extends TestCase
{
    use RefreshDatabase;

    private function restaurant(string $name, string $cuisine = 'Fast food'): Restaurant
    {
        return Restaurant::create(['name' => $name, 'slug' => str($name)->slug()->toString(), 'location' => 'Davao City', 'cuisine_type' => $cuisine,
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'is_accredited' => true, 'latitude' => 7.07, 'longitude' => 125.61]);
    }

    public function test_made_up_answers_reach_sample_restaurants_only(): void
    {
        config(['food_restrictions.demo_mode' => true, 'food_restrictions.synthetic_dietary' => true]);
        $real = $this->restaurant("McDonald's - Test Branch");
        $sample = $this->restaurant('Corner Kitchen [SAMPLE]');
        $row = ['status' => 'confirmed', 'support' => 'supported', 'data_origin' => Record::SYNTHETIC, 'preference' => 'halal_certified',
            'source_name' => 'Generated', 'evidence' => 'Made up.', 'checked_on' => today()];
        Record::create($row + ['restaurant_id' => $real->id]);
        Record::create($row + ['restaurant_id' => $sample->id]);
        DemoDietaryDataset::flush();

        $this->assertSame('unknown', DemoDietaryDataset::profileOf($real->id));
        $this->assertSame([], DietaryInformation::statesFor([$real->id])[$real->id] ?? []);
        $this->assertSame('unknown', DietaryInformation::current($real)['halal_certified']['support']);
        $this->assertFalse(app(RestaurantFoodEligibility::class)->assess($real->fresh(), ['requirements' => ['halal_certified']])['eligible']);
        $this->assertSame(1, Record::where('restaurant_id', $real->id)->withoutGlobalScopes()->count(), 'the stored row is kept, only hidden');

        $this->assertSame('supported', DietaryInformation::statesFor([$sample->id])[$sample->id]['halal_certified']['support']);
    }

    public function test_a_real_restaurants_own_cuisine_still_counts_and_verified_data_always_does(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        $vegan = $this->restaurant('The Green Plate', 'Vegan');
        $verified = $this->restaurant('Checked Place');
        Record::create(['restaurant_id' => $verified->id, 'preference' => 'halal_certified', 'status' => 'confirmed', 'support' => 'supported',
            'data_origin' => Record::VERIFIED, 'source_name' => 'DOT', 'evidence' => 'Certificate seen.', 'checked_on' => today()]);
        DemoDietaryDataset::flush();

        $this->assertSame('vegan', DemoDietaryDataset::profileOf($vegan->id));
        $this->assertSame('supported', DietaryInformation::current($verified)['halal_certified']['support']);
    }
}
