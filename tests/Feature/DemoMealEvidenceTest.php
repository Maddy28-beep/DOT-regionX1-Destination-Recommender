<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use App\Support\DemoMealEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The simulated structured meal evidence of the demonstration restaurants (demo:meal-evidence). */
class DemoMealEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DemoDietaryDataset::flush();
        $cuisines = ['Halal Filipino', 'Vegan Kitchen', 'Vegetarian', 'Seafood', 'Lechon', 'Korean', 'Filipino', 'Cafe', 'Bakery'];
        foreach (['Davao City', 'Davao de Oro'] as $r => $name) {
            $region = Region::firstOrCreate(['name' => $name]);
            foreach (range(1, 18) as $i) {
                Restaurant::create(['slug' => "demo-$r-$i-r11demo", 'name' => "Demo $r-$i [SAMPLE]", 'location' => $name, 'region_id' => $region->id,
                    'cuisine_type' => $cuisines[$i % count($cuisines)], 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
                    'latitude' => 7.0 + $i / 100, 'longitude' => 125.5 + $r / 10, 'opening_hours' => '8:00 AM–8:00 PM', 'price_tier' => 'Mid-range', 'is_demonstration' => true]);
            }
        }
        $real = Restaurant::create(['slug' => 'real-kusina', 'name' => 'Real Kusina', 'location' => 'Davao City', 'region_id' => $region->id, 'cuisine_type' => 'Filipino',
            'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.07, 'longitude' => 125.61]);
        $real->foodPreferences()->create(['preference' => 'vegetarian', 'status' => 'confirmed', 'support' => 'supported', 'data_origin' => 'verified',
            'source_name' => 'Menu', 'source_url' => 'https://example.org/menu', 'checked_on' => '2026-12-01', 'evidence' => 'Vegetable dishes on the menu.']);
    }

    private function rows(): \Illuminate\Database\Eloquent\Builder
    {
        return Record::query()->where('data_origin', Record::DEMONSTRATION);
    }

    public function test_a_dry_run_checks_everything_and_writes_nothing(): void
    {
        $this->artisan('demo:meal-evidence')->assertSuccessful()->expectsOutputToContain('Problems: 0');
        $this->assertSame(0, $this->rows()->count());
    }

    public function test_apply_writes_labelled_evidence_for_demonstration_restaurants_only_and_is_repeatable(): void
    {
        $real = Record::query()->where('data_origin', 'verified')->get()->toArray();

        $this->artisan('demo:meal-evidence', ['--apply' => true, '--checked-on' => '2026-12-10'])->assertSuccessful();
        $first = $this->rows()->orderBy('id')->get(['restaurant_id', 'preference', 'evidence'])->toArray();
        $this->artisan('demo:meal-evidence', ['--apply' => true, '--checked-on' => '2026-12-10'])->assertSuccessful();

        $this->assertSame($first, $this->rows()->orderBy('id')->get(['restaurant_id', 'preference', 'evidence'])->toArray(), 'deterministic');
        $this->assertNotEmpty($first);
        $this->assertSame($real, Record::query()->where('data_origin', 'verified')->get()->toArray(), 'real evidence untouched');
        $this->assertSame(0, $this->rows()->whereHas('restaurant', fn ($q) => $q->withoutGlobalScopes()->where('is_demonstration', false))->count());

        foreach ($this->rows()->get() as $row) {
            $this->assertStringContainsString('DEMONSTRATION', $row->evidence);
            $this->assertStringStartsWith('https://demonstration.example/', $row->source_url);
            $this->assertSame('confirmed', $row->status);
        }
    }

    public function test_one_option_meets_every_claim_together_and_never_contains_what_it_claims_to_avoid(): void
    {
        $built = DemoMealEvidence::build('2026-12-10');
        $this->assertSame([], DemoMealEvidence::validate($built));

        $combined = 0;
        foreach ($built as $entry) {
            if ($entry['rows'] === []) {
                $this->assertContains($entry['profile'], ['unknown', 'meat_house'], 'only restaurants claiming nothing are left without evidence');

                continue;
            }
            $main = json_decode($entry['rows'][0]['evidence'], true)['meal_options'][0];
            $this->assertSame([], array_diff($entry['claims'], $main['supports']), 'the first option meets every claim of the profile at once');
            $combined += count($main['supports']) >= 3 ? 1 : 0;
            $this->assertSame([], array_intersect(DemoMealEvidence::keysOf($main['contains']), DemoMealEvidence::forbiddenBy($main['supports'])));
        }
        $this->assertGreaterThan(0, $combined);
    }

    public function test_the_check_catches_an_inconsistent_option(): void
    {
        $built = DemoMealEvidence::build('2026-12-10');
        $id = collect($built)->search(fn ($e) => in_array('vegan', $e['claims'], true));
        $this->assertNotFalse($id);
        $evidence = json_decode($built[$id]['rows'][0]['evidence'], true);
        $evidence['meal_options'][0]['contains'][] = 'egg';
        $evidence['meal_options'][0]['supports'][] = 'allergy_durian';
        unset($evidence['meal_options'][0]['cross_contact_notes']);
        $built[$id]['rows'][0]['evidence'] = json_encode($evidence);

        $problems = implode("\n", DemoMealEvidence::validate($built));
        $this->assertStringContainsString('contains egg', $problems);
        $this->assertStringContainsString('allergy_durian', $problems);
        $this->assertStringContainsString('cross-contact', $problems);
    }

    public function test_the_evidence_is_unreachable_outside_demonstration_mode_and_rollback_removes_it(): void
    {
        $this->artisan('demo:meal-evidence', ['--apply' => true])->assertSuccessful();

        config(['food_restrictions.demo_mode' => false]);
        $this->assertSame(['real-kusina'], Restaurant::pluck('slug')->all(), 'the restaurants carrying it are hidden');
        $this->assertSame([], \App\Support\DietaryInformation::statesFor(Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->pluck('id')->all()));

        $this->artisan('demo:meal-evidence', ['--rollback' => true])->assertSuccessful();
        $this->assertSame(0, $this->rows()->count());
        $this->assertSame(1, Record::count(), 'the real record stays');
    }
}
