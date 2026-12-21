<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use App\Support\PlanFitNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Food restrictions are rules, not tastes: only a restaurant confirmed to meet every one is ever assigned as a meal stop; when none is,
 * the meal is left to the traveller with a message and a separate, warned list of unconfirmed alternatives; a restaurant a record rules
 * out is never offered at all; budget, distance and closest-alternative fallbacks never relax them; demonstration data never leaks.
 */
class FoodRestrictionsPlannerTest extends TestCase
{
    use RefreshDatabase;

    // Match the planner controller and persisted origin columns, which deliberately retain three decimals.
    private const MAA = ['lat' => 7.049, 'lng' => 125.574, 'label' => 'Ma-a, Talomo, Davao City'];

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

    /**
     * One dietary record. origin 'verified' passes the strict evidence rules; 'declared' is the establishment's own word;
     * 'demonstration' is made-up data that only exists in demonstration mode.
     */
    private function record(Restaurant $restaurant, string $attribute, string $support = 'supported', string $origin = 'verified'): void
    {
        RestaurantFoodPreference::create([
            'restaurant_id' => $restaurant->id, 'preference' => $attribute, 'support' => $support, 'data_origin' => $origin,
            'status' => $origin === 'declared' ? 'declared' : 'confirmed',
            'source_url' => 'https://example.test/evidence', 'source_name' => 'Official page', 'evidence' => 'Listed on the menu.',
            'checked_on' => '2026-10-01',
            'certifier' => 'Test Certifier', 'certificate_reference' => 'C-1', 'coverage' => 'Whole restaurant',
            'valid_from' => '2026-01-01', 'expires_on' => '2027-12-31',
        ]);
        // Positive controls explicitly author ONE reviewed fixture meal. Separate attribute rows alone do not
        // establish combined accommodation. This is fictional test evidence, never imported into a real venue.
        $map = ['halal_certified' => 'halal_certified', 'vegan' => 'vegan', 'vegetarian' => 'vegetarian',
            'dairy_free' => 'avoid_milk', 'pork_free' => 'avoid_pork', 'beef_free' => 'avoid_beef', 'gluten_free' => 'gluten_free',
            'allergen_peanut' => 'allergy_peanut', 'allergen_nuts' => 'allergy_tree_nut', 'allergen_shellfish' => 'allergy_shellfish',
            'allergen_fish' => 'allergy_fish', 'allergen_milk' => 'allergy_milk', 'allergen_egg' => 'allergy_egg',
            'allergen_soy' => 'allergy_soy', 'allergen_sesame' => 'allergy_sesame'];
        $supports = $restaurant->foodPreferences()->where('support', 'supported')->where('data_origin', $origin)->pluck('preference')
            ->map(fn ($key) => $map[$key] ?? null)->filter()->all();
        if (in_array('vegan', $supports, true)) {
            $supports = array_merge($supports, ['avoid_milk', 'avoid_egg', 'avoid_pork']);
        }
        if (in_array('allergy_shellfish', $supports, true)) {
            $supports[] = 'allergy_shrimp';
        }
        if ($supports !== []) {
            $supports = array_values(array_unique($supports));
            $restaurant->foodPreferences()->updateOrCreate(['preference' => 'combined_meal'], [
                'support' => 'supported', 'status' => $origin === 'declared' ? 'declared' : 'confirmed', 'data_origin' => $origin,
                'source_url' => 'https://example.test/fixture-recipe', 'source_name' => 'Fictional reviewed test meal', 'checked_on' => '2026-10-01',
                'evidence' => json_encode(['version' => 1, 'statement' => 'Fictional controlled meal, not real venue information.', 'meal_options' => [[
                    'name' => 'Reviewed fixture rice meal', 'supports' => $supports, 'contains' => ['rice'], 'ingredients_reviewed' => true,
                    'preparation_notes' => 'Fictional reviewed preparation.', 'cross_contact_notes' => 'Fictional documented cross-contact handling.',
                    'allergens_accommodated' => array_values(array_map(fn ($key) => substr($key, 8), array_filter($supports, fn ($key) => str_starts_with($key, 'allergy_')))),
                ]]]),
            ]);
        }
    }

    /** The meal rows of a noon-start, one-day trip planned with the given answers. */
    private function meals(array $answers, int $days = 1, string $arrival = '12:00', array $slots = ['Afternoon'])
    {
        $region = Region::firstOrCreate(['name' => 'Davao City']);
        $places = [];
        foreach (range(1, $days) as $n) {
            $places[] = Destination::create([
                'slug' => 'a-park-'.$n.'-'.uniqid(), 'name' => 'A Park '.$n, 'location' => 'Davao City', 'region_id' => $region->id, 'type' => 'Nature & Adventure',
                'is_accredited' => true, 'rating' => 4.5, 'review_count' => 10, 'price_tier' => 'Mid-range', 'latitude' => 7.0666 + $n / 1000, 'longitude' => 125.5900,
            ]);
        }
        $preference = TouristPreference::create($answers + [
            'travel_days' => $days, 'travel_type' => 'Family', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'far',
            'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City',
            'start_date' => '2026-10-28', 'arrival_time' => $arrival,
            'origin_lat' => self::MAA['lat'], 'origin_lng' => self::MAA['lng'],
        ]);
        $itinerary = Itinerary::create(['preference_id' => $preference->id, 'total_days' => $days, 'generated_at' => now()]);

        app(ItineraryScheduleBuilder::class)->build(
            $itinerary,
            array_map(fn ($p) => ['row' => ['destination' => $p->load('region', 'tags'), 'drs' => 4.0], 'distance_km' => 1.0], $places),
            $preference, array_fill_keys(range(1, $days), $slots), self::MAA, null,
        );

        $this->itinerary = $itinerary;
        $this->preference = $preference;

        return $itinerary->items()->where('kind', 'meal')->orderBy('day_number')->orderBy('sort_order')->get();
    }

    private ?Itinerary $itinerary = null;

    private ?TouristPreference $preference = null;

    private function lunch(array $answers)
    {
        return $this->meals($answers)->first(fn ($row) => str_starts_with((string) $row->title, 'Lunch'));
    }

    private function lunchRow(array $answers)
    {
        return $this->lunch($answers);
    }

    public function test_without_restrictions_the_itinerary_is_unchanged(): void
    {
        $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $this->restaurant('Far Halal', 'Filipino', 7.0900, 125.5740);

        $without = $this->meals([])->map(fn ($m) => [$m->title, $m->restaurant_id, $m->note])->all();
        $none = $this->meals(['food_restrictions' => ['none']])->map(fn ($m) => [$m->title, $m->restaurant_id, $m->note])->all();

        $this->assertSame($without, $none);
        $this->assertNull($this->meals([])->first()->diet_alternatives);
    }

