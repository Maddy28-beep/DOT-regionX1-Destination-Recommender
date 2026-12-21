<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Services\Recommendation\RestaurantFoodEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StrictFoodDemonstrationEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['food_restrictions.demo_mode' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function venue(string $origin = 'verified', bool $synthetic = false): Restaurant
    {
        $r = Restaurant::create(['name' => 'CONTROL ONLY [SAMPLE] '.uniqid(), 'slug' => uniqid('control-'), 'location' => 'Davao City',
            'is_accredited' => true, 'is_demonstration' => $synthetic]);
        $r->foodPreferences()->create(['preference' => 'combined_meal', 'status' => 'confirmed', 'support' => 'supported', 'data_origin' => $origin,
            'source_name' => 'CONTROL ONLY source', 'source_url' => 'https://fixture.example/control', 'checked_on' => '2026-12-10',
            'evidence' => json_encode(['version' => 1, 'statement' => 'CONTROL ONLY reviewed option', 'meal_options' => [[
                'name' => 'CONTROL ONLY combined option', 'supports' => ['vegan', 'allergy_papaya'], 'contains' => ['rice'],
                'ingredients_reviewed' => true, 'preparation_notes' => 'CONTROL ONLY documented preparation.',
                'allergens_accommodated' => ['papaya'], 'cross_contact_notes' => 'CONTROL ONLY documented cross-contact review.',
            ]]])]);

        return $r->load('foodPreferences');
    }

    private function assess(Restaurant $r): array
    {
        return app(RestaurantFoodEligibility::class)->assess($r, ['requirements' => ['vegan', 'allergy_papaya']]);
    }

    public function test_real_documented_evidence_works_in_both_modes(): void
    {
        $r = $this->venue();
        foreach ([false, true] as $mode) {
            config(['food_restrictions.demo_mode' => $mode]);
            $result = $this->assess($r);
            $this->assertTrue($result['eligible']);
            $this->assertFalse($result['synthetic']);
        }
    }

    public function test_synthetic_evidence_on_real_venue_is_excluded_when_off_even_if_relation_was_cached(): void
    {
        $r = $this->venue('demonstration');
        config(['food_restrictions.demo_mode' => true]);
        $on = $this->assess($r);
        $this->assertTrue($on['eligible']);
        $this->assertTrue($on['synthetic']);
        $this->assertStringContainsString('Synthetic dietary data', $on['demonstration_notice']);
        $this->assertStringContainsString('not verified', $on['demonstration_notice']);
        config(['food_restrictions.demo_mode' => false]);
        $this->assertFalse($this->assess($r)['eligible']);
    }

    public function test_synthetic_venue_cannot_use_real_evidence_as_an_off_mode_escape(): void
    {
        $r = $this->venue('verified', true);
        $this->assertFalse($this->assess($r)['eligible']);
        config(['food_restrictions.demo_mode' => true]);
        $this->assertTrue($this->assess($r)['synthetic']);
    }

    public function test_demonstration_mode_never_waives_the_combined_meal_contract(): void
    {
        $r = $this->venue('demonstration', true);
        $r->foodPreferences->first()->update(['evidence' => 'Synthetic attributes alone, no reviewed meal option.']);
        config(['food_restrictions.demo_mode' => true]);
        $this->assertFalse($this->assess($r->fresh('foodPreferences'))['eligible']);
    }

    public function test_five_independent_food_contexts_do_not_share_a_cached_eligibility_decision(): void
    {
        $r = $this->venue('demonstration');
        config(['food_restrictions.demo_mode' => true]);
        $gate = app(RestaurantFoodEligibility::class);
        foreach (['papaya', 'peanut', 'shrimp', 'sesame', 'coconut'] as $allergen) {
            $result = $gate->assess($r, ['requirements' => ['vegan', 'allergy_'.$allergen]]);
            $this->assertSame($allergen === 'papaya', $result['eligible']);
        }
    }

    public function test_malformed_allergen_metadata_fails_closed_without_a_type_warning(): void
    {
        $r = $this->venue();
        $row = $r->foodPreferences->first();
        $evidence = json_decode($row->evidence, true);
        $evidence['meal_options'][0]['allergens_accommodated'] = [['name' => 'papaya']];
        $row->update(['evidence' => json_encode($evidence)]);
        $this->assertFalse($this->assess($r->fresh('foodPreferences'))['eligible']);
    }

    public function test_documented_negative_support_in_new_schema_vetoes_positive_meal_evidence(): void
    {
        $r = $this->venue();
        $r->foodPreferences()->create(['preference' => 'allergy_papaya', 'support' => 'not_supported', 'data_origin' => 'verified', 'status' => 'confirmed',
            'source_name' => 'CONTROL ONLY negative review', 'source_url' => 'https://fixture.example/negative', 'checked_on' => '2026-12-10',
            'evidence' => 'CONTROL ONLY kitchen cannot accommodate papaya allergy.']);
        $this->assertSame('not_supported', $this->assess($r->fresh('foodPreferences'))['status']);
    }

    public function test_declaration_and_expired_evidence_never_become_verified_in_demo_mode(): void
    {
        $r = $this->venue('declared');
        config(['food_restrictions.demo_mode' => true, 'food_restrictions.trust_declared' => true]);
        $this->assertFalse($this->assess($r)['eligible']);
        $r = $this->venue('demonstration');
        $r->foodPreferences->first()->update(['checked_on' => '2025-01-01']);
        $this->assertFalse($this->assess($r->fresh('foodPreferences'))['eligible']);
    }
}
