<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use App\Support\DietaryInformation;
use App\Support\FoodRestrictions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The demonstration dietary dataset: complete, deterministic, consistent, spread across regions, held only in memory, visible only in
 * demonstration mode, and switchable only by a signed-in DOT administrator for their own session.
 */
class FoodDemoDatasetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DemoDietaryDataset::flush();
    }

    private function makeRestaurants(int $perRegion = 14, array $regions = ['Davao City', 'Davao de Oro', 'Davao Oriental']): void
    {
        $cuisines = ['Filipino', 'Cafe', 'Japanese', 'Seafood', 'International', 'Chinese', 'Vegan'];
        $hours = ['8:00 AM–8:00 PM', '10:00 AM–9:00 PM', '6:00 AM–10:00 PM'];
        foreach ($regions as $r => $name) {
            $region = Region::firstOrCreate(['name' => $name]);
            for ($i = 1; $i <= $perRegion; $i++) {
                Restaurant::create([
                    'slug' => "r-$r-$i", 'name' => "Place $r-$i [SAMPLE]", 'location' => $name, 'region_id' => $region->id, 'cuisine_type' => $cuisines[$i % count($cuisines)],
                    'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.0 + $i / 100, 'longitude' => 125.5 + $r / 10,
                    'opening_hours' => $hours[$i % count($hours)], 'price_tier' => 'Mid-range',
                ]);
            }
        }
    }

    public function test_every_existing_restaurant_gets_a_demonstration_profile_and_nothing_is_written(): void
    {
        $this->makeRestaurants();
        $rows = Record::count();
        $restaurants = Restaurant::withoutGlobalScopes()->count();

        $all = DemoDietaryDataset::all();

        $this->assertCount($restaurants, $all);
        $this->assertSame($restaurants, DemoDietaryDataset::summary()['profiled']);
        $this->assertSame($rows, Record::count(), 'the overlay is computed, not stored');
        $this->assertSame($restaurants, Restaurant::withoutGlobalScopes()->count(), 'no restaurant is added');
    }

    public function test_it_is_deterministic_idempotent_and_stable_when_a_restaurant_is_added(): void
    {
        $this->makeRestaurants();
        $first = DemoDietaryDataset::all();
        DemoDietaryDataset::flush();
        $this->assertSame($first, DemoDietaryDataset::all());

        $this->artisan('restaurants:dietary-demo')->assertSuccessful();
        $this->artisan('restaurants:dietary-demo')->assertSuccessful();
        $this->assertSame(0, Record::count());

        $region = Region::firstOrCreate(['name' => 'Davao City']);
        $new = Restaurant::create(['slug' => 'late-comer', 'name' => 'Late Comer [SAMPLE]', 'location' => 'x', 'region_id' => $region->id, 'cuisine_type' => 'Filipino',
            'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.1, 'longitude' => 125.6, 'opening_hours' => '10:00 AM–9:00 PM']);
        DemoDietaryDataset::flush();
        $after = DemoDietaryDataset::all();

        foreach ($first as $id => $entry) {
            $this->assertSame($entry, $after[$id], 'a new restaurant does not change anyone else\'s profile');
        }
        $this->assertArrayHasKey($new->id, $after);
    }

    public function test_the_answers_are_internally_consistent(): void
    {
        foreach (DemoDietaryDataset::PROFILES as $name => $profile) {
            $this->assertEmpty(array_diff(array_keys($profile), array_keys(Record::attributes())), "$name uses only known attributes");

            if (($profile['vegan'] ?? null) === 'S') {
                $this->assertSame('S', $profile['vegetarian'] ?? null, "$name: vegan implies vegetarian");
                $this->assertNotSame('S', $profile['allergen_shellfish'] ?? null);
            }
            if (($profile['halal_certified'] ?? null) === 'S') {
                $this->assertSame('S', $profile['pork_free'] ?? null, "$name: halal implies pork-free");
            }
        }
        $this->assertSame('S', DemoDietaryDataset::PROFILES['no_pork']['pork_free']);
        $this->assertNotSame('S', DemoDietaryDataset::PROFILES['no_pork']['halal_certified'] ?? null, 'no pork alone never implies halal');
        $this->assertSame([], DemoDietaryDataset::PROFILES['unknown']);
    }

    public function test_variety_is_spread_across_regions_and_includes_every_scenario(): void
    {
        $this->makeRestaurants(40);
        $summary = DemoDietaryDataset::summary();

        foreach (['halal_certified', 'vegan', 'vegetarian', 'allergen_peanut', 'allergen_egg', 'gluten_free', 'dairy_free', 'pork_free'] as $attribute) {
            $this->assertGreaterThan(0, $summary['supported'][$attribute], "$attribute is supported somewhere");
        }
        $this->assertGreaterThan(0, $summary['not_supported']['halal_certified'], 'some restaurants do not support halal');
        $this->assertGreaterThan(0, $summary['unknown_fixtures'], 'unknown restaurants remain as fixtures');
        $this->assertContains('halal_vegan_veg', array_keys($summary['profiles']));

        foreach (['Davao City', 'Davao de Oro', 'Davao Oriental'] as $name) {
            $ids = Restaurant::withoutGlobalScopes()->whereHas('region', fn ($q) => $q->where('name', $name))->pluck('id')->all();
            $states = DemoDietaryDataset::statesFor($ids);
            foreach (['halal_certified', 'vegan', 'vegetarian'] as $attribute) {
                $this->assertTrue(collect($states)->contains(fn ($s) => ($s[$attribute]['support'] ?? null) === 'supported'), "$name has a restaurant supporting $attribute");
            }
        }
    }

    public function test_the_overlay_is_absent_outside_demonstration_mode_and_labelled_inside_it(): void
    {
        $this->makeRestaurants(4, ['Davao City']);

        $this->assertSame([], DietaryInformation::statesFor(), 'ordinary mode: no demonstration answers exist');

        config(['food_restrictions.demo_mode' => true]);
        $states = DietaryInformation::statesFor();
        $this->assertNotSame([], $states);
        foreach ($states as $byAttribute) {
            foreach ($byAttribute as $state) {
                $this->assertSame(Record::DEMONSTRATION, $state['origin']);
            }
        }
        $this->assertSame(0, Record::count());
    }

    public function test_a_genuine_record_always_wins_over_the_overlay(): void
    {
        $this->makeRestaurants(4, ['Davao City']);
        $target = Restaurant::query()->orderBy('id')->first();
        Record::create(['restaurant_id' => $target->id, 'preference' => 'vegan', 'support' => 'not_supported', 'data_origin' => 'verified', 'status' => 'confirmed',
            'source_url' => 'https://example.test/x', 'source_name' => 'Official', 'evidence' => 'No vegan food.', 'checked_on' => '2026-10-01']);

        config(['food_restrictions.demo_mode' => true]);

        $this->assertSame(['support' => 'not_supported', 'origin' => 'verified'], DietaryInformation::statesFor([$target->id])[$target->id]['vegan']);
    }

    public function test_demonstration_answers_only_match_in_demonstration_mode(): void
    {
        $this->makeRestaurants(4, ['Davao City']);
        $halal = collect(DemoDietaryDataset::all())->filter(fn ($e) => ($e['states']['halal_certified']['support'] ?? null) === 'supported')->keys()->first();
        $restaurant = Restaurant::withoutGlobalScopes()->find($halal);
        $restrictions = FoodRestrictions::combine(['halal'], null);

        $this->assertFalse(FoodRestrictions::fit($restaurant, $restrictions, DietaryInformation::statesFor([$halal])[$halal] ?? [])['full']);

        config(['food_restrictions.demo_mode' => true]);
        $fit = FoodRestrictions::fit($restaurant, $restrictions, DietaryInformation::statesFor([$halal])[$halal]);
        $this->assertTrue($fit['full']);
        $this->assertContains(Record::DEMONSTRATION, $fit['basis']);
    }

    // ------------------------------------------------------------------------------------------------ who can switch it on

    private function admin(): AdminUser
    {
        return AdminUser::create(['email' => 'demo-admin@x.test', 'password_hash' => Hash::make('x'), 'full_name' => 'Admin', 'role' => 'super_admin']);
    }

    public function test_only_a_signed_in_administrator_can_reach_or_switch_the_demonstration_mode(): void
    {
        $this->get('/portal/admin/food-demo')->assertRedirect('/portal/login');
        $this->post('/portal/admin/food-demo', ['enable' => 1])->assertRedirect('/portal/login');

        $this->actingAs($this->admin(), 'admin')->get('/portal/admin/food-demo')->assertOk()->assertSee('Global demonstration mode is')->assertSee('data-demo-status="off"', false);
    }

    public function test_the_switch_is_global_survives_sign_out_and_turning_it_off_ends_it_for_everyone(): void
    {
        $this->makeRestaurants(4, ['Davao City']);
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->post('/portal/admin/food-demo', ['enable' => 1])->assertRedirect(route('admin.food-demo'));

        // A different browser (an ordinary tourist, never signed in) gets it too.
        $this->flushSession();
        $this->app['auth']->guard('admin')->logout();
        $this->get('/plan')->assertOk()->assertSee('simulated records for academic demonstration');
        $this->assertTrue(config('food_restrictions.demo_mode'));

        $this->actingAs($admin, 'admin')->post('/portal/admin/food-demo', ['enable' => 0]);
        $this->flushSession();
        $this->app['auth']->guard('admin')->logout();
        $this->get('/plan')->assertOk()->assertDontSee('simulated records for academic demonstration');
        $this->assertFalse(config('food_restrictions.demo_mode'));
        $this->assertSame([], DietaryInformation::statesFor());
    }

    public function test_a_session_flag_without_an_administrator_does_nothing(): void
    {
        $this->makeRestaurants(4, ['Davao City']);

        $this->withSession([\App\Http\Middleware\FoodDemoSession::KEY => true])->get('/plan')->assertOk()->assertDontSee('simulated records for academic demonstration');
        $this->assertFalse(config('food_restrictions.demo_mode'));
    }

    public function test_a_visitor_cannot_switch_it_on_through_the_url_or_form(): void
    {
        $this->makeRestaurants(4, ['Davao City']);

        $this->get('/plan?food_demo_mode=1&demo=1')->assertOk()->assertDontSee('simulated records for academic demonstration');
        $this->post('/plan/food-interpretation', ['food_demo_mode' => 1])->assertStatus(200);
        $this->assertFalse(config('food_restrictions.demo_mode'));
    }

    public function test_the_cleanup_command_removes_only_demonstration_rows_and_is_safe_to_repeat(): void
    {
        $this->makeRestaurants(2, ['Davao City']);
        $real = Restaurant::query()->first();
        $demo = Restaurant::withoutGlobalScopes()->create(['slug' => 'old-demo', 'name' => 'Old [DEMO]', 'location' => 'x', 'is_demonstration' => true]);
        Record::create(['restaurant_id' => $real->id, 'preference' => 'vegan', 'support' => 'supported', 'data_origin' => 'demonstration', 'status' => 'demonstration']);
        Record::create(['restaurant_id' => $real->id, 'preference' => 'halal_certified', 'support' => 'unknown', 'data_origin' => 'verified', 'status' => 'not_confirmed']);

        $this->artisan('restaurants:dietary-demo', ['--remove' => true])->assertSuccessful(); // dry run
        $this->assertSame(2, Record::count());

        $this->artisan('restaurants:dietary-demo', ['--remove' => true, '--apply' => true])->assertSuccessful();
        $this->artisan('restaurants:dietary-demo', ['--remove' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame(1, Record::count(), 'the genuine (verified, unknown) row is kept');
        $this->assertNull(Restaurant::withoutGlobalScopes()->find($demo->id));
        $this->assertNotNull(Restaurant::withoutGlobalScopes()->find($real->id));
    }

    public function test_allergies_and_ingredient_needs_are_spread_across_many_restaurants_not_a_handful(): void
    {
        $this->makeRestaurants(60);
        $summary = DemoDietaryDataset::summary();
        $total = $summary['restaurants'];

        foreach (['allergen_peanut', 'allergen_nuts', 'allergen_shellfish', 'allergen_fish', 'allergen_milk', 'allergen_egg', 'allergen_soy', 'allergen_sesame', 'gluten_free', 'dairy_free', 'beef_free'] as $attribute) {
            $n = $summary['supported'][$attribute];
            $this->assertGreaterThanOrEqual((int) floor($total * 0.15), $n, $attribute.' is offered by a fair share of the restaurants');
            $this->assertLessThan((int) ceil($total * 0.85), $n, $attribute.' is not offered by every restaurant');
        }
    }

    public function test_the_extra_accommodations_never_contradict_a_profile_and_skip_the_fixtures(): void
    {
        $this->makeRestaurants(60);

        foreach (DemoDietaryDataset::all() as $entry) {
            $s = $entry['states'];
            if (in_array($entry['profile'], ['unknown', 'partial_info', 'meat_house'], true)) {
                $this->assertTrue($entry['profile'] !== 'unknown' || $s === [], 'the unknown fixture stays empty');
                $this->assertArrayNotHasKey('beef_free', $s, 'a meat house is never beef-free');
            }
            if (($s['vegan']['support'] ?? null) === 'supported') {
                $this->assertNotSame('not_supported', $s['dairy_free']['support'] ?? null);
            }
            if (($s['allergen_shellfish']['support'] ?? null) === 'not_supported') {
                $this->assertNotSame('supported', $s['allergen_shellfish']['support']);
            }
        }
        $this->assertSame(DemoDietaryDataset::all(), (function () { DemoDietaryDataset::flush(); return DemoDietaryDataset::all(); })(), 'deterministic');
    }
}
