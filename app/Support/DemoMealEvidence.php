<?php

namespace App\Support;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;

/**
 * Structured meal evidence for the 300 simulated demonstration restaurants (docs/restaurant-food-evidence.schema.json).
 *
 * The strict food validator needs ONE documented meal option that satisfies every selected restriction together; a broad
 * restaurant-level flag is not enough. This class writes that evidence for the demonstration restaurants only, derived from
 * the demonstration profile each one already has (DemoDietaryDataset), so the two never disagree:
 *   - an option claims only what the restaurant's profile supports, plus simulated custom allergies (allergy_<ingredient>)
 *     that its dish really does not contain;
 *   - every option lists its ingredients, and no ingredient conflicts with anything the option claims (checked by validate());
 *   - "unknown" profiles get no evidence (unknown stays unknown), and nothing is ever written for a real restaurant.
 * Every row is data_origin=demonstration, says DEMONSTRATION in its statement, cites a reserved example.* address, and is
 * only ever read in demonstration mode (the restaurants themselves exist only then).
 */
final class DemoMealEvidence
{
    public const PREFERENCE = 'combined_meal';

    public const SOURCE_NAME = 'ExploreDVO demonstration dataset (simulated, not a real source)';

    public const SOURCE_URL = 'https://demonstration.example/exploredvo/region11-demo/';

    public const STATEMENT = 'DEMONSTRATION DATA: simulated meal options of a fictional restaurant, made for academic demonstration and testing. '
        .'Not a real menu, not a real allergy assessment, and not a guarantee of allergen safety.';

    /** Ingredient => the keys it carries (constituent allergens and diet categories). Anything not listed carries only its own name. */
    public const KEYS = [
        'pork' => ['pork'], 'beef' => ['beef'], 'chicken' => ['chicken'],
        'fish' => ['fish', 'seafood'], 'shrimp' => ['shrimp', 'shellfish', 'seafood'],
        'egg' => ['egg'], 'milk' => ['milk', 'dairy'], 'cheese' => ['cheese', 'milk', 'dairy'],
        'peanut' => ['peanut'], 'cashew' => ['cashew', 'tree_nut'],
        'soy sauce' => ['soy_sauce', 'soy'], 'tofu' => ['tofu', 'soy'], 'soy' => ['soy'], 'wheat' => ['wheat', 'gluten'],
        'coconut milk' => ['coconut_milk', 'coconut'], 'sesame' => ['sesame'],
        'green papaya' => ['green_papaya', 'papaya'],
    ];

    /** What a diet rules out (the same lists the strict validator uses). */
    public const DIET_FORBIDS = [
        'vegan' => ['pork', 'beef', 'chicken', 'fish', 'seafood', 'shellfish', 'shrimp', 'egg', 'milk', 'honey', 'gelatin'],
        'vegetarian' => ['pork', 'beef', 'chicken', 'fish', 'seafood', 'shellfish', 'shrimp', 'gelatin'],
        'halal_certified' => ['pork', 'alcohol', 'non_halal_meat'],
        'gluten_free' => ['wheat', 'barley', 'rye', 'gluten'],
    ];

    /** Profile attribute => the requirement key a meal option claims for it. */
    public const CLAIMS = [
        'halal_certified' => 'halal_certified', 'vegan' => 'vegan', 'vegetarian' => 'vegetarian', 'gluten_free' => 'gluten_free',
        'dairy_free' => 'avoid_milk', 'pork_free' => 'avoid_pork', 'beef_free' => 'avoid_beef',
        'allergen_peanut' => 'allergy_peanut', 'allergen_nuts' => 'allergy_tree_nut', 'allergen_shellfish' => 'allergy_shellfish',
        'allergen_fish' => 'allergy_fish', 'allergen_milk' => 'allergy_milk', 'allergen_egg' => 'allergy_egg',
        'allergen_soy' => 'allergy_soy', 'allergen_sesame' => 'allergy_sesame',
    ];

    /** Uncommon ingredients offered as simulated custom allergies, where the chosen dish really has none of them. */
    public const CUSTOM_ALLERGIES = ['mushroom', 'garlic', 'coconut', 'papaya', 'mango', 'tomato', 'corn', 'chili', 'ginger', 'eggplant', 'banana', 'calamansi'];