    public function test_one_restriction_assigns_only_a_verified_match_even_when_it_is_farther(): void
    {
        $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $halal = $this->restaurant('Halal Table', 'Filipino', 7.0600, 125.5740);
        $this->record($halal, 'halal_certified');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertSame($halal->id, $meal->restaurant_id);
        $this->assertStringContainsString('Meets halal (confirmed)', (string) $meal->note);
        $this->assertNull($meal->diet_alternatives);
    }

    public function test_the_only_compatible_restaurant_is_given_one_meal_a_day_never_two(): void
    {
        $r = $this->restaurant('Only Verified Vegan', 'Cafe', self::MAA['lat'], self::MAA['lng']);
        $this->record($r, 'vegan');
        $meals = $this->meals(['food_restrictions' => ['vegan']], 2, '07:00', ['Morning', 'Afternoon'])->where('day_number', 1);

        $this->assertGreaterThanOrEqual(2, $meals->count());
        $this->assertSame(1, $meals->where('restaurant_id', $r->id)->count());
        $this->assertSame([$r->id], $meals->pluck('restaurant_id')->filter()->unique()->values()->all(), 'never an unconfirmed substitute');
    }

    public function test_meals_vary_over_the_whole_trip_before_one_is_repeated_and_unknown_hours_come_second(): void
    {
        $known = $this->restaurant('Known Hours Cafe', 'Cafe', 7.0500, 125.5740);
        $this->record($known, 'vegan');
        foreach (['Chain - North', 'Chain - South', 'Leaf Corner', 'Root Table'] as $i => $name) {
            $r = $this->restaurant($name, 'Cafe', 7.0492 + $i / 10000, 125.5740);
            $r->update(['opening_hours' => null]);
            $this->record($r, 'vegan');
        }
        $meals = $this->meals(['food_restrictions' => ['vegan']], 4)->whereNotNull('restaurant_id')->values();
        $names = $meals->map(fn ($m) => \App\Services\Recommendation\MealVariety::brand(Restaurant::find($m->restaurant_id)->name));

        $this->assertGreaterThanOrEqual(4, $meals->count());
        $this->assertSame($known->id, $meals[0]->restaurant_id, 'known hours first');
        $this->assertCount(4, $names->take(4)->unique(), 'four names, two branches counted as one, before any repeat');
        $this->assertStringContainsString('call before you go', (string) $meals[1]->note);
    }

    public function test_breakfast_without_hours_on_record_only_goes_to_a_place_that_plausibly_serves_it(): void
    {
        $guard = app(\App\Services\Recommendation\RestaurantMealGuard::class);
        $at = fn (int $hour) => Carbon::parse('2026-10-28')->setTime($hour, 0);
        $bar = new Restaurant(['name' => 'Rustic Bar & Grill', 'cuisine_type' => 'Grill']);
        $cafe = new Restaurant(['name' => 'Corner', 'cuisine_type' => 'Cafe']);
        $this->assertFalse($guard->hoursAllow($bar, $at(7), $at(7), 60));
        $this->assertTrue($guard->hoursAllow($bar, $at(12), $at(12), 60));
        $this->assertTrue($guard->hoursAllow($cafe, $at(7), $at(7), 60));
    }

    public function test_two_branches_of_one_restaurant_are_not_both_given_meals_on_one_day(): void
    {
        foreach (['Green Chain - Bolton' => 7.0490, 'Green Chain - Bankerohan' => 7.0500] as $name => $lat) {
            $this->record($this->restaurant($name, 'Cafe', $lat, self::MAA['lng']), 'vegan');
        }
        $meals = $this->meals(['food_restrictions' => ['vegan']], 2, '07:00', ['Morning', 'Afternoon'])->where('day_number', 1);

        $this->assertGreaterThanOrEqual(2, $meals->count());
        $this->assertSame(1, $meals->whereNotNull('restaurant_id')->count());
    }

    public function test_every_mandatory_restriction_must_be_met_by_the_same_restaurant(): void
    {
        $halalOnly = $this->restaurant('Halal Only', 'Filipino', 7.0500, 125.5740);
        $both = $this->restaurant('Halal Peanut Free', 'Filipino', 7.0560, 125.5740);
        $this->record($halalOnly, 'halal_certified');
        $this->record($both, 'halal_certified');
        $this->record($both, 'allergen_peanut');

        $meal = $this->lunch(['food_restrictions' => ['halal'], 'food_restrictions_note' => 'allergic to peanuts']);

        $this->assertSame($both->id, $meal->restaurant_id);
    }

    public function test_a_typed_restriction_works_like_a_ticked_one(): void
    {
        $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $porkFree = $this->restaurant('Pork Free Kitchen', 'Filipino', 7.0560, 125.5740);
        $this->record($porkFree, 'pork_free');

        $this->assertSame($porkFree->id, $this->lunch(['food_restrictions_note' => 'No pork'])->restaurant_id);
    }

    public function test_when_nothing_is_confirmed_nothing_unverified_is_assigned_and_alternatives_are_listed_apart(): void
    {
        $near = $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $this->restaurant('Plain Filipino', 'Filipino', 7.0540, 125.5740);

        $meal = $this->lunch(['food_restrictions' => ['vegan']]);

        $this->assertNull($meal->restaurant_id, 'an unverified restaurant is never auto-assigned as the meal');
        $this->assertStringContainsString('(your choice)', $meal->title);
        $this->assertSame(\App\Support\FoodRestrictions::noMatchMessage(), $meal->note);
        $names = array_column($meal->diet_alternatives, 'name');
        $this->assertContains('Near Cafe', $names);
        $this->assertContains('Plain Filipino', $names);
        foreach ($meal->diet_alternatives[0]['items'] as $item) {
            $this->assertNotSame('supported', $item['state'], 'an alternative is never presented as supported when it is not confirmed');
        }
    }

    public function test_a_restaurant_a_record_rules_out_is_neither_assigned_nor_listed(): void
    {
        $meat = $this->restaurant('Meat House', 'Filipino', 7.0500, 125.5740);
        $this->record($meat, 'vegan', 'not_supported');
        $this->restaurant('Unknown Cafe', 'Cafe', 7.0560, 125.5740);

        $meal = $this->lunch(['food_restrictions' => ['vegan']]);

        $this->assertNull($meal->restaurant_id);
        $this->assertNotContains('Meat House', array_column($meal->diet_alternatives, 'name'));
        $this->assertContains('Unknown Cafe', array_column($meal->diet_alternatives, 'name'));
    }

    public function test_a_cuisine_that_goes_against_a_restriction_is_ruled_out_even_without_a_record(): void
    {
        $this->restaurant('Bay Seafood', 'Seafood', 7.0500, 125.5740);

        $meal = $this->lunch(['food_restrictions_note' => 'Allergic to shrimp']);

        $this->assertNull($meal->restaurant_id);
        $this->assertSame([], array_column((array) $meal->diet_alternatives, 'name'));
    }

