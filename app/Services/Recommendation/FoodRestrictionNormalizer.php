<?php

namespace App\Services\Recommendation;

use Illuminate\Support\Str;

/** Conservative, local interpretation. Ambiguity blocks automatic meals; embeddings are never safety evidence. */
final class FoodRestrictionNormalizer
{
    public const OPTIONS = ['vegetarian' => 'Vegetarian', 'vegan' => 'Vegan', 'halal_certified' => 'Halal-certified'];

    public static function label(string $key): string
    {
        return self::OPTIONS[$key] ?? match (true) {
            str_starts_with($key, 'allergy_') => ucfirst(str_replace('_', ' ', substr($key, 8))).' allergy',
            str_starts_with($key, 'avoid_') => 'Avoid '.str_replace('_', ' ', substr($key, 6)),
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }

    private const TERMS = [
        'peanut' => ['peanut oil', 'peanuts', 'peanut', 'peenut', 'peanut butter', 'groundnuts', 'mani'],
        'shrimp' => ['shrimps', 'shrimp', 'prawns', 'prawn', 'hipon', 'pasayan', 'shimp'],
        'shellfish' => ['shellfish', 'crustaceans', 'crab', 'crabs', 'alimango', 'alimasag', 'tahong', 'mussels', 'oysters'],
        'seafood' => ['seafood', 'sea foods', 'pagkaing dagat'],
        'milk' => ['dairy products', 'dairy', 'milk', 'gatas', 'butter', 'cheese', 'casein', 'whey', 'lactose'],
        'egg' => ['eggs', 'egg', 'itlog', 'albumin', 'mayonnaise'],
        'soy' => ['soybeans', 'soybean', 'soy sauce', 'soy', 'soya', 'toyo', 'tofu'],
        'wheat' => ['wheat', 'trigo', 'semolina'],
        'sesame' => ['sesame seeds', 'sesame', 'tahini', 'linga'],
        'tree_nut' => ['tree nuts', 'almonds', 'almond', 'cashew', 'cashews', 'walnuts', 'walnut'],
        'fish' => ['fish', 'isda', 'patis', 'fish sauce'],
        'mushroom' => ['mushrooms', 'mushroom', 'kabute', 'uhong'],
        'garlic' => ['garlic', 'bawang', 'ahos'],
        'coconut' => ['coconut milk', 'coconut', 'gata', 'niyog', 'lubi'],
        'pork' => ['pork based ingredients', 'pork based', 'pork', 'baboy', 'lard', 'bacon'],
        'beef' => ['beef', 'baka'],
    ];

    public function looksDietary(string $text): bool
    {
        if (preg_match('/allerg|alerg|diet|vegan|vegetarian|halal|intoleran|sensitive to|cannot eat|can.t eat|don.t eat|mokaon/iu', $text)) {
            return true;
        }
        foreach (self::TERMS as $aliases) {
            foreach ($aliases as $alias) {
                if (preg_match('/\b'.preg_quote($alias, '/').'\b/iu', $text)
                    && (preg_match('/\b(no|avoid|bawal|dili|hindi)\b/iu', $text) || mb_strtolower(trim($text)) === $alias)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{requirements: list<string>, unresolved: list<string>} */
    public function normalize(array $selected = [], string $original = ''): array
    {
        $requirements = [];
        $unresolved = [];
        foreach ($selected as $key) {
            if (isset(self::OPTIONS[$key])) {
                $requirements[] = $key;
            } else {
                $unresolved[] = 'Unrecognized selected restriction';
            }
        }
        $t = Str::lower(Str::ascii(trim($original)));
        $t = str_replace(['’', "'", '-'], [' ', '', ' '], $t);
        if ($t === '') {
            return ['requirements' => array_values(array_unique($requirements)), 'unresolved' => $unresolved];
        }
        // Do not turn a negated allergy, exception or uncertain statement into an asserted restriction.
        if (preg_match('/\b(not allergic|no allergies|not vegan|not vegetarian|maybe|possibly|not sure|except|unless|but|pero|ambot|hindi ako allergic|dili ko allergic)\b/', $t)) {
            return ['requirements' => array_values(array_unique($requirements)), 'unresolved' => ['Please clarify the food restriction without exceptions or uncertainty.']];
        }
        foreach (['vegetarian' => 'vegetarian|vegeterian', 'vegan' => 'vegan', 'halal_certified' => 'halal(?: certified)?', 'gluten_free' => 'gluten free|no gluten'] as $key => $pattern) {
            if (preg_match('/\b(?:'.$pattern.')\b/', $t)) {
                $requirements[] = $key;
                $t = preg_replace('/\b(?:'.$pattern.')\b/', ' ', $t);
            }
        }
        $allergy = (bool) preg_match('/allerg|alerg/', $t);
        $intolerance = ! $allergy && (bool) preg_match('/intoleran/', $t);
        // Longest names first prevents "milk" from consuming "coconut milk", or "fish" from consuming "shellfish".
        $aliases = [];
        foreach (self::TERMS as $key => $terms) {
            foreach ($terms as $term) {
                $aliases[$term] = $key;
            }
        }
        uksort($aliases, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($aliases as $term => $key) {
            $pattern = '/\b'.preg_quote($term, '/').'\b/';
            if (preg_match($pattern, $t)) {
                // "No pork" is dietary avoidance; an explicit pork allergy remains an allergy.
                $dietaryMeat = in_array($key, ['pork', 'beef'], true) && (! $allergy || preg_match('/\b(?:dont eat|do not eat|no|avoid)\s+'.preg_quote($term, '/').'\b/', $t));
                // Explicit "no milk/dairy" is ingredient avoidance. An allergy statement always retains
                // cross-contact requirements; an ambiguous "cannot eat dairy" remains conservative.
                $explicitDairyAvoidance = $key === 'milk' && !$allergy && preg_match('/\b(?:no|avoid)\s+(?:milk|dairy)\b/', Str::lower(Str::ascii($original)));
                $requirements[] = ($dietaryMeat || $intolerance || $explicitDairyAvoidance ? 'avoid_' : 'allergy_').$key;
                $t = preg_replace($pattern, ' zzfoodmatchedzz ', $t);
            }
        }
        $t = preg_replace('/\b(?:and|or|at|ug|og|o)\b|[,;\n]/', ';', $t);
        $t = preg_replace('/\b(?:i|im|am|allergic|allergy|allergies|alergic|alergy|intolerant|intolerance|sensitive|sensitivity|have|has|an|a|to|the|no|not|cannot|cant|dont|do|eat|eating|avoid|please|products|ingredients|based|oil|food|foods|restriction|restrictions|dietary|because|of|due|ako|ko|akin|sa|ang|ng|ay|bawal|hindi|pwede|puwede|dili|mokaon|kaon)\b/', ' ', $t);
        $t = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s;]/', ' ', $t)));
        foreach (array_filter(array_map('trim', explode(';', $t))) as $t) {
            $hadIngredient = str_contains($t, 'zzfoodmatchedzz');
            $t = trim(preg_replace('/\s+/', ' ', str_replace('zzfoodmatchedzz', ' ', $t)));
            if ($t === '') {
                continue;
            }
            if ($hadIngredient) {
                $unresolved[] = 'Please clarify qualifiers attached to an ingredient.';

                continue;
            }
            // Extend beyond the vocabulary only with an explicit allergy/avoidance statement and a simple ingredient name.
            if (preg_match('/allerg|alerg|\b(?:avoid|no|cannot eat|cant eat|dont eat)\b/i', Str::ascii($original)) && preg_match('/^[a-z][a-z ]{1,50}$/', $t) && count(explode(' ', $t)) <= 3) {
                $requirements[] = ($allergy ? 'allergy_' : 'avoid_').Str::snake($t);
            } else {
                $unresolved[] = 'Please name each ingredient or dietary restriction clearly.';
            }
        }
        if ($requirements === [] && $unresolved === []) {
            $unresolved[] = 'Please specify the ingredient or dietary requirement.';
        }
        sort($requirements);

        return ['requirements' => array_values(array_unique($requirements)), 'unresolved' => $unresolved];
    }
}