    /** name => [kind, ingredients]. Kinds: vegan, vegetarian, meat (all halal-compatible: no pork, no alcohol). */
    public const DISHES = [
        'Ginisang gulay with rice' => ['vegan', ['rice', 'squash', 'string beans', 'onion', 'tomato']],
        'Pinakbet without shrimp paste' => ['vegan', ['eggplant', 'okra', 'ampalaya', 'squash', 'tomato', 'garlic', 'onion']],
        'Adobong kangkong' => ['vegan', ['kangkong', 'garlic', 'vinegar', 'soy sauce', 'wheat']],
        'Laing' => ['vegan', ['taro leaves', 'coconut milk', 'ginger', 'chili']],
        'Grilled vegetable plate with rice' => ['vegan', ['eggplant', 'okra', 'corn', 'rice', 'calamansi']],
        'Tofu sisig' => ['vegan', ['tofu', 'onion', 'calamansi', 'chili']],
        'Banana blossom kare-kare' => ['vegan', ['banana blossom', 'peanut', 'string beans', 'rice']],
        'Rice and fresh fruit plate' => ['vegan', ['rice', 'mango', 'papaya', 'banana']],
        'Ginataang kalabasa' => ['vegan', ['squash', 'string beans', 'coconut milk', 'garlic']],
        'Sweet potato and malunggay soup' => ['vegan', ['sweet potato', 'malunggay', 'ginger', 'onion']],
        'Mushroom adobo' => ['vegan', ['mushroom', 'garlic', 'vinegar', 'soy sauce', 'wheat']],
        'Pancit bihon gulay' => ['vegan', ['rice noodles', 'cabbage', 'carrot', 'onion', 'calamansi']],
        'Steamed rice with sauteed sayote' => ['vegan', ['rice', 'sayote', 'onion', 'black pepper']],
        'Tortang talong' => ['vegetarian', ['eggplant', 'egg', 'onion', 'rice']],
        'Vegetable omelette' => ['vegetarian', ['egg', 'tomato', 'onion', 'malunggay']],
        'Cheese and corn turnover' => ['vegetarian', ['wheat', 'cheese', 'corn']],
        'Chicken tinola' => ['meat', ['chicken', 'green papaya', 'malunggay', 'ginger', 'onion']],
        'Beef rendang' => ['meat', ['beef', 'coconut milk', 'lemongrass', 'chili', 'garlic']],
        'Chicken pastil' => ['meat', ['chicken', 'rice', 'onion', 'garlic']],
        'Grilled fish with rice' => ['meat', ['fish', 'rice', 'calamansi', 'tomato']],
        'Chicken inasal' => ['meat', ['chicken', 'calamansi', 'lemongrass', 'annatto', 'rice']],
        'Beef nilaga' => ['meat', ['beef', 'potato', 'cabbage', 'corn', 'onion']],
    ];

    /** The keys an ingredient list carries. */
    public static function keysOf(array $ingredients): array
    {
        $keys = [];
        foreach ($ingredients as $ingredient) {
            $name = strtolower(trim($ingredient));
            $keys = array_merge($keys, self::KEYS[$name] ?? [str_replace([' ', '-'], '_', $name)]);
        }

        return array_values(array_unique($keys));
    }

