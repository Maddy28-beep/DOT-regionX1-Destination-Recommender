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

    public function test_allergies_weigh_most_and_tastes_least_and_a_taste_is_not_mandatory(): void
    {
        $byLabel = array_column(F::parse('allergic to peanuts, no pork, no spicy food'), null, 'label');

        $this->assertSame(4, $byLabel['peanuts allergy']['weight']);
        $this->assertSame(3, $byLabel['no pork']['weight']);
        $this->assertSame(1, $byLabel['no spicy food']['weight']);
        $this->assertTrue($byLabel['peanuts allergy']['mandatory']);
        $this->assertFalse($byLabel['no spicy food']['mandatory']);
        $this->assertGreaterThan(F::weight('strict'), F::weight('allergy'));
        $this->assertGreaterThan(F::weight('flexible'), F::weight('strict'));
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

        $this->assertSame(['halal', 'vegan', 'no pork'], array_column($all, 'label'));
        $this->assertSame([], F::combine(['none'], null));
        $this->assertSame([], F::combine([], 'none'));
    }

    public function test_the_weights_come_from_config_so_the_panel_can_change_them(): void
    {
        config(['food_restrictions.weights.allergy' => 6]);

        $this->assertSame(6, F::parse('allergic to peanuts')[0]['weight']);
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

    public function test_dietary_fit_is_the_weighted_share_of_mandatory_restrictions_met(): void
    {
        // allergy (4) not met, halal (3) met: 3 / 7.
        $fit = F::fit($this->restaurant('Cafe'), F::combine(['halal'], 'allergic to peanuts'), ['halal_certified' => $this->state('supported')]);

        $this->assertSame(round(3 / 7, 4), $fit['fit']);
        $this->assertFalse($fit['full']);
    }

    public function test_the_cuisine_the_traveller_likes_is_a_flexible_preference_that_only_moves_the_fit(): void
    {
        $halal = F::combine(['halal'], null);
        $states = ['halal_certified' => $this->state('supported')];

        $this->assertSame(1.0, F::fit($this->restaurant('Cafe'), $halal, $states, true)['fit']);
        $this->assertSame(0.75, F::fit($this->restaurant('Cafe'), $halal, $states, false)['fit'], '3 / (3 + 1)');
        $this->assertTrue(F::fit($this->restaurant('Cafe'), $halal, $states, false)['full'], 'a missed taste never stops a full match');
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
        $this->assertSame('No restaurants are currently confirmed to accommodate your food restrictions. Please contact the establishment directly to verify its dietary options before visiting.', F::noMatchMessage());
    }
}
