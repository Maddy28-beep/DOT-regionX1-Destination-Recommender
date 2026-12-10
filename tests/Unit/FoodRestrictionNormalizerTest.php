<?php

namespace Tests\Unit;

use App\Services\Recommendation\FoodRestrictionNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FoodRestrictionNormalizerTest extends TestCase
{
    public static function phrases(): array
    {
        return [
            ["I'm allergic to shrimp.", ['allergy_shrimp']],
            ['No peanuts or peanut oil.', ['allergy_peanut']],
            ['I cannot eat dairy products.', ['allergy_milk']],
            ['Allergic to eggs and seafood.', ['allergy_egg', 'allergy_seafood']],
            ['No pork or pork-based ingredients.', ['avoid_pork']],
            ['Dili ko pwede mokaon ug hipon.', ['allergy_shrimp']],
            ['Bawal sa akin ang mani.', ['allergy_peanut']],
            ['ALLERGIC TO SOY AND SESAME', ['allergy_sesame', 'allergy_soy']],
            ['Allergic to mushrooms, garlic and coconut.', ['allergy_coconut', 'allergy_garlic', 'allergy_mushroom']],
            ['Allergic to shellfish and wheat.', ['allergy_shellfish', 'allergy_wheat']],
            ["I'm allergic to shrimp and peanuts, and I don't eat pork.", ['allergy_peanut', 'allergy_shrimp', 'avoid_pork']],
            ['Allergic to whey and tahini.', ['allergy_milk', 'allergy_sesame']],
            ['Alergic to peenut and shimp.', ['allergy_peanut', 'allergy_shrimp']],
            ['Allergic to papaya and dragon fruit.', ['allergy_dragon_fruit', 'allergy_papaya']],
            ['vegeterian and halal', ['halal_certified', 'vegetarian']],
            ['Lactose intolerant', ['avoid_milk']],
            ['No milk', ['avoid_milk']],
            ['Avoid dairy', ['avoid_milk']],
            ['No milk because of a milk allergy', ['allergy_milk']],
        ];
    }

    #[DataProvider('phrases')]
    public function test_normalizes_multilingual_and_custom_restrictions(string $phrase, array $expected): void
    {
        $parsed = (new FoodRestrictionNormalizer)->normalize([], $phrase);
        sort($expected);
        $this->assertSame($expected, $parsed['requirements']);
        $this->assertSame([], $parsed['unresolved']);
    }

    #[DataProvider('ambiguous')]
    public function test_ambiguity_requires_clarification(string $phrase): void
    {
        $this->assertNotEmpty((new FoodRestrictionNormalizer)->normalize([], $phrase)['unresolved']);
    }

    public static function ambiguous(): array
    {
        return [['Maybe shrimp is okay'], ['not allergic to peanuts'], ['no dairy except cheese'], ['something bothers my stomach'], ['I eat everything but shellfish'],
            ['Allergic to shrimp when cooked'], ['Allergic to shrimp makes me sick']];
    }

    public function test_selected_and_custom_requirements_are_combined(): void
    {
        $this->assertSame(['allergy_peanut', 'vegan'], (new FoodRestrictionNormalizer)->normalize(['vegan'], 'Allergic to mani')['requirements']);
    }

    public function test_legacy_food_detection_does_not_ignore_unlisted_avoidance_terms(): void
    {
        $parser = new FoodRestrictionNormalizer;
        foreach (['No soy', 'Bawal sa akin ang mani', 'Lactose intolerant', 'Avoid garlic'] as $text) {
            $this->assertTrue($parser->looksDietary($text));
        }
        $this->assertFalse($parser->looksDietary('Needs step-free access to the shoreline'));
    }
}