    public function test_a_restriction_outranks_the_cuisine_the_traveller_would_like(): void
    {
        $this->restaurant('Sakura House', 'Japanese', 7.0500, 125.5740);
        $vegan = $this->restaurant('Green Table', 'Cafe', 7.0560, 125.5740);
        $this->record($vegan, 'vegan');

        $this->assertSame($vegan->id, $this->lunch(['food_cuisine' => 'Japanese', 'food_restrictions' => ['vegan']])->restaurant_id);
    }

    public function test_among_full_matches_the_liked_cuisine_decides(): void
    {
        $filipino = $this->restaurant('Halal Filipino', 'Filipino', 7.0500, 125.5740);
        $japanese = $this->restaurant('Halal Japanese', 'Japanese', 7.0501, 125.5740);
        $this->record($filipino, 'halal_certified');
        $this->record($japanese, 'halal_certified');

        $this->assertSame($japanese->id, $this->lunch(['food_cuisine' => 'Japanese', 'food_restrictions' => ['halal']])->restaurant_id);
    }

    public function test_an_unverified_declaration_never_becomes_documented_compatibility_from_a_trust_switch(): void
    {
        $declared = $this->restaurant('Declared Halal', 'Filipino', 7.0500, 125.5740);
        $this->record($declared, 'halal_certified', 'supported', 'declared');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);
        $this->assertNull($meal->restaurant_id);
        $this->assertSame('unknown', $meal->diet_alternatives[0]['items'][0]['state']);