    /** Everything a set of claims rules out. */
    public static function forbiddenBy(array $supports): array
    {
        $out = [];
        foreach ($supports as $claim) {
            if (isset(self::DIET_FORBIDS[$claim])) {
                $out = array_merge($out, self::DIET_FORBIDS[$claim]);
            } elseif (preg_match('/^(?:allergy|avoid)_(.+)$/', $claim, $m)) {
                $out[] = $m[1];
                $out = array_merge($out, match ($m[1]) {
                    'seafood' => ['fish', 'shrimp', 'shellfish'], 'shellfish' => ['shrimp'], 'milk' => ['dairy', 'cheese'],
                    'soy' => ['tofu', 'soy_sauce'], 'tree_nut' => ['cashew'], 'coconut' => ['coconut_milk'], 'papaya' => ['green_papaya'],
                    'wheat' => ['gluten'], default => [],
                });
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The rows to store for every demonstration restaurant that has a profile with something to claim.
     *
     * @return array<int, array{restaurant: Restaurant, profile: string, claims: list<string>, rows: list<array<string, mixed>>, gaps: list<string>}>
     */
    public static function build(string $checkedOn): array
    {
        DemoDietaryDataset::flush();
        $all = DemoDietaryDataset::all();
        $out = [];

        foreach (Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->whereNull('archived_at')->orderBy('id')->get() as $restaurant) {
            $entry = $all[(int) $restaurant->id] ?? null;
            if ($entry === null) {
                continue;
            }
            $claims = [];
            foreach ($entry['states'] as $attribute => $state) {
                if ($state['support'] === Record::SUPPORTED && isset(self::CLAIMS[$attribute])) {
                    $claims[] = self::CLAIMS[$attribute];
                }
            }
            if ($claims === []) {
                $out[(int) $restaurant->id] = ['restaurant' => $restaurant, 'profile' => $entry['profile'], 'claims' => [], 'rows' => [], 'gaps' => []];

                continue; // unknown stays unknown, a meat house claims nothing
            }

            [$options, $gaps] = self::options($restaurant, $claims);
            $rows = [[
                'restaurant_id' => $restaurant->id, 'preference' => self::PREFERENCE, 'status' => 'confirmed', 'support' => Record::SUPPORTED,
                'data_origin' => Record::DEMONSTRATION, 'source_name' => self::SOURCE_NAME, 'source_url' => self::SOURCE_URL.$restaurant->slug,
                'checked_on' => $checkedOn,
                'evidence' => json_encode(['version' => 1, 'statement' => self::STATEMENT, 'meal_options' => $options], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]];
            if (in_array('halal_certified', $claims, true)) {
                $rows[] = [
                    'restaurant_id' => $restaurant->id, 'preference' => 'halal_certified', 'status' => 'confirmed', 'support' => Record::SUPPORTED,
                    'data_origin' => Record::DEMONSTRATION, 'source_name' => self::SOURCE_NAME, 'source_url' => self::SOURCE_URL.$restaurant->slug.'#halal',
                    'checked_on' => $checkedOn,
                    'evidence' => 'DEMONSTRATION DATA: a simulated halal certificate of a fictional restaurant, for academic demonstration and testing only.',
                    'certifier' => 'Simulated certifier (demonstration data, not a real certification body)',
                    'certificate_reference' => 'DEMO-R11-'.strtoupper(substr(md5($restaurant->slug), 0, 8)),
                    'coverage' => 'Whole kitchen (simulated)',
                    'valid_from' => date('Y-m-d', strtotime($checkedOn.' -30 days')),
                    'expires_on' => date('Y-m-d', strtotime($checkedOn.' +365 days')),
                ];
            }
            $out[(int) $restaurant->id] = ['restaurant' => $restaurant, 'profile' => $entry['profile'], 'claims' => $claims, 'rows' => $rows, 'gaps' => $gaps];
        }

        return $out;
    }

    /** The meal options of one restaurant: a main option meeting every claim together, plus simpler ones. */
    private static function options(Restaurant $restaurant, array $claims): array
    {
        $diet = in_array('vegan', $claims, true) ? 'vegan' : (in_array('vegetarian', $claims, true) ? 'vegetarian' : 'any');
        $allowedKinds = ['vegan' => ['vegan'], 'vegetarian' => ['vegan', 'vegetarian'], 'any' => ['meat', 'vegetarian', 'vegan']][$diet];
        $hash = fn (string $s) => crc32($restaurant->slug.'|'.$s);

        // Dishes in a fixed per-restaurant order, kinds the profile allows; a restaurant that is not vegetarian leads with a meat dish.
        $dishes = array_filter(self::DISHES, fn ($d) => in_array($d[0], $allowedKinds, true));
        uksort($dishes, fn ($a, $b) => [array_search(self::DISHES[$a][0], $allowedKinds, true), $hash($a)] <=> [array_search(self::DISHES[$b][0], $allowedKinds, true), $hash($b)]);

        $gaps = [];
        $wanted = $claims;
        $main = null;
        // Drop claims from the end (the add-on allergies come last) only if no dish can meet them all; a dropped claim is reported.
        while ($main === null && $wanted !== []) {
            foreach ($dishes as $name => [$kind, $ingredients]) {
                if (array_intersect(self::keysOf($ingredients), self::forbiddenBy($wanted)) === []) {
                    $main = [$name, $ingredients];
                    break;
                }
            }
            if ($main === null) {
                $gaps[] = array_pop($wanted);
            }
        }
        if ($main === null) {
            return [[], $claims];
        }

        // Simulated custom allergies: uncommon ingredients this dish really does not contain, only where the profile accommodates allergies at all.
        $custom = [];
        if (array_filter($wanted, fn ($c) => str_starts_with($c, 'allergy_')) !== []) {
            $absent = array_values(array_filter(self::CUSTOM_ALLERGIES, fn ($i) => ! in_array($i, self::keysOf($main[1]), true)));
            usort($absent, fn ($a, $b) => $hash('custom|'.$a) <=> $hash('custom|'.$b));
            $custom = array_map(fn ($i) => 'allergy_'.$i, array_slice($absent, 0, 1 + $hash('n') % 3));
        }

        $options = [self::option($main[0], $main[1], array_values(array_merge($wanted, $custom)))];

        // A simpler second option, so one option meeting everything is needed rather than a mix of options.
        foreach ($dishes as $name => [$kind, $ingredients]) {
            if ($name === $main[0]) {
                continue;
            }
            $simple = array_values(array_filter($wanted, fn ($c) => ! str_starts_with($c, 'allergy_')));
            if ($simple !== [] && array_intersect(self::keysOf($ingredients), self::forbiddenBy($simple)) === []) {
                $options[] = self::option($name, $ingredients, $simple);
                break;
            }
        }

        return [$options, $gaps];
    }

    private static function option(string $name, array $ingredients, array $supports): array
    {
        $allergens = array_values(array_map(fn ($c) => substr($c, 8), array_filter($supports, fn ($c) => str_starts_with($c, 'allergy_'))));
        $option = [
            'name' => $name.' (simulated)',
            'supports' => $supports,
            'contains' => $ingredients,
            'ingredients_reviewed' => true,
            'preparation_notes' => 'Simulated for demonstration: this fictional kitchen cooks the dish to order in a separate pan with its own utensils.',
        ];
        if ($allergens !== []) {
            $option['allergens_accommodated'] = $allergens;
            $option['cross_contact_notes'] = 'Simulated for demonstration: the fictional kitchen cleans the station and uses separate utensils for this order. '
                .'Not a guarantee of allergen safety; a real visitor must confirm with real staff.';
        }

        return $option;
    }

    /**
     * Independent consistency check of built rows (the load stops on any failure).
     *
     * @return list<string> problems
     */
    public static function validate(array $built): array
    {
        $problems = [];
        foreach ($built as $id => $entry) {
            $r = $entry['restaurant'];
            if (! $r->is_demonstration) {
                $problems[] = "$id: not a demonstration restaurant";
            }
            foreach ($entry['rows'] as $row) {
                if ($row['data_origin'] !== Record::DEMONSTRATION || ! str_starts_with($row['source_url'], 'https://demonstration.example/')
                    || ! str_contains($row['evidence'], 'DEMONSTRATION')) {
                    $problems[] = "$id: row not labelled as demonstration";
                }
                if ($row['preference'] === 'halal_certified') {
                    if (blank($row['certifier'] ?? null) || blank($row['certificate_reference'] ?? null) || blank($row['coverage'] ?? null)) {
                        $problems[] = "$id: incomplete simulated certificate";
                    }

                    continue;
                }
                $evidence = json_decode($row['evidence'], true);
                if (($evidence['version'] ?? null) !== 1 || blank($evidence['statement'] ?? null) || empty($evidence['meal_options'])) {
                    $problems[] = "$id: evidence does not follow the schema";

                    continue;
                }
                foreach ($evidence['meal_options'] as $o) {
                    $where = "$id ".($o['name'] ?? '?');
                    foreach (['name', 'preparation_notes'] as $f) {
                        if (! is_string($o[$f] ?? null) || blank($o[$f])) {
                            $problems[] = "$where: missing $f";
                        }
                    }
                    if (($o['ingredients_reviewed'] ?? null) !== true || ! is_array($o['contains'] ?? null) || $o['contains'] === []) {
                        $problems[] = "$where: ingredients not listed";
                    }
                    foreach ($o['supports'] ?? [] as $claim) {
                        if (! preg_match('/^(vegetarian|vegan|halal_certified|gluten_free|(allergy|avoid)_[a-z0-9_]+)$/', $claim)) {
                            $problems[] = "$where: claim $claim breaks the schema pattern";
                        }
                        $custom = str_starts_with($claim, 'allergy_') && in_array(substr($claim, 8), self::CUSTOM_ALLERGIES, true);
                        if (! $custom && ! in_array($claim, $entry['claims'], true)) {
                            $problems[] = "$where: claims $claim, which the restaurant's demonstration profile does not support";
                        }
                    }
                    $clash = array_intersect(self::keysOf($o['contains'] ?? []), self::forbiddenBy($o['supports'] ?? []));
                    if ($clash !== []) {
                        $problems[] = "$where: contains ".implode(', ', $clash).' against its own claims';
                    }
                    $allergies = array_values(array_map(fn ($c) => substr($c, 8), array_filter($o['supports'] ?? [], fn ($c) => str_starts_with($c, 'allergy_'))));
                    if ($allergies !== [] && (array_diff($allergies, $o['allergens_accommodated'] ?? []) !== [] || blank($o['cross_contact_notes'] ?? null))) {
                        $problems[] = "$where: allergy claimed without accommodation and cross-contact notes";
                    }
                    if (in_array('halal_certified', $o['supports'] ?? [], true) && ! collect($entry['rows'])->contains('preference', 'halal_certified')) {
                        $problems[] = "$where: halal claimed without a simulated certificate";
                    }
                }
            }
        }

        return $problems;
    }
}
