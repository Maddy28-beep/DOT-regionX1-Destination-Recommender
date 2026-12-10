<?php

namespace Tests\Unit;

use App\Models\Restaurant;
use App\Support\FoodRestrictions as F;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The traveller's own words are read by fixed rules; what cannot be read is kept, never dropped, and never claimed met. */
class FoodRestrictionsTest extends TestCase
{
    private function labels(string $text): array
    {
        return array_column(F::parse($text), 'label');
    }

    public static function panelExamples(): array
    {
        return [
            'peanut allergy' => ['Allergic to peanuts', ['peanuts allergy']],
            'no pork' => ['No pork', ['no pork']],
            'no seafood' => ['No seafood', ['no seafood']],
            'lactose' => ['Lactose intolerant', ['lactose intolerance']],
            'gluten' => ['Gluten-free', ['gluten-free']],
            'spicy' => ['No spicy food', ['no spicy food']],
            'a list' => ['no pork, seafood and shrimp', ['no pork', 'no seafood', 'no shrimp']],
            'two allergies and a taste' => ['Allergic to peanuts and shellfish, no spicy', ['peanuts allergy', 'shellfish allergy', 'no spicy food']],
            'tagalog' => ['walang baboy at hipon', ['no pork', 'no shellfish']],
            'tagalog peanuts' => ['bawal ang mani', ['no peanuts']],
            'bisaya' => ['dili mokaon og baboy', ['no pork']],
            'a form option typed in words' => ['I am vegan and allergic to nuts', ['vegan', 'nuts allergy']],
        ];
    }

    #[DataProvider('panelExamples')]
    public function test_the_examples_from_the_panel_are_understood(string $text, array $expected): void
    {
        $this->assertSame($expected, $this->labels($text));
    }

    public function test_a_wish_or_an_answer_of_nothing_is_not_a_restriction(): void
    {
        foreach (['I love spicy food', 'none', 'N/A', 'nothing', 'I eat everything', 'non-vegetarian', '   '] as $text) {
            $this->assertSame([], F::parse($text), $text);
        }
    }

    public function test_wording_that_cannot_be_read_is_kept_as_a_mandatory_note_never_dropped(): void
    {
        $parsed = F::parse('kosher');

        $this->assertCount(1, $parsed);
        $this->assertSame('kosher', $parsed[0]['label']);
        $this->assertSame('other', $parsed[0]['kind']);
        $this->assertTrue($parsed[0]['mandatory']);
        $this->assertSame([], $parsed[0]['groups'], 'nothing can vouch for it');
    }

    public function test_an_allergy_and_a_rule_are_mandatory_and_a_taste_is_not_and_none_carries_a_weight(): void
    {
        $byLabel = array_column(F::parse('allergic to peanuts, no pork, no spicy food'), null, 'label');

        $this->assertTrue($byLabel['peanuts allergy']['mandatory']);
        $this->assertTrue($byLabel['no pork']['mandatory']);
        $this->assertFalse($byLabel['no spicy food']['mandatory']);
        $this->assertArrayNotHasKey('weight', $byLabel['peanuts allergy'], 'every restriction counts the same: no per-restriction weights');
    }

    public function test_none_stands_alone_and_unknown_options_are_dropped(): void
    {
        $this->assertSame(['halal'], F::normalise(['none', 'halal']));
        $this->assertSame(['none'], F::normalise(['none']));
        $this->assertSame(['vegan', 'halal'], F::normalise(['vegan', 'vegan', 'halal', 'kosher']));
        $this->assertSame([], F::normalise(null));
        $this->assertSame(['halal'], F::normalise('halal'), 'a bare string is one option (the form itself only accepts a list)');
        $this->assertSame([], F::normalise('kosher'));
    }

    public function test_the_typed_line_is_cleaned_and_capped(): void
    {
        $this->assertSame('No pork please', F::cleanNote("  <b>No</b>   pork\n\x07 please "));
        $this->assertNull(F::cleanNote('   '));
        $this->assertSame(F::NOTE_MAX, mb_strlen((string) F::cleanNote(str_repeat('a', 500))));
    }

    public function test_ticked_and_typed_restrictions_merge_without_repeats(): void
    {
        $all = F::combine(['halal', 'vegan'], 'I am vegan, no pork');

        // "no pork" is already covered by halal, so it is not counted a second time (and is shown in the reading as covered).
        $this->assertSame(['halal', 'vegan'], array_column($all, 'label'));
        $this->assertSame(['halal', 'vegan', 'no pork'], array_column(F::combine(['halal', 'vegan'], 'I am vegan, no pork', false), 'label'));
        $this->assertSame([], F::combine(['none'], null));
        $this->assertSame([], F::combine([], 'none'));
    }