        config(['food_restrictions.trust_declared' => true]);
        $meal = $this->lunch(['food_restrictions' => ['halal']]);
        $this->assertNull($meal->restaurant_id, 'Unverified declarations cannot bypass the strict evidence contract.');
    }

    public function test_demonstration_data_never_leaks_into_real_recommendations(): void
    {
        $sample = $this->restaurant('Sample Halal', 'Filipino', 7.0500, 125.5740);
        $this->record($sample, 'halal_certified', 'supported', 'demonstration');
        $demo = $this->restaurant('Made Up Halal [DEMO]', 'Halal', 7.0510, 125.5740);
        $demo->forceFill(['is_demonstration' => true])->save();
        $this->record($demo, 'halal_certified', 'supported', 'demonstration');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertNull($meal->restaurant_id, 'demonstration records and restaurants do not exist outside demonstration mode');
        foreach ((array) $meal->diet_alternatives as $alternative) {
            foreach ($alternative['items'] as $item) {
                $this->assertSame('unknown', $item['state'], 'a demonstration record counts for nothing outside demonstration mode');
            }
        }
        $this->assertNotContains('Made Up Halal [DEMO]', array_column((array) $meal->diet_alternatives, 'name'));
        $this->assertSame(0, Restaurant::query()->where('name', 'like', '%[DEMO]%')->count());
    }

    public function test_in_demonstration_mode_demo_data_is_used_and_labelled(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        $demo = $this->restaurant('Made Up Halal [DEMO]', 'Halal', 7.0510, 125.5740);
        $demo->forceFill(['is_demonstration' => true])->save();
        $this->record($demo, 'halal_certified', 'supported', 'demonstration');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertSame($demo->id, $meal->restaurant_id);
        $this->assertStringContainsString('(synthetic data)', (string) $meal->note);
    }

    public function test_the_distance_and_budget_fallbacks_never_relax_a_dietary_restriction(): void
    {
        // The only halal restaurant is beyond the meal search radius: it is not brought in, the restriction is kept.
        $far = $this->restaurant('Far Halal', 'Filipino', 7.2500, 125.5740);
        $this->record($far, 'halal_certified');

        $meal = $this->lunch(['food_restrictions' => ['halal'], 'distance_pref' => 'near', 'budget' => 'Budget']);

        $this->assertNull($meal->restaurant_id);
        $this->assertNotContains('Far Halal', array_column((array) $meal->diet_alternatives, 'name'));

        $ladder = (new \ReflectionClass(\App\Support\ClosestAlternatives::class))->getReflectionConstant('LADDER')->getValue();
        $this->assertNotContains('food', array_map(fn ($step) => is_array($step) ? ($step['key'] ?? null) : $step, array_keys($ladder) === range(0, count($ladder) - 1) ? $ladder : array_keys($ladder)));
    }

    public function test_the_plan_page_explains_the_situation_and_lists_alternatives_with_a_warning(): void
    {
        $this->restaurant('Plain Cafe', 'Cafe', 7.0500, 125.5740);
        $this->meals(['food_restrictions' => ['halal'], 'food_restrictions_note' => 'allergic to peanuts, kosher']);

        $page = $this->withSession([
            TripPlannerController::ITINERARY_KEY => $this->itinerary->id,
            TripPlannerController::PREFERENCE_KEY => $this->preference->id,
        ])->get(route('plan.itinerary'));

        $page->assertOk();
        $page->assertSee('id="food-restrictions-notice"', false);
        $page->assertSee('Your food restrictions:');
        $page->assertSee('No restaurants are currently confirmed to accommodate your food restrictions');
        $page->assertSee('Nearby restaurants, not confirmed for your restrictions');
        $page->assertSee('not confirmed matches', false);
        $page->assertSee('kosher');
    }

    public function test_the_plan_page_has_no_food_notice_without_restrictions(): void
    {
        $this->restaurant('Plain Cafe', 'Cafe', 7.0500, 125.5740);
        $this->meals([]);

        $this->withSession([
            TripPlannerController::ITINERARY_KEY => $this->itinerary->id,
            TripPlannerController::PREFERENCE_KEY => $this->preference->id,
        ])->get(route('plan.itinerary'))->assertOk()->assertDontSee('food-restrictions-notice', false);
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'travel_days' => 2, 'travel_type' => 'Family', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Hotel', 'distance_pref' => 'moderate', 'activities' => ['Nature'],
            'amenities' => ['Parking Area'], 'place_of_origin' => 'Cebu City',
        ];
    }

    /** Submits the words, then the confirmation exactly as the page would: its hash, the ticked items, and the confirm button. */
    private function postConfirmed(array $payload): \Illuminate\Testing\TestResponse
    {
        $first = $this->post('/plan', $payload);
        $reading = session('food_interpretation');
        $this->assertNotNull($reading, 'typed words are read back before a plan is built');

        return $this->post('/plan', $payload + [
            'food_interpretation_hash' => $reading['hash'], 'food_interpretation_ok' => 1,
            'food_confirmed' => array_column(array_filter($reading['items'], fn ($r) => $r['typed']), 'key'),
        ]);
    }

    public function test_typed_words_are_shown_back_and_nothing_is_saved_until_they_are_confirmed(): void
    {
        $before = TouristPreference::count();

        $response = $this->post('/plan', $this->payload(['food_restrictions_note' => 'Allergic to peanuts, kosher']));

        $response->assertRedirect(route('plan.edit').'#food-interpretation');
        $this->assertSame($before, TouristPreference::count(), 'no plan is generated before the traveller confirms');
        $reading = session('food_interpretation');
        $this->assertSame(['peanuts allergy', 'kosher'], array_column($reading['items'], 'label'));
        $this->assertSame([], $reading['conflicts']);

        $page = $this->withSession(['food_interpretation' => $reading, '_old_input' => $this->payload(['food_restrictions_note' => 'Allergic to peanuts, kosher'])])->get(route('plan.edit'));
        $page->assertSee('Please check how we read your food restrictions');
        $page->assertSee('peanuts allergy');
        $page->assertSee('kosher');
        $page->assertSee('That is right');
    }

    public function test_the_planner_page_reads_words_back_through_the_interpretation_endpoint(): void
    {
        $json = $this->postJson(route('plan.food-interpretation'), ['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'I eat pork'])->assertOk()->json();
        $this->assertTrue($json['needed']);
        $this->assertTrue($json['blocked'], 'a conflict cannot be confirmed');
        $this->assertStringContainsString('Please change one of them', $json['html']);
        $this->assertStringNotContainsString('data-food-confirm', $json['html']);

        $json = $this->postJson(route('plan.food-interpretation'), ['food_restrictions_note' => '<script>x</script> no pork'])->assertOk()->json();
        $this->assertFalse($json['blocked']);
        $this->assertStringContainsString('data-food-confirm', $json['html']);
        $this->assertStringNotContainsString('<script>', $json['html'], 'typed text is escaped');

        $this->assertFalse($this->postJson(route('plan.food-interpretation'), ['food_restrictions' => ['halal']])->json('needed'), 'ticks alone need no reading');
        $this->postJson(route('plan.food-interpretation'), ['food_restrictions_note' => str_repeat('a', 300)])->assertStatus(422);
    }

    public function test_the_wizard_submit_is_refused_with_a_message_until_the_reading_is_confirmed(): void
    {
        $before = TouristPreference::count();

        $this->postJson('/plan', $this->payload(['food_restrictions_note' => 'no pork']))->assertStatus(422)->assertJsonValidationErrors('food_restrictions_note');

        $this->assertSame($before, TouristPreference::count());
    }

    public function test_confirming_saves_the_plan_with_what_the_traveller_confirmed(): void
    {
        $this->postConfirmed($this->payload(['food_restrictions' => ['halal'], 'food_restrictions_note' => '  Allergic   to <b>peanuts</b> ']))->assertRedirect();
        $saved = TouristPreference::latest('id')->first();

        $this->assertSame(['halal'], $saved->food_restrictions);
        $this->assertSame('Allergic to peanuts', $saved->food_restrictions_note);
        $this->assertSame(['allergy:peanut'], $saved->food_restrictions_confirmed);
    }

    public function test_an_item_the_traveller_unticks_is_dropped(): void
    {
        $payload = $this->payload(['food_restrictions_note' => 'Allergic to peanuts, no pork']);
        $this->post('/plan', $payload);
        $reading = session('food_interpretation');
        $keys = array_column($reading['items'], 'key');

        $this->post('/plan', $payload + ['food_interpretation_hash' => $reading['hash'], 'food_interpretation_ok' => 1, 'food_confirmed' => [$keys[0]]])->assertRedirect();

        $this->assertSame([$keys[0]], TouristPreference::latest('id')->first()->food_restrictions_confirmed);
    }

    public function test_changing_the_words_after_the_reading_asks_again(): void
    {
        $payload = $this->payload(['food_restrictions_note' => 'no pork']);
        $this->post('/plan', $payload);
        $reading = session('food_interpretation');
        $before = TouristPreference::count();

        $this->post('/plan', ['food_restrictions_note' => 'no pork and no peanuts'] + $payload + ['food_interpretation_hash' => $reading['hash'], 'food_interpretation_ok' => 1, 'food_confirmed' => ['avoid:pork']])
            ->assertRedirect(route('plan.edit').'#food-interpretation');
        $this->assertSame($before, TouristPreference::count());
    }

    public function test_a_conflicting_answer_cannot_be_confirmed(): void
    {
        $payload = $this->payload(['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'I eat pork']);
        $this->post('/plan', $payload);
        $reading = session('food_interpretation');
        $this->assertNotSame([], $reading['conflicts']);
        $before = TouristPreference::count();

        $this->post('/plan', $payload + ['food_interpretation_hash' => $reading['hash'], 'food_interpretation_ok' => 1, 'food_confirmed' => []])
            ->assertRedirect(route('plan.edit').'#food-interpretation');
        $this->assertSame($before, TouristPreference::count());
    }

    public function test_ticked_options_alone_need_no_interpretation_step(): void
    {
        $this->post('/plan', $this->payload(['food_restrictions' => ['halal', 'vegan']]))->assertRedirect();

        $this->assertNull(session('food_interpretation'));
        $this->assertSame(['halal', 'vegan'], TouristPreference::latest('id')->first()->food_restrictions);
    }

    public function test_none_cannot_be_combined_and_anything_else_wins_over_it(): void
    {
        $this->post('/plan', $this->payload(['food_restrictions' => ['none', 'halal']]))->assertRedirect();
        $this->assertSame(['halal'], TouristPreference::latest('id')->first()->food_restrictions, 'never lose a restriction to a stray "None"');

        $this->post('/plan', $this->payload(['food_restrictions' => ['none']]))->assertRedirect();
        $this->assertSame(['none'], TouristPreference::latest('id')->first()->food_restrictions);
    }

    public function test_an_unanswered_form_clears_an_earlier_answer_and_bad_input_is_refused(): void
    {
        $this->postConfirmed($this->payload(['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'no pork']))->assertRedirect();
        $this->post('/plan', $this->payload())->assertRedirect();
        $saved = TouristPreference::latest('id')->first();
        $this->assertNull($saved->food_restrictions);
        $this->assertNull($saved->food_restrictions_note);
        $this->assertNull($saved->food_restrictions_confirmed);

        $this->post('/plan', $this->payload(['food_restrictions' => ['kosher']]))->assertSessionHasErrors('food_restrictions.0');
        $this->post('/plan', $this->payload(['food_restrictions_note' => str_repeat('a', 201)]))->assertSessionHasErrors('food_restrictions_note');
    }

    public function test_both_food_sections_are_visible_by_default_with_the_asked_placeholder(): void
    {
        $html = $this->get(route('plan.edit'))->getContent();

        $restrictions = strpos($html, 'id="food-restrictions"');
        $this->assertNotFalse($restrictions);
        $this->assertStringContainsString('placeholder="e.g., peanut allergy, no pork, lactose intolerance"', $html);
        $this->assertStringContainsString('Allergies or other food restrictions <span class="pc-optional">Optional</span>', $html);
        $this->assertStringContainsString('Choose all that apply. We’ll suggest restaurants with confirmed support.', $html);
        $this->assertStringContainsString('Dietary needs <span class="pc-optional">Optional</span>', $html);
        $this->assertStringContainsString('Please confirm dietary and allergy details directly with the restaurant.', $html);
        $this->assertLessThan(strpos($html, 'Choose all that apply.'), strpos($html, 'Dietary needs <span'), 'the description sits below the heading');
        foreach (['Halal', 'Vegan', 'Vegetarian', 'None'] as $label) {
            $this->assertStringContainsString('<span>'.$label.'</span>', $html);
        }
        $this->assertStringContainsString('name="food_restrictions[]" value="none"', $html);

        $js = (string) file_get_contents(public_path('js/plan-wizard.js'));
        $this->assertMatchesRegularExpression("/optionalGroup\('More preferences · amenities · optional', \[\.\.\.interests\.querySelectorAll\('\.pc-amenities'\)\]/u", $js, 'only amenities are folded away; both food sections stay visible');
    }

    public function test_the_saved_answers_come_back_on_the_form(): void
    {
        $this->post('/plan', $this->payload(['food_restrictions' => ['vegetarian']]))->assertRedirect();
        $saved = TouristPreference::latest('id')->first();

        $html = $this->withSession([TripPlannerController::PREFERENCE_KEY => $saved->id])->get(route('plan.edit'))->getContent();

        $this->assertMatchesRegularExpression('/value="vegetarian"\s+checked/', $html);
    }

    public function test_a_browse_filter_for_a_dietary_need_is_never_given_up_by_the_fallback(): void
    {
        $this->restaurant('Plain Cafe', 'Cafe', 7.0500, 125.5740);

        $response = $this->get('/restaurants?food[]=vegan&q=zzzzqqqq');

        $response->assertOk();
        $response->assertDontSee('id="closest-alternatives"', false);
        $this->get('/restaurants?q=zzzzqqqq')->assertSee('id="closest-alternatives"', false);
    }

    // ---- the restaurant recommendation score and the adaptive threshold --------------------------------------------------------------

    /** A latitude this many km north of where the traveller is (Ma-a). */
    private function north(float $km): float
    {
        return round(self::MAA['lat'] + $km / 111.2, 6);
    }

    private function verifiedHalal(string $name, float $km, string $cuisine = 'Filipino', ?string $tier = null): Restaurant
    {
        $restaurant = $this->restaurant($name, $cuisine, $this->north($km), self::MAA['lng']);
        $restaurant->update(['price_tier' => $tier]);
        $this->record($restaurant, 'halal_certified');

        return $restaurant;
    }

    public function test_a_restaurant_that_meets_the_first_threshold_is_a_full_match_with_no_notice(): void
    {
        $near = $this->verifiedHalal('Near Halal', 0.4);

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertSame($near->id, $meal->restaurant_id);
        $this->assertSame(0, $meal->meal_match['level']);
        $this->assertSame(0.75, $meal->meal_match['threshold']);
        $this->assertStringNotContainsString('Closest option', (string) $meal->note);
        $this->assertSame(0, PlanFitNotices::foodRestrictions($this->itinerary, $this->preference)['closest_meals']);
    }

    public function test_when_none_reaches_the_first_threshold_the_next_one_is_tried_and_the_traveller_is_told(): void
    {
        $this->verifiedHalal('Fair Halal', 3.0);

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertSame(1, $meal->meal_match['level'], '0.70 meets 0.60 but not 0.75');
        $this->assertStringContainsString('Closest option', (string) $meal->note);
        $this->assertSame(1, PlanFitNotices::foodRestrictions($this->itinerary, $this->preference)['closest_meals']);

    }

    public function test_the_second_relaxation_and_the_closest_eligible_fallback(): void
    {
        $this->verifiedHalal('Budget Mismatch Halal', 2.5, 'Filipino', 'Premium');
        $this->assertSame(2, $this->lunch(['food_restrictions' => ['halal'], 'budget' => 'Budget-friendly'])->meal_match['level'], 'A feasible option can meet 0.45 only because of a budget mismatch.');

        Restaurant::query()->delete();
        $this->verifiedHalal('Cuisine And Budget Mismatch Halal', 2.0, 'Filipino', 'Premium');
        $meal = $this->lunch(['food_restrictions' => ['halal'], 'budget' => 'Budget-friendly', 'food_cuisine' => 'Japanese']);
        $this->assertNotNull($meal->restaurant_id, 'Feasible and documented; only flexible cuisine and budget are relaxed.');
        $this->assertSame(3, $meal->meal_match['level']);
        $this->assertNull($meal->meal_match['threshold']);
    }

    public function test_a_restriction_is_never_relaxed_to_find_a_closer_restaurant(): void
    {
        // The nearest, best-scoring restaurant does not confirm halal; the confirmed one is far down the scale.
        $this->restaurant('Close Cafe', 'Cafe', $this->north(0.1), self::MAA['lng']);
        $far = $this->verifiedHalal('Far Halal', 7.5);

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertNull($meal->restaurant_id, 'Neither the unverified nearby venue nor an excessive return detour can be assigned.');
        $this->assertNull($meal->meal_match);
    }

    public function test_a_record_that_rules_a_close_restaurant_out_keeps_it_out_whatever_its_score(): void
    {
        $ruledOut = $this->restaurant('Pork Grill', 'Filipino', $this->north(0.1), self::MAA['lng']);
        $this->record($ruledOut, 'halal_certified', 'not_supported');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertNull($meal->restaurant_id);
        $this->assertNull($meal->meal_match);
        $this->assertStringNotContainsString('Pork Grill', json_encode($meal->diet_alternatives));
    }

    public function test_unknown_or_unverified_restaurants_stay_in_the_labelled_alternatives_never_a_confirmed_stop(): void
    {
        $this->restaurant('Unknown Cafe', 'Cafe', $this->north(0.1), self::MAA['lng']);
        $declared = $this->restaurant('Declared Cafe', 'Cafe', $this->north(0.2), self::MAA['lng']);
        $this->record($declared, 'halal_certified', 'supported', 'declared');

        $meal = $this->lunch(['food_restrictions' => ['halal']]);

        $this->assertNull($meal->restaurant_id, 'a perfect score for proximity cannot confirm what no verified record says');
        $this->assertNull($meal->meal_match);
        $this->assertSame(\App\Support\FoodRestrictions::noMatchMessage(), $meal->note);
        $this->assertCount(2, $meal->diet_alternatives);
    }

    public function test_none_selected_means_no_restaurant_score_and_the_usual_nearest_first_choice(): void
    {
        $this->restaurant('Plain Cafe', 'Cafe', $this->north(6.0), self::MAA['lng']);

        $meal = $this->lunch(['food_restrictions' => ['none']]);

        $this->assertNotNull($meal->restaurant_id);
        $this->assertNull($meal->meal_match, 'nothing to relax, so nothing is scored or flagged');
        $this->assertStringNotContainsString('Closest option', (string) $meal->note);
    }

    public function test_several_restrictions_and_a_typed_allergy_must_all_be_met_before_the_score_matters(): void
    {
        $halalOnly = $this->verifiedHalal('Halal Only', 0.2);
        $all = $this->verifiedHalal('Halal Vegan Peanut-safe', 3.0);
        $this->record($all, 'vegan');
        $this->record($all, 'allergen_peanut');

        $meal = $this->lunch(['food_restrictions' => ['halal', 'vegan'], 'food_restrictions_note' => 'allergic to peanuts']);

        $this->assertSame($all->id, $meal->restaurant_id, 'the closer one meets only one of three');
        $this->assertNotSame($halalOnly->id, $meal->restaurant_id);
        $this->assertSame(1, $meal->meal_match['level']);
    }

    public function test_cuisine_and_budget_can_lift_a_farther_restaurant_into_a_stricter_threshold(): void
    {
        // Near: 0.9 proximity, wrong cuisine, right budget (0.5 + 0 + 0.25 over 1 = 0.725). Farther: 0.7 proximity, right cuisine and budget (0.85).
        $near = $this->verifiedHalal('Near Cafe Halal', 0.5, 'Cafe', 'Mid-range');
        $far = $this->verifiedHalal('Japanese Halal', 3.0, 'Japanese', 'Mid-range');

        $meal = $this->lunch(['food_cuisine' => 'Japanese', 'budget' => 'Mid-range', 'food_restrictions' => ['halal']]);

        $this->assertSame($far->id, $meal->restaurant_id);
        $this->assertSame(0, $meal->meal_match['level']);
        $this->assertNotSame($near->id, $meal->restaurant_id);
    }

    public function test_the_plan_page_shows_the_closest_alternatives_message(): void
    {
        $this->verifiedHalal('Fair Halal', 3.0);
        $this->meals(['food_restrictions' => ['halal']]);
        $itinerary = $this->itinerary;
        $this->assertGreaterThan(0, PlanFitNotices::foodRestrictions($itinerary, $this->preference)['closest_meals']);

        $this->withSession([
            TripPlannerController::ITINERARY_KEY => $itinerary->id,
            TripPlannerController::PREFERENCE_KEY => $this->preference->id,
        ])->get(route('plan.itinerary'))->assertOk()
            ->assertSee('closest option')
            ->assertSee('Closest option');
    }

    public function test_a_restaurant_never_serves_two_meals_on_the_same_day(): void
    {
        $first = $this->restaurant('Green Plate', 'Vegetarian', 7.0500, 125.5740);
        $second = $this->restaurant('Leaf Kitchen', 'Vegetarian', 7.0700, 125.5740);
        $this->record($first, 'vegetarian');
        $this->record($second, 'vegetarian');

        $meals = $this->meals(['food_restrictions' => ['vegetarian']], 2, '07:00', ['Morning', 'Afternoon']);

        foreach ($meals->groupBy('day_number') as $day => $rows) {
            $ids = $rows->pluck('restaurant_id')->filter()->values();
            $this->assertSame($ids->unique()->count(), $ids->count(), "Day $day repeats a restaurant.");
        }
        $this->assertSame(2, $meals->where('day_number', 1)->pluck('restaurant_id')->filter()->unique()->count());
    }

    public function test_one_matching_restaurant_can_repeat_when_no_other_documented_feasible_choice_exists(): void
    {
        $only = $this->restaurant('Green Plate', 'Vegetarian', 7.0500, 125.5740);
        $this->record($only, 'vegetarian');

        $meals = $this->meals(['food_restrictions' => ['vegetarian']], 2, '07:00', ['Morning', 'Afternoon']);

        foreach ($meals->groupBy('day_number') as $day => $rows) {
            $this->assertSame([$only->id], $rows->pluck('restaurant_id')->filter()->unique()->values()->all(), "Day $day never substitutes an unverified venue.");
        }
        // Variety is flexible: the next day also uses the documented venue when feasible.
        $this->assertTrue($meals->where('day_number', 2)->contains('restaurant_id', $only->id));
    }

    public function test_wider_radius_cannot_override_the_return_travel_allowance(): void
    {
        $near = $this->restaurant('Green Plate', 'Vegetarian', 7.0500, 125.5740);
        // About 12 km from the start: past the usual 10 km meal radius, inside the widened 15 km one.
        $farther = $this->restaurant('Hill Greens', 'Vegetarian', 7.1600, 125.5740);
        $this->record($near, 'vegetarian');
        $this->record($farther, 'vegetarian');

        $used = $this->meals(['food_restrictions' => ['vegetarian']], 2)->pluck('restaurant_id')->filter()->values();

        $this->assertNotContains($farther->id, $used->all(), 'A 12 km trip is not a feasible meal detour.');
        $this->assertSame([$near->id], $used->unique()->values()->all());
    }

    public function test_a_new_restaurant_farther_than_the_widened_reach_does_not_stop_a_repeat(): void
    {
        $near = $this->restaurant('Green Plate', 'Vegetarian', 7.0500, 125.5740);
        $tooFar = $this->restaurant('Mountain Greens', 'Vegetarian', 7.2500, 125.5740); // about 22 km
        $this->record($near, 'vegetarian');
        $this->record($tooFar, 'vegetarian');

        $used = $this->meals(['food_restrictions' => ['vegetarian']], 2)->pluck('restaurant_id')->filter();

        $this->assertNotContains($tooFar->id, $used->all());
        $this->assertSame(2, $used->filter(fn ($id) => $id === $near->id)->count(), 'With nothing new in reach, the confirmed restaurant comes back on the next day.');
    }

    public function test_without_restrictions_a_restaurant_does_not_repeat_on_the_same_day_either(): void
    {
        $near = $this->restaurant('Near Cafe', 'Cafe', 7.0500, 125.5740);
        $this->restaurant('Far Grill', 'Filipino', 7.0900, 125.5740);

        $day = $this->meals([], 1, '07:00', ['Morning', 'Afternoon'])->where('day_number', 1);

        $this->assertLessThanOrEqual(1, $day->where('restaurant_id', $near->id)->count());
    }

    /** Thirteen restaurants around the origin, one per demonstration profile slot, so the overlay has every kind to deal out. */
    private function crowd(bool $synthetic = false): void
    {
        foreach (range(1, 13) as $n) {
            $r = $this->restaurant('Crowd Place '.$n.' [SAMPLE]', 'Filipino', 7.0489 + $n / 1000, 125.5736 + (($n % 3) - 1) / 1000);
            if ($synthetic) {
                $r->forceFill(['is_demonstration' => true])->save();
            }
        }
    }

    public function test_demonstration_overlay_only_assigns_restaurants_that_really_meet_the_restriction(): void
    {
        $this->crowd(true);
        config(['food_restrictions.demo_mode' => true]);
        \App\Support\DemoDietaryDataset::flush();
        $this->artisan('demo:meal-evidence', ['--apply' => true, '--checked-on' => '2026-10-01'])->assertSuccessful();

        $assigned = 0;
        foreach (['halal' => 'halal_certified', 'vegan' => 'vegan', 'vegetarian' => 'vegetarian'] as $choice => $attribute) {
            foreach ($this->meals(['food_restrictions' => [$choice]]) as $meal) {
                if ($meal->restaurant_id === null) {
                    continue;
                }
                $assigned++;
                $profile = \App\Support\DemoDietaryDataset::all()[$meal->restaurant_id]['states'];
                $this->assertSame('supported', $profile[$attribute]['support'] ?? null, "a $choice meal is only ever at a restaurant that supports it");
                $this->assertStringContainsString('(synthetic data)', (string) $meal->note);
            }
        }
        $this->assertGreaterThan(0, $assigned, 'Structured demonstration controls must actually produce assigned meals.');
    }

    public function test_demonstration_overlay_never_changes_a_plan_without_restrictions(): void
    {
        $this->crowd();
        $plain = $this->meals([])->map(fn ($m) => [$m->title, $m->restaurant_id, $m->note])->all();

        config(['food_restrictions.demo_mode' => true]);
        \App\Support\DemoDietaryDataset::flush();
        $withOverlay = $this->meals([])->map(fn ($m) => [$m->title, $m->restaurant_id, $m->note])->all();
        $none = $this->meals(['food_restrictions' => ['none']])->map(fn ($m) => [$m->title, $m->restaurant_id, $m->note])->all();

        $this->assertCount(count($plain), $withOverlay, 'The overlay must not remove unrestricted meal slots.');
        $this->assertCount(count($plain), $none);
        foreach ([$plain, $withOverlay, $none] as $tripMeals) {
            foreach ($tripMeals as [, $restaurantId, $note]) {
                $this->assertNotNull($restaurantId, 'A new trip may vary its venue, but unrestricted meals remain assigned.');
                $this->assertNull($note, 'Dietary overlay must not add a restriction or synthetic compatibility claim to an unrestricted meal.');
            }
        }
        $this->assertNull($this->itinerary->items()->where('kind', 'meal')->whereNotNull('meal_match')->first(), 'no restriction, no restaurant score');
    }

    public function test_demonstration_overlay_leaves_the_food_category_out_of_preference_match_when_nothing_is_selected(): void
    {
        $this->crowd();
        config(['food_restrictions.demo_mode' => true]);
        \App\Support\DemoDietaryDataset::flush();
        $destination = Destination::create(['slug' => 'near-park', 'name' => 'Near Park', 'location' => 'Davao City', 'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id,
            'type' => 'Nature & Adventure', 'is_accredited' => true, 'rating' => 4, 'review_count' => 1, 'latitude' => 7.05, 'longitude' => 125.575]);

        $none = new \App\Services\Recommendation\ContentBased\FoodRestrictionMatch([]);
        $halal = new \App\Services\Recommendation\ContentBased\FoodRestrictionMatch(\App\Support\FoodRestrictions::combine(['halal'], null));

        $this->assertNull($none->forDestination($destination), 'nothing selected: not applicable, never zero');
        $this->assertNotNull($halal->forDestination($destination));
        $this->assertGreaterThan(0, $halal->forDestination($destination));
    }

    /** Restaurant ids with their demonstration answers, for the four milk scenarios below. */
    private function milkScenario(array $answers): array
    {
        $profiles = \App\Support\DemoDietaryDataset::all();

        return $this->meals($answers)->filter(fn ($m) => $m->restaurant_id !== null)
            ->map(fn ($m) => [$m->restaurant_id, $profiles[$m->restaurant_id]['states']])->values()->all();
    }

    public function test_vegan_with_no_milk_is_planned_exactly_like_vegan_and_vegan_with_a_milk_allergy_needs_the_accommodation(): void
    {
        foreach (range(1, 26) as $n) {
            $this->restaurant('Milk Test '.$n, 'Filipino', 7.0489 + $n / 2000, 125.5736 + (($n % 5) - 2) / 1000)->forceFill(['is_demonstration' => true])->save();
        }
        config(['food_restrictions.demo_mode' => true]);
        \App\Support\DemoDietaryDataset::flush();
        $this->artisan('demo:meal-evidence', ['--apply' => true, '--checked-on' => '2026-10-01'])->assertSuccessful();

        $vegan = $this->milkScenario(['food_restrictions' => ['vegan']]);
        $veganNoMilk = $this->milkScenario(['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'no milk']);
        $noMilk = $this->milkScenario(['food_restrictions_note' => 'no milk']);
        $veganMilkAllergy = $this->milkScenario(['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'milk allergy']);

        $this->assertNotSame([], $vegan, 'vegan meals are found');
        $this->assertNotSame([], $veganMilkAllergy, 'restaurants that explicitly accommodate a milk allergy exist in the demonstration dataset');
        $this->assertCount(count($vegan), $veganNoMilk, 'Redundant no milk must not remove vegan meal options.');
        foreach ($veganNoMilk as [, $states]) {
            $this->assertSame('supported', $states['vegan']['support'] ?? null);
        }

        foreach ($noMilk as [, $states]) {
            $this->assertTrue(($states['dairy_free']['support'] ?? null) === 'supported' || ($states['vegan']['support'] ?? null) === 'supported', 'no milk is met by dairy-free or vegan food');
        }
        foreach ($veganMilkAllergy as [, $states]) {
            $this->assertSame('supported', $states['vegan']['support'] ?? null);
            $this->assertSame('supported', $states['allergen_milk']['support'] ?? null, 'a milk allergy needs the allergy accommodation, vegan alone is not enough');
        }
    }

    public function test_what_the_restaurant_page_shows_is_what_the_planner_uses_vegan_with_no_milk(): void
    {
        // A plant-based restaurant whose page says "Vegan options: Available" and "Vegetarian options: Available" (verified, with a source),
        // and nothing about dairy. The diagnostic case behind the vegan + "no milk" report, built generically (no name is special-cased).
        $vegan = $this->restaurant('Plant Kitchen', 'Vegan', 7.0670, 125.5905);
        $this->record($vegan, 'vegan');
        $this->record($vegan, 'vegetarian');
        $this->restaurant('Grill House', 'Filipino', 7.0671, 125.5906);

        $page = $this->get(route('restaurants.show', $vegan))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Vegan options.*?Available/s', $page);
        $this->assertMatchesRegularExpression('/Vegetarian options.*?Available/s', $page);

        foreach ([[['vegan'], null], [['vegan'], 'no milk'], [[], 'no milk'], [['vegetarian'], null]] as [$ticks, $note]) {
            $stops = $this->meals(['food_restrictions' => $ticks, 'food_restrictions_note' => $note]);
            $this->assertTrue($stops->contains('restaurant_id', $vegan->id), 'the planner uses what the page shows: '.json_encode([$ticks, $note]));
            $this->assertSame([$vegan->id], $stops->pluck('restaurant_id')->filter()->unique()->values()->all(), 'and only the restaurant that confirms it');
        }

        // Avoiding ingredients is met, an allergy is not: nothing on the page promises milk-allergy care.
        $stops = $this->meals(['food_restrictions' => ['vegan'], 'food_restrictions_note' => 'milk allergy']);
        $this->assertNull($stops->first()->restaurant_id, 'a milk allergy needs the restaurant to say so');
    }

    // ------------------------------------------------------------------------------------------------------ variety across the trip

    public function test_meals_use_different_qualifying_restaurants_instead_of_the_same_one(): void
    {
        foreach (range(1, 6) as $n) {
            // Comparable walking detours: variety may break ties, never add a driving trip just for variety.
            $this->verifiedHalal('Variety Halal '.$n, 0.04 + $n / 100);
        }

        $stops = $this->meals(['food_restrictions' => ['halal']], 3);
        $ids = $stops->pluck('restaurant_id')->all();
        $assigned = array_values(array_filter($ids));

        $this->assertNotEmpty($assigned);
        $this->assertSame(0, $stops->whereNull('restaurant_id')->count(), 'variety must not cause fallback meals');
        foreach (array_slice($ids, 1) as $i => $id) {
            $this->assertNotSame($ids[$i], $id, 'no meal repeats the one just before it');
        }
        $this->assertGreaterThanOrEqual(min(count($assigned), 5), count(array_unique($assigned)), 'six qualify, so at least five different ones are used');
    }

    public function test_a_single_qualifying_restaurant_is_repeated_rather_than_leaving_meals_without_one(): void
    {
        $only = $this->verifiedHalal('The Only Halal', 0.3);
        $this->restaurant('Not Halal Grill', 'Filipino', $this->north(0.2), self::MAA['lng']);

        $stops = $this->meals(['food_restrictions' => ['halal']], 2);

        $this->assertSame(0, $stops->whereNull('restaurant_id')->count(), 'repeating the one eligible restaurant beats a fallback meal: '.$stops->toJson());
        $this->assertSame([$only->id], $stops->pluck('restaurant_id')->unique()->values()->all());
    }

    public function test_variety_never_brings_in_a_restaurant_that_does_not_meet_the_restriction(): void
    {
        foreach (range(1, 3) as $n) {
            $this->verifiedHalal('Halal Place '.$n, $n / 10);
        }
        foreach (range(1, 6) as $n) {
            $this->restaurant('Plain Place '.$n, 'Filipino', $this->north($n / 10), self::MAA['lng']);
        }

        $stops = $this->meals(['food_restrictions' => ['halal']], 3);
        $names = Restaurant::whereIn('id', $stops->pluck('restaurant_id')->filter())->pluck('name');

        $this->assertNotEmpty($names);
        $this->assertTrue($names->every(fn ($n) => str_starts_with($n, 'Halal Place')), 'only the halal restaurants, however many plain ones are near');
    }

    public function test_variety_and_thresholds_never_relax_an_allergy(): void
    {
        // Only two restaurants confirm a peanut allergy; six more are nearer, open and plainly "better" on every flexible preference.
        foreach (range(1, 2) as $n) {
            $r = $this->restaurant('Peanut Safe '.$n, 'Filipino', $this->north(2 + $n / 10), self::MAA['lng']);
            $this->record($r, 'allergen_peanut');
        }
        foreach (range(1, 6) as $n) {
            $this->restaurant('Nearer Plain '.$n, 'Filipino', $this->north($n / 20), self::MAA['lng']);
        }
        $unknown = $this->restaurant('Nearer Unknown', 'Filipino', $this->north(0.05), self::MAA['lng']);
        // A real "not confirmed" placeholder, as the live data has (a confirmed record with no support value would count as supported).
        RestaurantFoodPreference::create(['restaurant_id' => $unknown->id, 'preference' => 'allergen_peanut', 'status' => 'not_confirmed', 'support' => 'unknown', 'data_origin' => 'verified', 'checked_on' => '2026-10-01']);
        $declared = $this->restaurant('Nearer Declared', 'Filipino', $this->north(0.06), self::MAA['lng']);
        $this->record($declared, 'allergen_peanut', 'supported', 'declared');

        $stops = $this->meals(['food_restrictions_note' => 'peanut allergy'], 3);
        $names = Restaurant::whereIn('id', $stops->pluck('restaurant_id')->filter())->pluck('name');

        $this->assertNotEmpty($names);
        $this->assertTrue($names->every(fn ($n) => str_starts_with($n, 'Peanut Safe')), 'only restaurants that confirm the allergy, however many nearer ones do not or only say so themselves');
    }
    public function test_new_trips_can_choose_different_first_restaurants_among_equally_eligible_options(): void
    {
        $allowed = [];
        foreach (range(1, 6) as $n) {
            $allowed[] = $this->verifiedHalal('Comparable halal '.$n, 0.5)->id;
        }
        $choices = [];
        foreach (range(1, 6) as $n) {
            $meal = $this->lunch(['food_restrictions' => ['halal']]);
            $this->assertContains($meal->restaurant_id, $allowed);
            $choices[] = $meal->restaurant_id;
        }
        $this->assertGreaterThan(1, count(array_unique($choices)), 'Fresh trips should not always start at the same eligible restaurant.');
    }
    public function test_flexible_budget_does_not_force_repeating_the_previous_eligible_nearby_meal(): void
    {
        foreach (range(1, 4) as $n) {
            $this->verifiedHalal('Comparable variety '.$n, 0.08)->update(['price_tier' => $n === 1 ? 'Mid-range' : 'Budget-Friendly']);
        }
        $stops = $this->meals(['food_restrictions' => ['halal']], 4);
        $ids = $stops->pluck('restaurant_id')->all();
        $this->assertNotContains(null, $ids);
        foreach (array_slice($ids, 1) as $i => $id) {
            $this->assertNotSame($ids[$i], $id, 'Flexible price preference cannot repeatedly defeat an available comparable meal.');
        }
        $this->assertCount(4, array_unique($ids));
    }
}