    public function test_the_preference_match_weights_add_up_to_exactly_one_hundred_with_five_for_food_restrictions(): void
    {
        $weights = (new \ReflectionClass(\App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::class))->getReflectionConstant('PM_WEIGHTS')->getValue();

        $this->assertSame(5, $weights['food_restrictions']);
        $this->assertSame(100, array_sum($weights));
    }

    private function restaurant(string $cuisine): Restaurant
    {
        return new Restaurant(['name' => 'Test', 'cuisine_type' => $cuisine]);
    }

    private function state(string $support, string $origin = 'verified'): array
    {
        return ['support' => $support, 'origin' => $origin];
    }

    public function test_unknown_is_never_a_match_and_never_a_conflict(): void
    {
        $fit = F::fit($this->restaurant('Filipino'), F::combine(['halal'], null), []);

        $this->assertFalse($fit['conflict']);
        $this->assertFalse($fit['full']);
        $this->assertSame(0.0, $fit['fit']);
    }

    public function test_a_verified_supported_record_is_a_full_match(): void
    {
        $fit = F::fit($this->restaurant('Filipino'), F::combine(['halal'], null), ['halal_certified' => $this->state('supported')]);

        $this->assertTrue($fit['full']);
        $this->assertSame(1.0, $fit['fit']);
        $this->assertSame(['verified'], $fit['basis']);
    }

    public function test_a_not_supported_record_rules_the_restaurant_out(): void
    {
        $fit = F::fit($this->restaurant('Cafe'), F::combine(['vegan'], null), ['vegan' => $this->state('not_supported')]);

        $this->assertTrue($fit['conflict']);
    }

    public function test_a_not_supported_pork_free_record_rules_out_a_no_pork_traveller_but_halal_also_satisfies_it(): void
    {
        $pork = F::combine([], 'no pork');

        $this->assertTrue(F::fit($this->restaurant('Cafe'), $pork, ['pork_free' => $this->state('not_supported')])['conflict']);
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $pork, ['pork_free' => $this->state('supported')])['full']);
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $pork, ['halal_certified' => $this->state('supported')])['full']);
    }

    public function test_an_unvouched_cuisine_that_contradicts_a_restriction_is_a_conflict_but_a_record_overrides_it(): void
    {
        $shellfish = F::combine([], 'allergic to shrimp');
        $vegan = F::combine(['vegan'], null);

        $this->assertTrue(F::fit($this->restaurant('Filipino Seafood'), $shellfish, [])['conflict']);
        $this->assertFalse(F::fit($this->restaurant('Filipino'), $shellfish, [])['conflict']);
        $this->assertTrue(F::fit($this->restaurant('Steak & Seafood'), $vegan, [])['conflict']);
        $this->assertFalse(F::fit($this->restaurant('Steak & Seafood'), $vegan, ['vegan' => $this->state('supported')])['conflict']);
    }

    public function test_vegan_evidence_covers_vegetarian_but_not_the_other_way(): void
    {
        $this->assertTrue(F::fit($this->restaurant('Cafe'), F::combine(['vegetarian'], null), ['vegan' => $this->state('supported')])['full']);
        $this->assertFalse(F::fit($this->restaurant('Cafe'), F::combine(['vegan'], null), ['vegetarian' => $this->state('supported')])['full']);
    }

    public function test_seafood_needs_both_fish_and_shellfish_confirmed(): void
    {
        $seafood = F::combine([], 'no seafood');

        $this->assertFalse(F::fit($this->restaurant('Cafe'), $seafood, ['allergen_fish' => $this->state('supported')])['full']);
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $seafood, ['allergen_fish' => $this->state('supported'), 'allergen_shellfish' => $this->state('supported')])['full']);
    }

    public function test_declared_information_matches_only_when_trusted_and_demonstration_only_in_demo_mode(): void
    {
        $halal = F::combine(['halal'], null);
        $declared = ['halal_certified' => $this->state('supported', 'declared')];
        $demo = ['halal_certified' => $this->state('supported', 'demonstration')];

        $this->assertFalse(F::fit($this->restaurant('Cafe'), $halal, $declared)['full'], 'declared is shown but does not confirm by default');
        config(['food_restrictions.trust_declared' => true]);
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $halal, $declared)['full']);
        $this->assertSame(['declared'], F::fit($this->restaurant('Cafe'), $halal, $declared)['basis']);

        $this->assertFalse(F::fit($this->restaurant('Cafe'), $halal, $demo)['full'], 'demonstration data never confirms outside demonstration mode');
        config(['food_restrictions.demo_mode' => true]);
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $halal, $demo)['full']);
    }

    public function test_a_match_is_only_as_trusted_as_its_weakest_source(): void
    {
        config(['food_restrictions.trust_declared' => true]);
        $fit = F::fit($this->restaurant('Cafe'), F::combine(['halal', 'vegetarian'], null), [
            'halal_certified' => $this->state('supported'), 'vegetarian' => $this->state('supported', 'declared'),
        ]);

        $this->assertEqualsCanonicalizing(['verified', 'declared'], $fit['basis']);
    }

    public function test_the_food_restriction_match_is_matched_over_selected_with_equal_importance(): void
    {
        // Two selected (an allergy and halal), one matched: 1 / 2, whichever one it is.
        $fit = F::fit($this->restaurant('Cafe'), F::combine(['halal'], 'allergic to peanuts'), ['halal_certified' => $this->state('supported')]);

        $this->assertSame(0.5, $fit['fit']);
        $this->assertSame(1, $fit['matched_count']);
        $this->assertSame(2, $fit['selected_count']);
        $this->assertFalse($fit['full']);

        $fit = F::fit($this->restaurant('Cafe'), F::combine(['halal'], 'allergic to peanuts'), ['allergen_peanut' => $this->state('supported')]);
        $this->assertSame(0.5, $fit['fit'], 'an allergy matched counts exactly as much as halal matched');

        // Three selected, all matched: 3 / 3.
        $all = ['halal_certified' => $this->state('supported'), 'allergen_peanut' => $this->state('supported'), 'vegan' => $this->state('supported')];
        $this->assertSame(1.0, F::fit($this->restaurant('Cafe'), F::combine(['halal', 'vegan'], 'allergic to peanuts'), $all)['fit']);
    }

    public function test_a_restriction_the_traveller_did_not_select_never_lowers_the_match(): void
    {
        $fit = F::fit($this->restaurant('Cafe'), F::combine(['halal'], null), ['halal_certified' => $this->state('supported')]);

        $this->assertSame(1.0, $fit['fit'], 'only halal was selected; vegan, allergens and the rest are not counted against it');
        $this->assertSame(1, $fit['selected_count']);
    }

    public function test_a_declared_or_unknown_state_is_a_zero_not_a_match(): void
    {
        $halal = F::combine(['halal'], null);

        $this->assertSame(0.0, F::fit($this->restaurant('Cafe'), $halal, [])['fit']);
        $this->assertSame(0.0, F::fit($this->restaurant('Cafe'), $halal, ['halal_certified' => $this->state('supported', 'declared')])['fit'], 'declared is not trusted by default');
    }

    public function test_a_place_with_no_listing_is_never_a_match_or_a_conflict(): void
    {
        $fit = F::fit(null, F::combine(['halal'], 'allergic to peanuts'), []);

        $this->assertFalse($fit['conflict']);
        $this->assertFalse($fit['full']);
    }

    public function test_a_taste_alone_has_no_mandatory_items_so_every_restaurant_is_a_full_match(): void
    {
        $fit = F::fit($this->restaurant('Seafood'), F::combine([], 'no spicy food'), []);

        $this->assertFalse($fit['conflict']);
        $this->assertTrue($fit['full']);
        $this->assertNull(F::matchNote($fit, 'Bay Grill'));
    }

    public function test_the_match_note_names_the_source_and_never_guarantees_an_allergy(): void
    {
        config(['food_restrictions.trust_declared' => true]);
        $fit = F::fit($this->restaurant('Cafe'), F::combine([], 'allergic to peanuts'), ['allergen_peanut' => $this->state('supported', 'declared')]);
        $note = F::matchNote($fit, 'Bay Grill');

        $this->assertStringContainsString('declared by the establishment', $note);
        $this->assertStringContainsString('not a guarantee of allergy safety', $note);
    }

    public function test_the_interpretation_lists_everything_and_blocks_a_conflict(): void
    {
        $read = F::interpret(['vegan'], 'I eat pork');

        $this->assertNotSame([], $read['conflicts']);
        $this->assertSame(['vegan'], array_column($read['items'], 'key'));
        $this->assertNotSame(F::interpret(['vegan'], 'I eat pork!')['hash'], $read['hash'], 'a change of words asks for confirmation again');
    }

    public function test_none_with_a_restriction_keeps_the_restriction_and_says_so(): void
    {
        $read = F::interpret(['none', 'halal'], null);

        $this->assertSame(['halal'], array_column($read['items'], 'key'));
        $this->assertNotSame([], $read['notes']);
    }

    public function test_the_no_match_message_is_the_approved_wording(): void
    {
        $this->assertSame('No restaurants are currently confirmed to accommodate your food restrictions, and open within reach of this meal. Please contact the establishment directly to verify its dietary options before visiting.', F::noMatchMessage());
    }

    // ------------------------------------------------------------------------------------------------------ milk: avoiding vs allergy

    private function met(array $restrictions, array $states): bool
    {
        $s = [];
        foreach ($states as $attribute => $support) {
            $s[$attribute] = ['support' => $support, 'origin' => 'verified'];
        }

        return F::fit(null, $restrictions, $s)['full'];
    }

    public function test_no_milk_and_milk_allergy_are_read_differently(): void
    {
        $noMilk = F::combine([], 'no milk')[0];
        $allergy = F::combine([], 'milk allergy')[0];

        $this->assertSame('avoid:dairy', $noMilk['key']);
        $this->assertSame([['dairy_free', 'vegan']], $noMilk['groups']);
        $this->assertSame('allergy:dairy', $allergy['key']);
        $this->assertSame([['allergen_milk']], $allergy['groups']);
        $this->assertSame('avoid:dairy', F::combine([], 'lactose intolerance')[0]['key'], 'an intolerance is ingredient avoidance, not an allergy accommodation');
    }

    public function test_vegan_food_meets_avoiding_milk_but_never_a_milk_allergy(): void
    {
        $noMilk = F::combine([], 'no milk');
        $allergy = F::combine([], 'milk allergy');

        $this->assertTrue($this->met($noMilk, ['vegan' => 'supported']), 'vegan food has no milk');
        $this->assertTrue($this->met($noMilk, ['dairy_free' => 'supported']));
        $this->assertTrue($this->met($noMilk, ['dairy_free' => 'not_supported', 'vegan' => 'supported']), 'a vegan option is enough when the kitchen is not dairy-free overall');
        $this->assertFalse($this->met($noMilk, ['vegetarian' => 'supported']), 'vegetarian food can contain milk');

        $this->assertFalse($this->met($allergy, ['vegan' => 'supported']), 'vegan does not promise milk-allergy care or protection from cross-contact');
        $this->assertFalse($this->met($allergy, ['vegan' => 'supported', 'dairy_free' => 'supported']), 'dairy-free is not an allergy accommodation either');
        $this->assertTrue($this->met($allergy, ['allergen_milk' => 'supported']));
        $this->assertSame('not_supported', F::stateOf($allergy[0], ['allergen_milk' => ['support' => 'not_supported', 'origin' => 'verified']])[0]);
    }

    public function test_a_choice_another_already_covers_is_not_counted_twice(): void
    {
        $this->assertSame(['vegan'], array_column(F::combine(['vegan'], 'no milk'), 'key'), 'vegan already means no milk: one restriction, not two');
        $this->assertSame(['vegan'], array_column(F::combine(['vegan'], 'no milk, no eggs, no meat'), 'key'));
        $this->assertSame(['vegan', 'allergy:dairy'], array_column(F::combine(['vegan'], 'milk allergy'), 'key'), 'an allergy is never covered, it needs its own accommodation');
        $this->assertSame(['vegetarian', 'avoid:dairy'], array_column(F::combine(['vegetarian'], 'no milk'), 'key'), 'vegetarian does not cover milk');
        $this->assertSame(['halal'], array_column(F::combine(['halal'], 'no pork'), 'key'));

        $reading = F::interpret(['vegan'], 'no milk');
        $this->assertSame(['vegan'], array_column($reading['items'], 'key'));
        $this->assertStringContainsString('No milk is already covered by vegan', implode(' ', $reading['notes']));
    }

    public function test_covered_choices_do_not_distort_the_binary_match(): void
    {
        $vegan = ['vegan' => ['support' => 'supported', 'origin' => 'verified']];
        $one = F::fit(null, F::combine(['vegan'], 'no milk'), $vegan);
        $withAllergy = F::fit(null, F::combine(['vegan'], 'milk allergy'), $vegan);

        $this->assertSame(1, $one['selected_count']);
        $this->assertSame(1.0, $one['fit']);
        $this->assertSame(2, $withAllergy['selected_count'], 'vegan + milk allergy is two restrictions');
        $this->assertSame(0.5, $withAllergy['fit']);
        $this->assertFalse($withAllergy['full'], 'still not a confirmed match: the milk allergy is unconfirmed');
    }

    public function test_an_alternative_that_is_supported_is_not_undone_by_one_that_is_not(): void
    {
        $veg = F::combine(['vegetarian'], null);

        $this->assertTrue($this->met($veg, ['vegetarian' => 'supported', 'vegan' => 'not_supported']), 'vegetarian dishes without separate vegan ones');
        $this->assertTrue($this->met($veg, ['vegan' => 'supported']), 'a vegan restaurant is vegetarian');
        $this->assertSame('not_supported', F::stateOf($veg[0], ['vegetarian' => ['support' => 'not_supported', 'origin' => 'verified']])[0], 'recorded as not vegetarian: ruled out');
        $this->assertSame('unknown', F::stateOf($veg[0], ['vegan' => ['support' => 'not_supported', 'origin' => 'verified']])[0], 'no vegan options says nothing about vegetarian');
    }

    public static function everydayPhrases(): array
    {
        return [
            'English allergy' => ['Allergic to peanuts', ['allergy:peanut']],
            'English allergy 2' => ['Peanut allergy', ['allergy:peanut']],
            'Filipino allergy' => ['Allergy sa mani', ['allergy:peanut']],
            'Filipino avoid' => ['Bawal ang mani', ['avoid:peanut']],
            'Bisaya avoid' => ['Dili ko pwede og mani', ['avoid:peanut']],
            'English milk' => ['No milk', ['avoid:dairy']],
            'Filipino milk' => ['Bawal ang gatas', ['avoid:dairy']],
            'Bisaya seafood' => ['Dili ko pwede og seafood', ['avoid:seafood']],
            'Filipino pork' => ['Bawal ang baboy', ['avoid:pork']],
            'Filipino beef' => ['Bawal ang baka', ['avoid:beef']],
            'Bisaya beef' => ['Dili ako mokaon og baka', ['avoid:beef']],
            'Filipino egg' => ['Bawal ang itlog', ['avoid:egg']],
            'Bisaya fish' => ['Dili ko mokaon og isda', ['avoid:fish']],
            'Bisaya shrimp allergy' => ['Allergic sa hipon', ['allergy:shellfish']],
            'Filipino spelling' => ['May alerhiya ako sa itlog', ['allergy:egg']],
            'tree nuts' => ['tree nut allergy', ['allergy:nuts']],
            'wheat' => ['wheat allergy', ['allergy:gluten']],
            'two at once' => ['peanut allergy, no beef', ['allergy:peanut', 'avoid:beef']],
        ];
    }

    #[DataProvider('everydayPhrases')]
    public function test_everyday_english_filipino_and_bisaya_phrases_map_to_the_right_restriction(string $text, array $keys): void
    {
        $this->assertSame($keys, array_column(F::combine([], $text), 'key'));
    }

    public function test_something_that_cannot_be_read_is_shown_for_confirmation_never_silently_dropped(): void
    {
        $all = F::combine([], 'kosher');
        $this->assertCount(1, $all);
        $this->assertStringStartsWith('text:', $all[0]['key']);
        $this->assertSame([], $all[0]['groups'], 'nothing can confirm it, so it can only be listed as not confirmed');
    }

    public function test_avoiding_beef_is_met_by_beef_free_or_plant_based_food_but_a_steakhouse_cannot_be(): void
    {
        $beef = F::combine([], 'no beef');

        $this->assertTrue($this->met($beef, ['beef_free' => 'supported']));
        $this->assertTrue($this->met($beef, ['vegetarian' => 'supported']));
        $this->assertTrue($this->met($beef, ['vegan' => 'supported']));
        $this->assertFalse($this->met($beef, ['pork_free' => 'supported']));
        $this->assertFalse($this->met($beef, []));
        $this->assertSame(['vegan'], array_column(F::combine(['vegan'], 'no beef'), 'key'), 'vegan already means no beef');
    }
}
